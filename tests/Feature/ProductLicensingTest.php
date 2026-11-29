<?php

namespace Tests\Feature;

use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Shared\Services\LicenseManager;
use App\Filament\Pages\CourtSchedulePage;
use App\Filament\Pages\FinancialReportsPage;
use App\Filament\Pages\RoomRackPage;
use App\Filament\Resources\CourtBookings\CourtBookingResource;
use App\Filament\Resources\RoomReservations\RoomReservationResource;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ProductLicensingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        LicenseManager::removeInstalledLicenseKey();
    }

    protected function tearDown(): void
    {
        LicenseManager::removeInstalledLicenseKey();
        parent::tearDown();
    }

    public function test_license_manager_generates_and_verifies_valid_key(): void
    {
        $payload = [
            'club_name' => 'Calicut Cosmopolitan Club',
            'club_code' => 'CCC',
            'edition' => 'Hospitality & Bar Edition',
            'modules' => ['membership', 'pos_counter', 'inventory'],
            'expires_at' => Carbon::now()->addMonths(6)->toDateString(),
        ];

        $key = LicenseManager::generateLicenseKey($payload);
        $this->assertStringStartsWith('SKYSYS-LIC-', $key);

        $verification = LicenseManager::verifyLicenseKey($key);
        $this->assertTrue($verification['valid']);
        $this->assertEquals('active', $verification['status']);
        $this->assertEquals('Calicut Cosmopolitan Club', $verification['club_name']);
        $this->assertEquals('Hospitality & Bar Edition', $verification['edition']);
        $this->assertEquals(['membership', 'pos_counter', 'inventory'], $verification['modules']);
        $this->assertFalse($verification['is_expired']);
    }

    public function test_license_manager_rejects_tampered_key(): void
    {
        $payload = [
            'club_name' => 'Malabar Club',
            'modules' => ['membership', 'pos_counter'],
            'expires_at' => Carbon::now()->addYear()->toDateString(),
        ];

        $validKey = LicenseManager::generateLicenseKey($payload);
        $tamperedKey = $validKey . '00';

        $verification = LicenseManager::verifyLicenseKey($tamperedKey);
        $this->assertFalse($verification['valid']);
        $this->assertEquals('signature_mismatch', $verification['status']);
    }

    public function test_license_manager_detects_expired_key(): void
    {
        $payload = [
            'club_name' => 'Expired Club',
            'modules' => ['membership', 'pos_counter', 'lodging'],
            'expires_at' => Carbon::now()->subDays(5)->toDateString(),
        ];

        $key = LicenseManager::generateLicenseKey($payload);
        $verification = LicenseManager::verifyLicenseKey($key);

        $this->assertFalse($verification['valid']);
        $this->assertEquals('expired', $verification['status']);
        $this->assertTrue($verification['is_expired']);
        $this->assertEquals(['membership'], $verification['modules']);
    }

    public function test_core_membership_module_is_always_active(): void
    {
        $this->assertTrue(LicenseManager::isActive('membership'));

        // Even with an installed license having minimal modules
        $payload = [
            'club_name' => 'Minimal Club',
            'modules' => [],
            'expires_at' => Carbon::now()->addYear()->toDateString(),
        ];
        $key = LicenseManager::generateLicenseKey($payload);
        LicenseManager::installLicenseKey($key);

        $this->assertTrue(LicenseManager::isActive('membership'));
        $this->assertFalse(LicenseManager::isActive('pos_counter'));
        $this->assertFalse(LicenseManager::isActive('lodging'));
    }

    public function test_artisan_command_generates_and_installs_license(): void
    {
        $this->artisan('club:license', ['action' => 'status'])
            ->assertExitCode(0)
            ->expectsOutputToContain('SKYSYS CLUB OS - PRODUCT LICENSING STATUS');

        // Generate key via artisan
        $this->artisan('club:license', [
            'action' => 'generate',
            '--modules' => 'membership,pos_counter',
            '--edition' => 'POS Only Edition',
            '--club' => 'Test Club',
        ])
            ->assertExitCode(0)
            ->expectsOutputToContain('Official Skysys Club OS License Key Generated Successfully');

        // Generate and install key
        $key = LicenseManager::generateLicenseKey([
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

        // Reset
        $this->artisan('club:license', ['action' => 'reset'])
            ->assertExitCode(0)
            ->expectsOutputToContain('Custom license key removed');
    }

    public function test_route_gating_via_require_module_middleware(): void
    {
        $cashier = User::where('username', 'cashier1')->first() ?? User::factory()->create();

        // 1. Install license that locks POS counter
        $limitedKey = LicenseManager::generateLicenseKey([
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
        $posKey = LicenseManager::generateLicenseKey([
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
        $financeKey = LicenseManager::generateLicenseKey([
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
        $fullKey = LicenseManager::generateLicenseKey([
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
        $response->assertSee('Enter License Key', false);
        $response->assertSee('https://www.skysysonline.com/', false);
    }
}
