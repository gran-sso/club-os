<?php

namespace Tests\Feature;

use App\Domain\Finance\Models\Account;
use App\Domain\Shared\Enums\AccountType;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Shared\Security\ClubPermissionRegistry;
use App\Domain\Shared\Services\LicenseManager;
use App\Filament\Pages\CourtSchedulePage;
use App\Filament\Pages\FinancialReportsPage;
use App\Filament\Pages\RoomRackPage;
use App\Filament\Resources\Accounts\AccountResource;
use App\Filament\Resources\Accounts\Pages\CreateAccount;
use App\Filament\Resources\CourtBookings\CourtBookingResource;
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\RoomReservations\RoomReservationResource;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductLicensingTest extends TestCase
{
    use RefreshDatabase;

    private string $testPrivateKeyHex = '';
    private string $testPublicKeyHex = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        LicenseManager::removeInstalledLicenseKey();

        $keypair = sodium_crypto_sign_keypair();
        $this->testPrivateKeyHex = bin2hex(sodium_crypto_sign_secretkey($keypair));
        $this->testPublicKeyHex = bin2hex(sodium_crypto_sign_publickey($keypair));

        config([
            'club.licensing.public_key' => $this->testPublicKeyHex,
            'club.licensing.secret' => null,
            'club.licensing.hub_url' => 'https://license.skysysonline.com',
        ]);
    }

    protected function tearDown(): void
    {
        LicenseManager::removeInstalledLicenseKey();
        parent::tearDown();
    }

    private function signTestLicense(array $payload = []): string
    {
        return LicenseManager::generateLicenseKey($payload, $this->testPrivateKeyHex);
    }

    public function test_ed25519_verification_uses_embedded_public_key_by_default_and_never_uses_app_key(): void
    {
        // Reset public_key override so embedded LicenseManager::SKYSYS_PUBLIC_KEY_HEX is used
        config(['club.licensing.public_key' => null, 'club.licensing.secret' => null]);

        $payloadJson = json_encode([
            'club_name' => 'Malabar Club',
            'system_id' => '*',
            'modules' => ['membership', 'pos_counter'],
        ], JSON_UNESCAPED_SLASHES);

        // An HMAC signed with APP_KEY must be rejected when no legacy secret is configured
        $forgedWithAppKey = 'SKYSYS-LIC-' . base64_encode($payloadJson) . '.' . hash_hmac('sha256', $payloadJson, (string) config('app.key'));
        $hmacAttempt = LicenseManager::verifyLicenseKey($forgedWithAppKey);
        $this->assertFalse($hmacAttempt['valid']);
        $this->assertEquals('signature_mismatch', $hmacAttempt['status']);

        // An Ed25519 key signed by a different private key must be rejected against SKYSYS_PUBLIC_KEY_HEX
        $wrongEdKey = $this->signTestLicense(['modules' => ['membership', 'pos_counter']]);
        $wrongResult = LicenseManager::verifyLicenseKey($wrongEdKey);
        $this->assertFalse($wrongResult['valid']);
        $this->assertEquals('signature_mismatch', $wrongResult['status']);
    }

    public function test_license_manager_generates_and_verifies_valid_ed25519_key(): void
    {
        $payload = [
            'club_name' => 'Calicut Cosmopolitan Club',
            'club_code' => 'CCC',
            'edition' => 'Hospitality & Bar Edition',
            'modules' => ['membership', 'pos_counter', 'inventory'],
            'expires_at' => Carbon::now()->addMonths(6)->toDateString(),
        ];

        $key = $this->signTestLicense($payload);
        $this->assertStringStartsWith('SKYSYS-LIC-', $key);

        // Verify signature part is 128 hex chars (64-byte Ed25519 signature)
        [$b64, $sig] = explode('.', substr($key, strlen('SKYSYS-LIC-')));
        $this->assertEquals(128, strlen($sig));

        $verification = LicenseManager::verifyLicenseKey($key);
        $this->assertTrue($verification['valid']);
        $this->assertEquals('active', $verification['status']);
        $this->assertEquals('Calicut Cosmopolitan Club', $verification['club_name']);
        $this->assertEquals('Hospitality & Bar Edition', $verification['edition']);
        $this->assertEquals(['membership', 'pos_counter', 'inventory'], $verification['modules']);
        $this->assertFalse($verification['is_expired']);
    }

    public function test_legacy_hmac_fallback_only_works_when_explicit_secret_is_configured(): void
    {
        $explicitSecret = 'skysys-legacy-explicit-secret';
        config(['club.licensing.secret' => $explicitSecret]);

        $key = LicenseManager::generateLicenseKey([
            'edition' => 'Legacy HMAC Edition',
            'modules' => ['membership', 'pos_counter'],
        ], $explicitSecret);

        $this->assertTrue(LicenseManager::verifyLicenseKey($key)['valid']);

        config(['club.licensing.secret' => null]);
        $rejected = LicenseManager::verifyLicenseKey($key);
        $this->assertFalse($rejected['valid']);
        $this->assertEquals('signature_mismatch', $rejected['status']);
    }

    public function test_license_manager_rejects_tampered_ed25519_key_and_wrong_public_key(): void
    {
        $validKey = $this->signTestLicense([
            'club_name' => 'Malabar Club',
            'modules' => ['membership', 'pos_counter'],
            'expires_at' => Carbon::now()->addYear()->toDateString(),
        ]);

        // Tamper signature hex
        $tamperedSigKey = substr($validKey, 0, -2) . (str_ends_with($validKey, '00') ? '11' : '00');
        $verification = LicenseManager::verifyLicenseKey($tamperedSigKey);
        $this->assertFalse($verification['valid']);
        $this->assertEquals('signature_mismatch', $verification['status']);

        // Tamper payload JSON (even preserving format)
        [, $sig] = explode('.', $validKey);
        $tamperedPayload = base64_encode(json_encode([
            'club_name' => 'Malabar Club',
            'modules' => ['membership', 'pos_counter', 'lodging'],
        ], JSON_UNESCAPED_SLASHES));
        $tamperedPayloadKey = "SKYSYS-LIC-{$tamperedPayload}.{$sig}";
        $this->assertEquals('signature_mismatch', LicenseManager::verifyLicenseKey($tamperedPayloadKey)['status']);

        // Wrong public key rejects genuine signature
        $otherPair = sodium_crypto_sign_keypair();
        $wrongPubHex = bin2hex(sodium_crypto_sign_publickey($otherPair));
        $wrongPubResult = LicenseManager::verifyLicenseKey($validKey, null, $wrongPubHex);
        $this->assertFalse($wrongPubResult['valid']);
        $this->assertEquals('signature_mismatch', $wrongPubResult['status']);
    }

    public function test_system_id_binding_enforced_in_production_and_allows_wildcard(): void
    {
        $originalEnv = $this->app['env'];

        try {
            $this->app['env'] = 'production';

            // 1. Mismatched system_id rejected in production
            $otherMachineKey = $this->signTestLicense([
                'system_id' => 'DEADBEEF12345678',
                'modules' => ['membership', 'pos_counter'],
            ]);
            $mismatch = LicenseManager::verifyLicenseKey($otherMachineKey);
            $this->assertFalse($mismatch['valid']);
            $this->assertEquals('system_id_mismatch', $mismatch['status']);
            $this->assertEquals(['membership'], $mismatch['modules']);

            // 2. Matching system_id passes in production
            $matchedKey = $this->signTestLicense([
                'system_id' => LicenseManager::getSystemId(),
                'modules' => ['membership', 'pos_counter'],
            ]);
            $matched = LicenseManager::verifyLicenseKey($matchedKey);
            $this->assertTrue($matched['valid']);
            $this->assertContains('pos_counter', $matched['modules']);

            // 3. Wildcard '*' always passes in production
            $wildcardKey = $this->signTestLicense([
                'system_id' => '*',
                'modules' => ['membership', 'lodging'],
            ]);
            $wildcard = LicenseManager::verifyLicenseKey($wildcardKey);
            $this->assertTrue($wildcard['valid']);
            $this->assertContains('lodging', $wildcard['modules']);
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_license_manager_detects_expired_key(): void
    {
        $key = $this->signTestLicense([
            'club_name' => 'Expired Club',
            'modules' => ['membership', 'pos_counter', 'lodging'],
            'expires_at' => Carbon::now()->subDays(5)->toDateString(),
        ]);

        $verification = LicenseManager::verifyLicenseKey($key);

        $this->assertFalse($verification['valid']);
        $this->assertEquals('expired', $verification['status']);
        $this->assertTrue($verification['is_expired']);
        $this->assertEquals(['membership'], $verification['modules']);
    }

    public function test_core_membership_module_is_always_active(): void
    {
        $this->assertTrue(LicenseManager::isActive('membership'));

        $key = $this->signTestLicense([
            'club_name' => 'Minimal Club',
            'modules' => [],
            'expires_at' => Carbon::now()->addYear()->toDateString(),
        ]);
        LicenseManager::installLicenseKey($key);

        $this->assertTrue(LicenseManager::isActive('membership'));
        $this->assertFalse(LicenseManager::isActive('pos_counter'));
        $this->assertFalse(LicenseManager::isActive('lodging'));
    }

    public function test_activate_with_code_succeeds_and_stores_encrypted_sync_token(): void
    {
        $issuedKey = $this->signTestLicense([
            'edition' => 'Hospitality & Bar Edition',
            'system_id' => LicenseManager::getSystemId(),
            'modules' => ['membership', 'pos_counter', 'inventory'],
        ]);

        Http::fake([
            'https://license.skysysonline.com/api/v1/licenses/activate' => Http::response([
                'status' => 'activated',
                'license_key' => $issuedKey,
                'sync_token' => 'skysys_sync_secret_token_9876',
                'edition' => 'Hospitality & Bar Edition',
                'license_type' => 'perpetual',
                'expires_at' => null,
                'amc_valid_until' => Carbon::now()->addYear()->toDateString(),
                'system_id' => LicenseManager::getSystemId(),
                'modules' => ['membership', 'pos_counter', 'inventory'],
            ], 200),
        ]);

        $result = LicenseManager::activateWithCode('MC-PROD-8F3K-29XA');

        $this->assertTrue($result['success']);
        $this->assertTrue(LicenseManager::isActive('pos_counter'));
        $this->assertTrue(LicenseManager::isActive('inventory'));
        $this->assertFalse(LicenseManager::isActive('lodging'));
        $this->assertTrue(LicenseManager::hasSyncToken());
        $this->assertEquals('skysys_sync_secret_token_9876', LicenseManager::getSyncToken());
        $this->assertNotNull(LicenseManager::getLastSyncedAt());

        // Ensure raw DB setting is encrypted, never plaintext
        $rawStoredToken = SystemSetting::where('key', 'club_license_sync_token')->value('value');
        $this->assertNotEquals('skysys_sync_secret_token_9876', $rawStoredToken);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://license.skysysonline.com/api/v1/licenses/activate'
                && $request['activation_code'] === 'MC-PROD-8F3K-29XA'
                && $request['system_id'] === LicenseManager::getSystemId();
        });
    }

    public function test_activate_with_code_handles_403_duplicate_machine_rejection(): void
    {
        Http::fake([
            'https://license.skysysonline.com/api/v1/licenses/activate' => Http::response([
                'message' => 'Activation code is already bound to another System ID. Request a machine rebind from Skysys.',
            ], 403),
        ]);

        $result = LicenseManager::activateWithCode('MC-PROD-USED-0001');

        $this->assertFalse($result['success']);
        $this->assertEquals(403, $result['status_code']);
        $this->assertStringContainsString('already bound to another System ID', $result['message']);
        $this->assertFalse(LicenseManager::hasSyncToken());
    }

    public function test_sync_with_hub_handles_unchanged_update_and_revoke(): void
    {
        // 0. Skips cleanly without sync token
        $skipped = LicenseManager::syncWithHub();
        $this->assertTrue($skipped['success']);
        $this->assertEquals('skipped', $skipped['action']);

        // Install initial key and sync token
        $initialKey = $this->signTestLicense([
            'edition' => 'Bar Edition',
            'modules' => ['membership', 'pos_counter'],
        ]);
        LicenseManager::installLicenseKey($initialKey);
        LicenseManager::setSyncToken('skysys_sync_live_123');

        $upgradedKey = $this->signTestLicense([
            'edition' => 'Full Clubhouse Suite',
            'modules' => ['membership', 'pos_counter', 'lodging', 'sports'],
            'amc_valid_until' => Carbon::now()->addYears(2)->toDateString(),
        ]);

        Http::fake([
            'https://license.skysysonline.com/api/v1/licenses/sync' => Http::sequence()
                ->push(['action' => 'unchanged'], 200)
                ->push(['action' => 'update', 'license_key' => $upgradedKey], 200)
                ->push(['action' => 'revoke', 'reason' => 'License superseded due to non-payment.'], 200),
        ]);

        // 1. Unchanged
        $unchanged = LicenseManager::syncWithHub();
        $this->assertTrue($unchanged['success']);
        $this->assertEquals('unchanged', $unchanged['action']);
        $this->assertTrue(LicenseManager::isActive('pos_counter'));

        Http::assertSent(function ($request) use ($initialKey) {
            return $request->hasHeader('Authorization', 'Bearer skysys_sync_live_123')
                && $request['system_id'] === LicenseManager::getSystemId()
                && $request['current_key_hash'] === hash('sha256', trim($initialKey))
                && isset($request['metrics']['total_active_members']);
        });

        // 2. Update installs new modules zero-downtime
        $updated = LicenseManager::syncWithHub();
        $this->assertTrue($updated['success']);
        $this->assertEquals('update', $updated['action']);
        $this->assertTrue(LicenseManager::isActive('lodging'));
        $this->assertTrue(LicenseManager::isActive('sports'));

        // 3. Revoke drops Club OS to Core membership
        $revoked = LicenseManager::syncWithHub();
        $this->assertTrue($revoked['success']);
        $this->assertEquals('revoke', $revoked['action']);
        $this->assertEquals('revoked', LicenseManager::getLicenseInfo()['status']);
        $this->assertTrue(LicenseManager::isActive('membership'));
        $this->assertFalse(LicenseManager::isActive('pos_counter'));
        $this->assertFalse(LicenseManager::isActive('lodging'));
    }

    public function test_sync_with_hub_preserves_license_during_network_outage(): void
    {
        $initialKey = $this->signTestLicense([
            'edition' => 'Bar Edition',
            'modules' => ['membership', 'pos_counter'],
        ]);
        LicenseManager::installLicenseKey($initialKey);
        LicenseManager::setSyncToken('skysys_sync_live_123');

        Http::fake([
            'https://license.skysysonline.com/api/v1/licenses/sync' => function () {
                throw new ConnectionException('Connection timed out');
            },
        ]);

        $offline = LicenseManager::syncWithHub();
        $this->assertFalse($offline['success']);
        $this->assertEquals('offline', $offline['action']);
        $this->assertTrue(LicenseManager::isActive('pos_counter'));
    }

    public function test_artisan_command_activates_syncs_generates_and_installs_license(): void
    {
        $this->artisan('club:license', ['action' => 'status'])
            ->assertExitCode(0)
            ->expectsOutputToContain('SKYSYS CLUB OS - PRODUCT LICENSING STATUS');

        // Generate key via artisan using Ed25519 private key
        $this->artisan('club:license', [
            'action' => 'generate',
            '--modules' => 'membership,pos_counter',
            '--edition' => 'POS Only Edition',
            '--club' => 'Test Club',
            '--secret' => $this->testPrivateKeyHex,
        ])
            ->assertExitCode(0)
            ->expectsOutputToContain('Official Skysys Club OS License Key Generated Successfully');

        // Install key via artisan
        $key = $this->signTestLicense([
            'edition' => 'Artisan Test Edition',
            'modules' => ['membership', 'sports'],
            'expires_at' => Carbon::now()->addYear()->toDateString(),
        ]);

        $this->artisan('club:license', [
            'action' => 'install',
            '--key' => $key,
        ])
            ->assertExitCode(0)
            ->expectsOutputToContain('installed successfully');

        $this->assertTrue(LicenseManager::isActive('sports'));
        $this->assertFalse(LicenseManager::isActive('lodging'));

        // Activate & Sync via artisan
        $hubKey = $this->signTestLicense([
            'edition' => 'Online Activated Suite',
            'modules' => ['membership', 'pos_counter', 'lodging'],
        ]);

        Http::fake([
            'https://license.skysysonline.com/api/v1/licenses/activate' => Http::response([
                'status' => 'activated',
                'license_key' => $hubKey,
                'sync_token' => 'cli_sync_token',
            ], 200),
            'https://license.skysysonline.com/api/v1/licenses/sync' => Http::response([
                'action' => 'unchanged',
            ], 200),
        ]);

        $this->artisan('club:license', [
            'action' => 'activate',
            '--code' => 'MC-CLI-2026',
        ])
            ->assertExitCode(0)
            ->expectsOutputToContain('Online Activated Suite');

        $this->assertTrue(LicenseManager::isActive('lodging'));

        $this->artisan('club:license', ['action' => 'sync'])
            ->assertExitCode(0)
            ->expectsOutputToContain('License is up to date.');

        // Reset
        $this->artisan('club:license', ['action' => 'reset'])
            ->assertExitCode(0)
            ->expectsOutputToContain('Custom license key removed');
    }

    public function test_route_gating_via_require_module_middleware(): void
    {
        $cashier = User::where('username', 'cashier1')->first() ?? User::factory()->create();

        // 1. Install license that locks POS counter
        $limitedKey = $this->signTestLicense([
            'edition' => 'Secretariat Edition',
            'modules' => ['membership'],
            'expires_at' => Carbon::now()->addYear()->toDateString(),
        ]);
        LicenseManager::installLicenseKey($limitedKey);

        $this->assertFalse(LicenseManager::isActive('pos_counter'));

        // Accessing /pos should be blocked by middleware with branded 403 unlicensed view
        $response = $this->actingAs($cashier, 'web')->get('/pos');
        $response->assertStatus(403);
        $response->assertSee('Module Not Licensed');
        $response->assertSee('Commercial Feature Gate');
        $response->assertSee('Bar &amp; Counter POS Terminal', false);
        $response->assertSee('https://www.skysysonline.com/');

        // 2. Install license that unlocks POS counter
        $posKey = $this->signTestLicense([
            'edition' => 'F&B Edition',
            'modules' => ['membership', 'pos_counter'],
            'expires_at' => Carbon::now()->addYear()->toDateString(),
        ]);
        LicenseManager::installLicenseKey($posKey);

        $this->assertTrue(LicenseManager::isActive('pos_counter'));

        // Accessing /pos now passes the license gate (returns 200 or 302 to active terminal)
        $unblockedResponse = $this->actingAs($cashier, 'web')->get('/pos');
        $this->assertTrue(in_array($unblockedResponse->getStatusCode(), [200, 302], true));
    }

    public function test_filament_resources_and_pages_gated_by_license(): void
    {
        $admin = User::where('username', 'admin')->first() ?? User::factory()->create();
        $this->actingAs($admin, 'web');

        // 1. Install key locking lodging and sports
        $financeKey = $this->signTestLicense([
            'edition' => 'Finance Only',
            'modules' => ['membership', 'accounting'],
            'expires_at' => Carbon::now()->addYear()->toDateString(),
        ]);
        LicenseManager::installLicenseKey($financeKey);

        $this->assertFalse(RoomRackPage::canAccess());
        $this->assertFalse(RoomReservationResource::canViewAny());
        $this->assertFalse(CourtSchedulePage::canAccess());
        $this->assertFalse(CourtBookingResource::canViewAny());
        $this->assertTrue(FinancialReportsPage::canAccess());

        // 2. Install key unlocking lodging and sports
        $fullKey = $this->signTestLicense([
            'edition' => 'Full Clubhouse Suite',
            'modules' => ['membership', 'lodging', 'sports', 'accounting'],
            'expires_at' => Carbon::now()->addYear()->toDateString(),
        ]);
        LicenseManager::installLicenseKey($fullKey);

        $this->assertTrue(RoomRackPage::canAccess());
        $this->assertTrue(RoomReservationResource::canViewAny());
        $this->assertTrue(CourtSchedulePage::canAccess());
        $this->assertTrue(CourtBookingResource::canViewAny());
    }

    public function test_product_licensing_control_panel_page_renders_in_filament(): void
    {
        $admin = User::where('username', 'admin')->first() ?? User::factory()->create();

        $response = $this->actingAs($admin, 'web')->get('/admin/product-licensing');
        $response->assertStatus(200);
        $response->assertSee('Master Product Licensing &amp; Module Control', false);
        $response->assertSee('System ID:', false);
        $response->assertSee('Commercial Module Catalog', false);
        $response->assertSee('Activate with Code', false);
        $response->assertSee('Enter License Key', false);
        $response->assertSee('https://www.skysysonline.com/', false);

        // When sync token is present, Sync License Now button renders without leaking the token
        LicenseManager::setSyncToken('super_secret_sync_token_value');
        $linkedResponse = $this->actingAs($admin, 'web')->get('/admin/product-licensing');
        $linkedResponse->assertStatus(200);
        $linkedResponse->assertSee('Sync License Now', false);
        $linkedResponse->assertDontSee('super_secret_sync_token_value');
    }

    public function test_perpetual_license_with_yearly_amc_keeps_modules_active_even_when_amc_expires(): void
    {
        // 1. Perpetual license with active AMC
        $perpetualKey = $this->signTestLicense([
            'edition' => 'Perpetual Clubhouse Edition',
            'license_type' => 'perpetual',
            'expires_at' => null,
            'amc_valid_until' => Carbon::now()->addMonths(6)->toDateString(),
            'modules' => ['membership', 'pos_counter'],
        ]);

        $verified = LicenseManager::verifyLicenseKey($perpetualKey);
        $this->assertTrue($verified['valid']);
        $this->assertTrue($verified['is_perpetual']);
        $this->assertNull($verified['expires_at']);
        $this->assertFalse($verified['is_amc_expired']);
        $this->assertEquals('active', $verified['status']);

        LicenseManager::installLicenseKey($perpetualKey);
        $this->assertTrue(LicenseManager::isActive('pos_counter'));

        // 2. Perpetual license where AMC has lapsed
        $lapsedAmcKey = $this->signTestLicense([
            'edition' => 'Perpetual Clubhouse Edition',
            'license_type' => 'perpetual',
            'expires_at' => null,
            'amc_valid_until' => Carbon::now()->subMonths(2)->toDateString(),
            'modules' => ['membership', 'pos_counter'],
        ]);

        $lapsedVerified = LicenseManager::verifyLicenseKey($lapsedAmcKey);
        $this->assertTrue($lapsedVerified['valid'], 'Perpetual license must remain valid even if AMC is expired');
        $this->assertTrue($lapsedVerified['is_perpetual']);
        $this->assertTrue($lapsedVerified['is_amc_expired']);
        $this->assertEquals('amc_due', $lapsedVerified['status']);
        $this->assertStringContainsString('AMC Renewal Due', $lapsedVerified['status_label']);

        LicenseManager::installLicenseKey($lapsedAmcKey);
        // Crucial business rule: Purchased modules remain completely active and operational
        $this->assertTrue(LicenseManager::isActive('pos_counter'));
    }

    public function test_unlicensed_features_and_dashboard_buttons_are_hidden_from_ui_and_search(): void
    {
        $admin = User::where('username', 'admin')->first() ?? User::factory()->create();
        $reception = User::where('username', 'reception')->first();
        $this->actingAs($admin, 'web');

        // 1. License with ONLY membership + pos_counter (no lodging, sports, accounting, tally, hardware, member_portal)
        $posOnlyKey = $this->signTestLicense([
            'edition' => 'Bar POS Only Edition',
            'modules' => ['membership', 'pos_counter'],
        ]);
        LicenseManager::installLicenseKey($posOnlyKey);

        // Dashboard should hide Room Rack, Book Court, Guest Rooms pulse, Court Schedule, Tally & Food Contractor widgets
        $dashResponse = $this->actingAs($admin, 'web')->get('/admin');
        $dashResponse->assertStatus(200);
        $dashResponse->assertDontSee('Room Rack');
        $dashResponse->assertDontSee('Book Court');
        $dashResponse->assertDontSee('Guest Rooms (101–105)');
        $dashResponse->assertDontSee('Indoor Badminton Court');
        $dashResponse->assertDontSee('Accounts Health');
        $dashResponse->assertDontSee('Food Contractor');
        $dashResponse->assertDontSee('/admin/room-rack');
        $dashResponse->assertDontSee('/admin/court-schedule');
        $dashResponse->assertSee('Billing Counters');

        // System Settings hides Facilities & Tally tabs when unlicensed
        $settingsResponse = $this->actingAs($admin, 'web')->get('/admin/settings');
        $settingsResponse->assertStatus(200);
        $settingsResponse->assertDontSee('Facilities &amp; Timings', false);
        $settingsResponse->assertDontSee('Tally Connection', false);

        // Resources & Global search respect license gates
        $this->assertFalse(\App\Filament\Resources\MemberNotices\MemberNoticeResource::canViewAny());
        $this->assertTrue(\App\Filament\Resources\Promotions\PromotionResource::canViewAny());

        $searchProvider = app(\App\Domain\Shared\Services\ClubGlobalSearchProvider::class);
        $this->assertNull($searchProvider->getResults('room rack')->getCategories()['Operational Screens & Quick Links'] ?? null);
        $this->assertNull($searchProvider->getResults('badminton')->getCategories()['Operational Screens & Quick Links'] ?? null);

        // 2. License with sports ONLY (no lodging): sports shows up, Room Rack stays hidden
        $sportsOnlyKey = $this->signTestLicense([
            'edition' => 'Sports Club Edition',
            'modules' => ['membership', 'sports'],
        ]);
        LicenseManager::installLicenseKey($sportsOnlyKey);

        $sportsDash = $this->actingAs($admin, 'web')->get('/admin');
        $sportsDash->assertStatus(200);
        $sportsDash->assertSee('Book Court');
        $sportsDash->assertSee('Indoor Badminton Court');
        $sportsDash->assertDontSee('Room Rack');
        $sportsDash->assertDontSee('/admin/room-rack');

        // Reception user lands on court schedule (not room rack!) when lodging is unlicensed
        if ($reception) {
            $landingUrl = app(\App\Domain\Shared\Services\UserLandingService::class)->resolveHomeUrlForUser($reception);
            $this->assertStringContainsString('/admin/court-schedule', $landingUrl);
        }
    }

    public function test_member_login_tab_and_member_auth_screens_are_hidden_when_member_portal_unlicensed(): void
    {
        // 1. License WITHOUT member_portal
        $posOnlyKey = $this->signTestLicense([
            'edition' => 'Bar POS Only Edition',
            'modules' => ['membership', 'pos_counter'],
        ]);
        LicenseManager::installLicenseKey($posOnlyKey);
        $this->assertFalse(LicenseManager::isActive('member_portal'));

        // Unified login page must hide the Member Portal tab and Member panel
        $loginResponse = $this->get('/login');
        $loginResponse->assertStatus(200);
        $loginResponse->assertSee('Staff Terminal');
        $loginResponse->assertSee('Exclusively for Authorised Staff');
        $loginResponse->assertDontSee('id="tab-member"', false);
        $loginResponse->assertDontSee('id="panel-member"', false);
        $loginResponse->assertDontSee('Member Portal');

        // Attempting to force ?tab=member still keeps Staff Terminal only
        $forcedTabResponse = $this->get('/login?tab=member');
        $forcedTabResponse->assertStatus(200);
        $forcedTabResponse->assertDontSee('id="tab-member"', false);
        $forcedTabResponse->assertDontSee('id="panel-member"', false);

        // Direct GET /member/login and /member/activate are blocked by license gate
        $this->get('/member/login')->assertStatus(403);
        $this->get('/member/activate')->assertStatus(403);

        // 2. License WITH member_portal restores the tab and standalone screens
        $memberKey = $this->signTestLicense([
            'edition' => 'Full Clubhouse Edition',
            'modules' => ['membership', 'member_portal'],
        ]);
        LicenseManager::installLicenseKey($memberKey);
        $this->assertTrue(LicenseManager::isActive('member_portal'));

        $unlockedLogin = $this->get('/login');
        $unlockedLogin->assertStatus(200);
        $unlockedLogin->assertSee('id="tab-member"', false);
        $unlockedLogin->assertSee('id="panel-member"', false);
        $unlockedLogin->assertSee('Member Portal');
        $unlockedLogin->assertSee('Exclusively for Members &amp; Authorised Staff', false);

        $this->get('/member/login')->assertStatus(200);
        $this->get('/member/activate')->assertStatus(200);
    }

    public function test_roles_and_form_access_and_user_overrides_show_only_licensed_features_and_preserve_hidden_permissions(): void
    {
        $admin = User::where('username', 'admin')->first() ?? User::factory()->create();
        $receptionUser = User::where('username', 'reception')->firstOrFail();
        $receptionRole = Role::where('name', 'reception')->firstOrFail();

        // Give receptionUser a direct unlicensed permission too, to ensure EditUser preserves it across restricted saves
        $receptionUser->givePermissionTo('rooms.manage_reservations');
        $this->assertTrue($receptionRole->hasPermissionTo('rooms.view_rack'));

        // 1. Install Bar POS-only license (no lodging, sports, inventory, food_contractor, accounting, member_portal, hardware/tally)
        $posOnlyKey = $this->signTestLicense([
            'edition' => 'Bar POS Only Edition',
            'modules' => ['membership', 'pos_counter'],
        ]);
        LicenseManager::installLicenseKey($posOnlyKey);

        // Verify registry filtering
        $licensedGroups = ClubPermissionRegistry::licensedGroups();
        $this->assertArrayHasKey('pos', $licensedGroups);
        $this->assertArrayHasKey('membership', $licensedGroups);
        $this->assertArrayHasKey('inventory', $licensedGroups);
        $this->assertArrayHasKey('finance', $licensedGroups);
        $this->assertArrayHasKey('system', $licensedGroups);
        $this->assertArrayNotHasKey('frontdesk', $licensedGroups);
        $this->assertArrayNotHasKey('procurement', $licensedGroups);

        $this->actingAs($admin, 'web');

        // Roles index table reflects licensed permission total instead of full catalog
        $licensedTotal = count(ClubPermissionRegistry::licensedPermissionNames());
        $this->assertLessThan(count(ClubPermissionRegistry::permissionNames()), $licensedTotal);
        $rolesIndex = $this->get('/admin/roles');
        $rolesIndex->assertStatus(200);
        $rolesIndex->assertSee("All ({$licensedTotal} / {$licensedTotal})");

        // EditRole page hides unlicensed sections & permissions, shows licensed ones
        $editRoleHtml = $this->get("/admin/roles/{$receptionRole->id}/edit");
        $editRoleHtml->assertStatus(200);
        $editRoleHtml->assertSee('Access Counter POS Terminal (/pos)');
        $editRoleHtml->assertSee('View Member Profiles &amp; Directory (Read-Only)', false);
        $editRoleHtml->assertDontSee('Front Desk, Rooms &amp; Courts', false);
        $editRoleHtml->assertDontSee('View Guest Rooms (101–105) &amp; Bookings');
        $editRoleHtml->assertDontSee('Manage Member Portal Notices');
        $editRoleHtml->assertDontSee('Manage Inventory &amp; Stock Adjustments', false);
        $editRoleHtml->assertDontSee('Approve &amp; Pay Contractor Settlements', false);
        $editRoleHtml->assertDontSee('Post Manual Journal Entries');
        $editRoleHtml->assertDontSee('Manage Tally Sync &amp; Gate Devices', false);

        // Saving reception role under Bar POS-only plan must preserve pre-existing unlicensed DB permissions (e.g. rooms.view_rack, courts.view_schedule)
        Livewire::test(EditRole::class, ['record' => $receptionRole->getRouteKey()])
            ->set('data.permission_groups.pos', ['counter.operate', 'sales.checkout'])
            ->call('save')
            ->assertHasNoFormErrors();

        $receptionRole->refresh();
        $this->assertTrue($receptionRole->hasPermissionTo('counter.operate'));
        $this->assertFalse($receptionRole->hasPermissionTo('bills.view'));
        $this->assertTrue($receptionRole->hasPermissionTo('rooms.view_rack'));
        $this->assertTrue($receptionRole->hasPermissionTo('courts.view_schedule'));

        // EditUser Direct Permission Overrides hides unlicensed permissions AND preserves existing hidden direct permissions on save
        $editUserResponse = $this->get("/admin/users/{$receptionUser->id}/edit");
        $editUserResponse->assertStatus(200);
        $editUserResponse->assertSee('Access Counter POS Terminal (/pos)');
        $editUserResponse->assertDontSee('View Guest Rooms (101–105) &amp; Bookings');
        $editUserResponse->assertDontSee('Post Manual Journal Entries');

        Livewire::test(EditUser::class, ['record' => $receptionUser->getRouteKey()])
            ->fillForm([
                'permissions' => [Permission::findByName('counter.operate', 'web')->id],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $receptionUser->refresh();
        $this->assertTrue($receptionUser->hasDirectPermission('counter.operate'));
        $this->assertTrue($receptionUser->hasDirectPermission('rooms.manage_reservations'));
    }

    public function test_fb_pos_only_license_allows_managing_expense_categories_only_while_locking_other_gl_accounts(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->actingAs($admin, 'web');

        $assetAccount = Account::where('code', '1010')->firstOrFail();

        // 1. Membership-only license blocks AccountResource completely
        $membershipOnlyKey = $this->signTestLicense([
            'edition' => 'Membership Only',
            'modules' => ['membership'],
        ]);
        LicenseManager::installLicenseKey($membershipOnlyKey);

        $this->assertFalse(AccountResource::canViewAny());
        $this->assertFalse(AccountResource::canCreate());
        $this->get('/admin/accounts')->assertForbidden();

        // 2. F&B POS-only license (pos_counter without accounting) unlocks Expense Categories only
        $fbKey = $this->signTestLicense([
            'edition' => 'Club OS F&B Edition',
            'modules' => ['membership', 'pos_counter'],
        ]);
        LicenseManager::installLicenseKey($fbKey);

        $this->assertTrue(AccountResource::isExpenseHeadOnlyMode());
        $this->assertEquals('Expense Categories', AccountResource::getNavigationLabel());
        $this->assertEquals('Club Master Setup', AccountResource::getNavigationGroup());
        $this->assertTrue(AccountResource::canViewAny());
        $this->assertTrue(AccountResource::canCreate());
        $this->assertFalse(ExpenseResource::canViewAny());
        $this->assertFalse(AccountResource::canEdit($assetAccount));
        $this->assertFalse(AccountResource::canDelete($assetAccount));

        // Admin index renders Expense Categories without exposing Asset/Liability ledgers
        $indexResponse = $this->get('/admin/accounts');
        $indexResponse->assertOk();
        $indexResponse->assertSee('EXPENSE CATEGORIES');
        $indexResponse->assertSee('Electricity &amp; Power Charges (KSEB)', false);
        $indexResponse->assertDontSee('1010');

        // Direct edit URL for non-expense GL accounts returns 404 due to scoped Eloquent query
        $this->get("/admin/accounts/{$assetAccount->id}/edit")->assertNotFound();

        // Submitting a non-expense type under F&B Edition is rejected by Select validation
        Livewire::test(CreateAccount::class)
            ->fillForm([
                'code' => '5190',
                'name' => 'Ice, Soda & Bar Mixers',
                'type' => AccountType::REVENUE->value,
                'category' => 'F&B & Bar Operations',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['type']);

        // Creating a category normally defaults and persists strictly as type = expense
        Livewire::test(CreateAccount::class)
            ->fillForm([
                'code' => '5190',
                'name' => 'Ice, Soda & Bar Mixers',
                'category' => 'F&B & Bar Operations',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('accounts', [
            'code' => '5190',
            'name' => 'Ice, Soda & Bar Mixers',
            'type' => AccountType::EXPENSE->value,
            'is_active' => true,
        ]);

        // 3. Full Accounting license restores complete Chart of Accounts
        $accountingKey = $this->signTestLicense([
            'edition' => 'Full Suite',
            'modules' => ['membership', 'pos_counter', 'accounting'],
        ]);
        LicenseManager::installLicenseKey($accountingKey);

        $this->assertFalse(AccountResource::isExpenseHeadOnlyMode());
        $this->assertEquals('Chart of Accounts', AccountResource::getNavigationLabel());
        $this->assertEquals('Finance & Audit Ledger', AccountResource::getNavigationGroup());
        $this->assertTrue(AccountResource::canEdit($assetAccount));
    }
}
