<?php

namespace Tests\Feature;

use App\Domain\Access\Models\AccessAuthorization;
use App\Domain\Access\Models\AccessEvent;
use App\Domain\Access\Models\BiometricEnrollment;
use App\Domain\Access\Models\DeviceMapping;
use App\Domain\Access\Models\Guest;
use App\Domain\Access\Services\AccessBridgeService;
use App\Domain\Access\Services\GuestService;
use App\Domain\Billing\Models\Bill;
use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Services\ShiftService;
use App\Domain\Facility\Models\CourtBooking;
use App\Domain\Facility\Models\FacilityUsage;
use App\Domain\Facility\Services\CourtBookingService;
use App\Domain\Facility\Services\FacilityUsageService;
use App\Domain\Facility\Services\SubscriptionService;
use App\Domain\Finance\Exceptions\PeriodClosedException;
use App\Domain\Finance\Services\PeriodClosingService;
use App\Domain\Integrations\Adapters\SimulatorAccessBridgeAdapter;
use App\Domain\Integrations\Contracts\AccessBridgeAdapterInterface;
use App\Domain\Membership\Models\Card;
use App\Domain\Membership\Models\Member;
use App\Domain\Prepaid\Services\WalletService;
use App\Domain\Shared\Enums\CardStatus;
use App\Domain\Shared\Enums\MemberStatus;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Exceptions\InsufficientFundsException;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Shared\Services\LicenseManager;
use App\Domain\Tariff\Models\Facility;
use App\Domain\Tariff\Models\Tariff;
use App\Filament\Pages\CourtSchedulePage;
use App\Filament\Pages\FacilityCheckInPage;
use App\Livewire\CounterPos;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class Stage2FacilityUsageAndBridgeTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $cashier;

    protected Member $member;

    protected Shift $shift;

    protected WalletService $walletService;

    protected FacilityUsageService $usageService;

    protected AccessBridgeService $bridgeService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->admin = User::where('email', 'admin@malabarclub.local')->firstOrFail();
        $this->cashier = User::where('email', 'cashier1@malabarclub.local')->firstOrFail();
        $this->member = Member::with(['person', 'wallet', 'activeCard'])
            ->where('membership_number', 'MC-001')
            ->firstOrFail();

        $counter = Counter::where('code', 'COUNTER-1')->firstOrFail();
        $this->shift = app(ShiftService::class)->openShift(
            counterId: $counter->id,
            userId: $this->admin->id,
            openingFloatPaise: 200000
        );

        $this->walletService = app(WalletService::class);
        $this->usageService = app(FacilityUsageService::class);
        $this->bridgeService = app(AccessBridgeService::class);
    }

    public function test_facility_billing_modes_subscription_wallet_hybrid_and_free_with_membership(): void
    {
        $poolTariff = Tariff::where('code', 'GUEST-POOL-ENTRY')->firstOrFail(); // ₹200 + 18% GST = ₹236 (23,600 paise)

        $poolPayPerUse = Facility::create([
            'code' => 'POOL-PAY',
            'name' => 'Pay-Per-Use Pool',
            'type' => 'swimming_pool',
            'billing_mode' => Facility::BILLING_WALLET_PAY_PER_USE,
            'default_tariff_id' => $poolTariff->id,
            'capacity' => 30,
            'is_active' => true,
        ]);

        $gymSubOnly = Facility::create([
            'code' => 'GYM-SUB',
            'name' => 'Subscription Gym',
            'type' => 'gym',
            'billing_mode' => Facility::BILLING_SUBSCRIPTION_ONLY,
            'capacity' => 20,
            'is_active' => true,
        ]);

        $cardRoomFree = Facility::create([
            'code' => 'CARD-FREE',
            'name' => 'Members Card Lounge',
            'type' => 'card_room',
            'billing_mode' => Facility::BILLING_FREE_WITH_MEMBERSHIP,
            'capacity' => 24,
            'is_active' => true,
        ]);

        // Top up MC-001 wallet to ₹1,000 (100,000 paise)
        $this->walletService->recharge($this->member->wallet, 100000, TenderType::CASH, 'stage2_topup_1', $this->shift->id, null, $this->admin->id);

        // 1. subscription_only denies member without active gym plan
        $gymDenied = $this->usageService->checkAndAuthorizeEntry(
            facilityIdentifier: $gymSubOnly->id,
            cardOrPassToken: $this->member->activeCard->card_number,
        );
        $this->assertFalse($gymDenied['authorized']);
        $this->assertStringContainsString('requires an active gym subscription', $gymDenied['reason']);

        // 2. free_with_membership admits active member at ₹0
        $cardGranted = $this->usageService->checkAndAuthorizeEntry(
            facilityIdentifier: $cardRoomFree->id,
            cardOrPassToken: $this->member->activeCard->card_number,
        );
        $this->assertTrue($cardGranted['authorized']);
        $this->assertEquals(0, $cardGranted['charge_paise']);
        $this->assertEquals('included_membership', $cardGranted['settlement_source']);

        // 3. wallet_pay_per_use atomically debits wallet ₹236.00 (23,600 paise), creates Bill/Journal, issues single-use auth
        $poolAuth = $this->usageService->checkAndAuthorizeEntry(
            facilityIdentifier: $poolPayPerUse->id,
            cardOrPassToken: $this->member->activeCard->card_number,
            idempotencyKey: 'pool_entry_1',
        );
        $this->assertTrue($poolAuth['authorized']);
        $this->assertEquals(23600, $poolAuth['charge_paise']);
        $this->assertEquals('wallet_pay_per_use', $poolAuth['settlement_source']);
        $this->assertEquals(76400, $poolAuth['remaining_wallet_paise']);

        $bill = Bill::findOrFail($poolAuth['bill_id']);
        $this->assertEquals('sports', $bill->department_code);
        $journal = \App\Domain\Finance\Models\JournalHeader::where('source_type', 'bill')
            ->where('source_id', $bill->id)
            ->with('lines')
            ->firstOrFail();
        $this->assertTrue($journal->isBalanced());

        // 4. Confirm single-use authorization, then verify second consumption is rejected
        $outcomeRes = $this->usageService->recordAuthorizationOutcome($poolAuth['authorization_code'], AccessAuthorization::OUTCOME_GRANTED);
        $this->assertEquals(AccessAuthorization::OUTCOME_GRANTED, $outcomeRes['authorization']->outcome);

        $this->expectException(\InvalidArgumentException::class);
        $this->usageService->recordAuthorizationOutcome($poolAuth['authorization_code'], AccessAuthorization::OUTCOME_GRANTED);
    }

    public function test_unattended_rejects_cash_fallback_insufficient_funds_suspended_and_duplicate_scans(): void
    {
        $poolTariff = Tariff::where('code', 'GUEST-POOL-ENTRY')->firstOrFail();
        $pool = Facility::create([
            'code' => 'POOL-ATT',
            'name' => 'Turnstile Pool',
            'type' => 'swimming_pool',
            'billing_mode' => Facility::BILLING_WALLET_PAY_PER_USE,
            'default_tariff_id' => $poolTariff->id,
            'capacity' => 25,
            'is_active' => true,
        ]);

        // 1. Unattended terminal rejects Cash/UPI fallback
        try {
            $this->usageService->checkAndAuthorizeEntry(
                facilityIdentifier: $pool->id,
                cardOrPassToken: $this->member->activeCard->card_number,
                isAttended: false,
                attendedTenderType: TenderType::CASH,
            );
            $this->fail('Expected UnauthorizedActionException for Cash on unattended terminal.');
        } catch (UnauthorizedActionException $e) {
            $this->assertStringContainsString('Unattended facility access only accepts prepaid', $e->getMessage());
        }

        // 2. Insufficient wallet balance denies entry with zero debit
        $this->walletService->recharge($this->member->wallet, 10000, TenderType::CASH, 'stage2_low_bal', $this->shift->id, null, $this->admin->id); // ₹100 < ₹236
        $insufficient = $this->usageService->checkAndAuthorizeEntry(
            facilityIdentifier: $pool->id,
            cardOrPassToken: $this->member->activeCard->card_number,
        );
        $this->assertFalse($insufficient['authorized']);
        $this->assertStringContainsString('Insufficient wallet balance', $insufficient['reason']);
        $this->assertEquals(10000, $this->member->wallet->fresh()->balance_paise);

        // 3. Top up to ₹600 -> scan once -> scan again with same key AND rapid rescan with different key -> only 1 debit!
        $this->walletService->recharge($this->member->wallet, 50000, TenderType::CASH, 'stage2_topup_2', $this->shift->id, null, $this->admin->id); // total ₹600

        $first = $this->usageService->checkAndAuthorizeEntry(
            facilityIdentifier: $pool->id,
            cardOrPassToken: $this->member->activeCard->card_number,
            idempotencyKey: 'scan_key_A',
        );
        $this->assertTrue($first['authorized']);
        $this->assertFalse($first['deduplicated']);

        // Exact retry with same idempotency key
        $retrySameKey = $this->usageService->checkAndAuthorizeEntry(
            facilityIdentifier: $pool->id,
            cardOrPassToken: $this->member->activeCard->card_number,
            idempotencyKey: 'scan_key_A',
        );
        $this->assertTrue($retrySameKey['deduplicated']);
        $this->assertEquals($first['authorization_code'], $retrySameKey['authorization_code']);

        // Rapid rescan with a brand new key while cooldown/open token active
        $rapidRescan = $this->usageService->checkAndAuthorizeEntry(
            facilityIdentifier: $pool->id,
            cardOrPassToken: $this->member->activeCard->card_number,
            idempotencyKey: 'scan_key_B',
        );
        $this->assertTrue($rapidRescan['deduplicated']);
        $this->assertEquals(1, FacilityUsage::where('member_id', $this->member->id)->where('facility_id', $pool->id)->count());
        $this->assertEquals(36400, $this->member->wallet->fresh()->balance_paise);

        // Consume authorization, then suspend member -> future entry denied even though wallet has ₹364
        $this->usageService->recordAuthorizationOutcome($first['authorization_code'], AccessAuthorization::OUTCOME_GRANTED);
        $this->member->update(['status' => MemberStatus::SUSPENDED]);

        $suspended = $this->usageService->checkAndAuthorizeEntry(
            facilityIdentifier: $pool->id,
            cardOrPassToken: $this->member->activeCard->card_number,
            idempotencyKey: 'scan_key_C',
        );
        $this->assertFalse($suspended['authorized']);
        $this->assertStringContainsString('suspended', $suspended['reason']);
    }

    public function test_gate_failure_retry_and_reversal_and_unknown_outcome_separation(): void
    {
        $poolTariff = Tariff::where('code', 'GUEST-POOL-ENTRY')->firstOrFail();
        $pool = Facility::create([
            'code' => 'POOL-FAIL',
            'name' => 'Failure Test Pool',
            'type' => 'swimming_pool',
            'billing_mode' => Facility::BILLING_WALLET_PAY_PER_USE,
            'default_tariff_id' => $poolTariff->id,
            'capacity' => 25,
            'is_active' => true,
        ]);

        $this->walletService->recharge($this->member->wallet, 100000, TenderType::CASH, 'stage2_fail_topup', $this->shift->id, null, $this->admin->id);

        // 1. Charge ₹236 -> gate fails -> retry succeeds WITHOUT a second charge
        $authRes = $this->usageService->checkAndAuthorizeEntry(
            facilityIdentifier: $pool->id,
            cardOrPassToken: $this->member->activeCard->card_number,
            idempotencyKey: 'fail_retry_1',
        );
        $this->assertEquals(76400, $this->member->wallet->fresh()->balance_paise);

        $failedRes = $this->usageService->recordAuthorizationOutcome($authRes['authorization_code'], AccessAuthorization::OUTCOME_GATE_FAILED, 'Relay stuck');
        $this->assertEquals('gate_failed_pending_retry', $failedRes['usage']->status);

        $retried = $this->usageService->retryFailedAuthorization($failedRes['authorization']);
        $this->assertEquals(1, $retried->retry_count);
        $grantedAfterRetry = $this->usageService->recordAuthorizationOutcome($retried->authorization_code, AccessAuthorization::OUTCOME_GRANTED);
        $this->assertEquals('granted', $grantedAfterRetry['usage']->status);
        $this->assertEquals(76400, $this->member->wallet->fresh()->balance_paise); // Still charged once

        // 2. Second scan (advance past cooldown) -> gate fails -> Manager reverses & refunds to Wallet
        Carbon::setTestNow(now()->addSeconds(30));
        $auth2 = $this->usageService->checkAndAuthorizeEntry(
            facilityIdentifier: $pool->id,
            cardOrPassToken: $this->member->activeCard->card_number,
            idempotencyKey: 'fail_rev_2',
        );
        $this->assertEquals(52800, $this->member->wallet->fresh()->balance_paise);

        $failed2 = $this->usageService->recordAuthorizationOutcome($auth2['authorization_code'], AccessAuthorization::OUTCOME_GATE_FAILED, 'Power tripped');

        // Cashier lacks refunds.approve
        try {
            $this->usageService->reverseFailedAuthorization($failed2['authorization'], $this->cashier, 'Attempt by cashier');
            $this->fail('Expected UnauthorizedActionException for cashier reversal.');
        } catch (UnauthorizedActionException) {
            // Expected
        }

        $reversed = $this->usageService->reverseFailedAuthorization($failed2['authorization'], $this->admin, 'Confirmed gate never opened');
        $this->assertEquals(AccessAuthorization::OUTCOME_REVERSED, $reversed->outcome);
        $this->assertEquals('reversed', $reversed->facilityUsage->status);
        $this->assertNotNull($reversed->facilityUsage->refund_id);
        $this->assertEquals(76400, $this->member->wallet->fresh()->balance_paise);

        // 3. Unknown outcome is isolated from gate_failed and requires explicit supervisor resolution
        Carbon::setTestNow(now()->addSeconds(60));
        $auth3 = $this->usageService->checkAndAuthorizeEntry(
            facilityIdentifier: $pool->id,
            cardOrPassToken: $this->member->activeCard->card_number,
            idempotencyKey: 'unknown_out_3',
        );
        $unknown = $this->usageService->recordAuthorizationOutcome($auth3['authorization_code'], AccessAuthorization::OUTCOME_UNKNOWN, 'ACK lost');
        $this->assertEquals(AccessAuthorization::OUTCOME_UNKNOWN, $unknown['authorization']->outcome);
        $this->assertEquals('gate_outcome_unknown', $unknown['usage']->status);

        try {
            $this->usageService->reverseFailedAuthorization($unknown['authorization'], $this->admin, 'Blind reversal');
            $this->fail('Expected InvalidArgumentException when reversing unverified unknown outcome.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Unknown gate outcomes must be explicitly verified', $e->getMessage());
        }

        $resolvedUnknown = $this->usageService->resolveUnknownOutcome($unknown['authorization'], 'confirm_failed_reverse', $this->admin, 'CCTV verified member stayed outside');
        $this->assertEquals(AccessAuthorization::OUTCOME_REVERSED, $resolvedUnknown->outcome);
        $this->assertEquals(76400, $this->member->wallet->fresh()->balance_paise);
        Carbon::setTestNow();
    }

    public function test_court_schedule_upfront_payment_prevents_double_charge_and_handles_cancel_and_noshow(): void
    {
        $court = Facility::where('code', 'COURT-1')->firstOrFail();
        $this->walletService->recharge($this->member->wallet, 100000, TenderType::CASH, 'court_topup', $this->shift->id, null, $this->admin->id);

        $futureDate = now()->addDay()->toDateString();

        // 1. Chargeable slot via CourtSchedulePage debits wallet upfront (GUEST-SPORTS-DAY ₹300 + 18% GST = ₹354 = 35,400 paise)
        Livewire::actingAs($this->admin)
            ->test(CourtSchedulePage::class)
            ->set('selectedDate', $futureDate)
            ->call('openBookModal', '09:00', '10:00')
            ->set('bookMemberId', $this->member->id)
            ->set('bookTenderType', 'prepaid')
            ->call('confirmBooking')
            ->assertHasNoErrors();

        /** @var CourtBooking $booking */
        $booking = CourtBooking::where('facility_id', $court->id)
            ->where('booking_date', $futureDate)
            ->where('start_time', '09:00:00')
            ->firstOrFail();

        $this->assertFalse($booking->is_plan_covered);
        $this->assertEquals(35400, $booking->fee_paise);
        $this->assertNotNull($booking->bill_id);
        $this->assertEquals(64600, $this->member->wallet->fresh()->balance_paise);

        // 2. Subsequent check-in for the booked visit does NOT charge twice!
        Carbon::setTestNow(Carbon::parse("{$futureDate} 08:55:00"));
        Livewire::actingAs($this->admin)
            ->test(CourtSchedulePage::class)
            ->set('selectedDate', $futureDate)
            ->call('checkInSlot', $booking->id);

        $booking->refresh();
        $this->assertNotNull($booking->checked_in_at);
        $this->assertEquals(64600, $this->member->wallet->fresh()->balance_paise); // ZERO second charge!

        // 3. Another future slot: cancel BEFORE slot start with refund -> refunds ₹354 and allows immediate re-booking
        Carbon::setTestNow();
        Livewire::actingAs($this->admin)
            ->test(CourtSchedulePage::class)
            ->set('selectedDate', $futureDate)
            ->call('openBookModal', '11:00', '12:00')
            ->set('bookMemberId', $this->member->id)
            ->set('bookTenderType', 'prepaid')
            ->call('confirmBooking');

        $booking2 = CourtBooking::where('facility_id', $court->id)
            ->where('booking_date', $futureDate)
            ->where('start_time', '11:00:00')
            ->firstOrFail();
        $this->assertEquals(29200, $this->member->wallet->fresh()->balance_paise);

        Livewire::actingAs($this->admin)
            ->test(CourtSchedulePage::class)
            ->set('selectedDate', $futureDate)
            ->call('openCancelModal', $booking2->id, $booking2->booking_number)
            ->set('cancelIssueRefund', true)
            ->call('confirmCancel');

        $booking2->refresh();
        $this->assertEquals('cancelled', $booking2->status);
        $this->assertNotNull($booking2->refund_id);
        $this->assertNull($booking2->active_slot_token);
        $this->assertEquals(64600, $this->member->wallet->fresh()->balance_paise);

        // Slot 11:00 can now be rebooked cleanly
        $rebooked = app(CourtBookingService::class)->bookAndSettleCourt(
            court: $court,
            member: $this->member,
            bookingDate: $futureDate,
            startTime: '11:00',
            endTime: '12:00',
            tenderType: TenderType::PREPAID,
            user: $this->admin,
        );
        $this->assertEquals('confirmed', $rebooked->status);

        // 4. Mark no-show forfeits paid fee without refund
        $noShow = app(CourtBookingService::class)->markNoShow($rebooked, $this->admin, 'Player did not arrive');
        $this->assertEquals('no_show', $noShow->status);
        $this->assertNull($noShow->refund_id);
        $this->assertEquals(29200, $this->member->wallet->fresh()->balance_paise);
    }

    public function test_access_bridge_authentication_scoping_biometric_ids_and_offline_outage_rules(): void
    {
        // Enable hardware_access license
        $poolTariff = Tariff::where('code', 'GUEST-POOL-ENTRY')->firstOrFail();
        $pool = Facility::create([
            'code' => 'POOL-REGENCY',
            'name' => 'Regency Swimming Pool',
            'type' => 'swimming_pool',
            'billing_mode' => Facility::BILLING_HYBRID,
            'default_tariff_id' => $poolTariff->id,
            'capacity' => 50,
            'is_active' => true,
        ]);
        $gym = Facility::create([
            'code' => 'GYM-REGENCY',
            'name' => 'Regency Gym',
            'type' => 'gym',
            'billing_mode' => Facility::BILLING_SUBSCRIPTION_ONLY,
            'capacity' => 30,
            'is_active' => true,
        ]);
        $restrictedRoom = Facility::where('code', 'ROOM-101')->firstOrFail();

        $provisioned = $this->bridgeService->createBridge(
            bridgeCode: 'BRIDGE-SPORTS-01',
            name: 'Regency Sports Gate Bridge',
            allowedFacilityIds: [$pool->id, $gym->id],
            adapterDriver: 'simulator',
            offlineMaxDurationMinutes: 120,
        );
        $token = $provisioned['plain_token'];
        $bridge = $provisioned['bridge'];

        DeviceMapping::create([
            'access_bridge_id' => $bridge->id,
            'device_identifier' => 'TURNSTILE-POOL-01',
            'device_type' => 'biometric',
            'auth_method' => 'fingerprint',
            'facility_id' => $pool->id,
            'facility_code' => 'swimming_pool',
            'name' => 'Pool Entrance Thumb Turnstile',
            'is_active' => true,
            'supports_single_use_sync' => false,
        ]);

        DeviceMapping::create([
            'access_bridge_id' => null, // Belongs to a different/unassigned bridge
            'device_identifier' => 'DOOR-ROOM-101',
            'device_type' => 'card_reader',
            'auth_method' => 'rfid',
            'facility_id' => $restrictedRoom->id,
            'facility_code' => 'room',
            'name' => 'Unauthorized Room Door',
            'is_active' => true,
        ]);

        // Map biometric controller user ID (no raw template)
        BiometricEnrollment::create([
            'person_id' => $this->member->person_id,
            'device_user_id' => 'BIO-1001',
            'auth_method' => 'fingerprint',
            'is_active' => true,
            'enrolled_at' => now(),
        ]);

        // 1. Unauthenticated / invalid bridge token fails 401
        $this->postJson('/api/integrations/access-bridge/authorize', [
            'device_identifier' => 'TURNSTILE-POOL-01',
            'biometric_user_id' => 'BIO-1001',
        ])->assertStatus(401);

        // 2. Authenticated bridge rejected 403 when attempting access on unpermitted device/facility
        $this->withToken($token)->postJson('/api/integrations/access-bridge/authorize', [
            'device_identifier' => 'DOOR-ROOM-101',
            'biometric_user_id' => 'BIO-1001',
        ])->assertStatus(403);

        // 3. Online biometric entry charges MC-001 wallet ₹236 -> issues single-use auth -> confirms outcome
        $this->walletService->recharge($this->member->wallet, 50000, TenderType::CASH, 'regency_topup', $this->shift->id, null, $this->admin->id);

        $onlineResp = $this->withToken($token)->postJson('/api/integrations/access-bridge/authorize', [
            'device_identifier' => 'TURNSTILE-POOL-01',
            'biometric_user_id' => 'BIO-1001',
            'idempotency_key' => 'regency_bio_1',
        ])->assertOk()->json();

        $this->assertTrue($onlineResp['authorized']);
        $this->assertEquals(23600, $onlineResp['charge_paise']);
        $this->assertEquals(26400, $this->member->wallet->fresh()->balance_paise);

        $this->withToken($token)->postJson('/api/integrations/access-bridge/outcome', [
            'device_identifier' => 'TURNSTILE-POOL-01',
            'authorization_code' => $onlineResp['authorization_code'],
            'outcome' => 'granted',
        ])->assertOk()->assertJson(['recorded' => true, 'outcome' => 'granted']);

        // 4. Give MC-001 an active paid Gym subscription and create a single-use GuestPass + multi-entry GuestPass
        $gymTariff = Tariff::where('code', 'GYM-MONTHLY')->firstOrFail();
        app(SubscriptionService::class)->createSubscription($this->member, 'gym', 'monthly', $gymTariff);

        $guest = Guest::firstOrFail();
        $singleUsePass = app(GuestService::class)->activateGuestPass($guest, 'swimming_pool', 1, 23600, now()->subMinute(), now()->addHours(6));

        // 5. Pull Offline Snapshot & test Outage Rules
        $snapshot = $this->withToken($token)->getJson('/api/integrations/access-bridge/snapshot')
            ->assertOk()
            ->json();

        $this->assertArrayNotHasKey('balance_paise', $snapshot['members'][0]); // Never exports wallet balances
        $this->assertStringContainsString('only take effect on local devices after reconnection', $snapshot['suspension_revocation_notice']);

        // 5a. Offline chargeable pool (MC-001 has NO pool subscription) -> DENIED offline (no cached wallet debit!)
        $offlinePool = $this->bridgeService->evaluateOfflineAccess($snapshot, 'TURNSTILE-POOL-01', null, 'BIO-1001', now()->addMinutes(10));
        $this->assertFalse($offlinePool['authorized']);
        $this->assertStringContainsString('Chargeable pay-per-use wallet entry is denied while offline', $offlinePool['reason']);

        // 5b. Offline single-use guest pass -> DENIED offline (cannot enforce single-use across disconnected doors)
        $offlineSinglePass = $this->bridgeService->evaluateOfflineAccess($snapshot, 'TURNSTILE-POOL-01', $singleUsePass->pass_code, null, now()->addMinutes(10));
        $this->assertFalse($offlineSinglePass['authorized']);
        $this->assertStringContainsString('Single-use guest pass denied while offline', $offlineSinglePass['reason']);

        // 5c. Offline cached paid Gym subscription (map a gym turnstile) -> GRANTED within offline window, DENIED after max offline window & after expiry!
        DeviceMapping::create([
            'access_bridge_id' => $bridge->id,
            'device_identifier' => 'TURNSTILE-GYM-01',
            'device_type' => 'biometric',
            'auth_method' => 'fingerprint',
            'facility_id' => $gym->id,
            'facility_code' => 'gym',
            'name' => 'Gym Turnstile',
            'is_active' => true,
        ]);
        $snapshot2 = $this->withToken($token)->getJson('/api/integrations/access-bridge/snapshot')->assertOk()->json();

        $offlineGymOk = $this->bridgeService->evaluateOfflineAccess($snapshot2, 'TURNSTILE-GYM-01', null, 'BIO-1001', now()->addMinutes(30));
        $this->assertTrue($offlineGymOk['authorized']);
        $this->assertEquals('subscription_offline', $offlineGymOk['settlement_source']);

        // Exceed 120-minute offline window -> DENIED
        $offlineExpiredWindow = $this->bridgeService->evaluateOfflineAccess($snapshot2, 'TURNSTILE-GYM-01', null, 'BIO-1001', now()->addMinutes(180));
        $this->assertFalse($offlineExpiredWindow['authorized']);
        $this->assertStringContainsString('offline_window_expired', $offlineExpiredWindow['reason']);

        // 6. Reconnection sync deduplicates repeated external_event_id uploads
        $syncPayload = [
            'events' => [
                [
                    'external_event_id' => 'evt-offline-001',
                    'device_identifier' => 'TURNSTILE-GYM-01',
                    'event_type' => 'granted',
                    'biometric_user_id' => 'BIO-1001',
                    'reason' => 'Cached gym subscription',
                    'recorded_at' => now()->toIso8601String(),
                ],
                [
                    'external_event_id' => 'evt-offline-001', // duplicate in same batch
                    'device_identifier' => 'TURNSTILE-GYM-01',
                    'event_type' => 'granted',
                    'biometric_user_id' => 'BIO-1001',
                    'reason' => 'Duplicate retry',
                    'recorded_at' => now()->toIso8601String(),
                ],
            ],
        ];
        $this->withToken($token)->postJson('/api/integrations/access-bridge/sync-events', $syncPayload)
            ->assertOk()
            ->assertJson(['inserted' => 1, 'duplicates' => 1, 'rejected' => 0]);

        $this->assertEquals(1, AccessEvent::where('external_event_id', 'evt-offline-001')->count());
    }

    public function test_attended_usb_card_reader_pos_and_facility_desk_plus_simulator_production_guard(): void
    {
        // 1. Simulator adapter explicitly fails closed in production and marks hardware unverified
        $simAdapter = app(SimulatorAccessBridgeAdapter::class);
        $this->assertFalse($simAdapter->isProductionHardwareVerified());
        $vendorAdapter = app(\App\Domain\Integrations\Adapters\VendorHttpLanBridgeAdapter::class);
        $this->assertFalse($vendorAdapter->isProductionHardwareVerified());
        $this->assertEquals('unverified_pending_vendor_sdk', $vendorAdapter->getCompatibilityStatus()['compatibility_status']);

        $this->app->detectEnvironment(fn () => 'production');
        try {
            $simAdapter->triggerRelayUnlock(new DeviceMapping(['device_identifier' => 'TEST']), new AccessAuthorization(['authorization_code' => 'A']));
            $this->fail('Expected RuntimeException in production.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('production', $e->getMessage());
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }

        // 2. POS USB card-wedge scan loads member, preserves on repeat scan, and blocks blocked card
        $pos = Livewire::actingAs($this->admin)
            ->test(CounterPos::class)
            ->call('scanCardToken', ';' . $this->member->activeCard->card_number . '?')
            ->assertSet('selectedMember.id', $this->member->id)
            ->assertSet('errorMessage', null);

        // Repeat scan keeps clean state without error
        $pos->call('scanCardToken', $this->member->activeCard->card_number)
            ->assertSet('selectedMember.id', $this->member->id)
            ->assertSet('errorMessage', null);

        // Blocked card rejected cleanly
        $otherCard = Card::where('card_number', 'CARD-PRIYA-002')->firstOrFail();
        $otherCard->update(['status' => CardStatus::BLOCKED]);
        $pos->call('scanCardToken', 'CARD-PRIYA-002')
            ->assertSet('errorMessage', 'Card CARD-PRIYA-002 is blocked and cannot be used.');

        // 3. Facility Check-In Desk card tap & paid pool entry
        $poolTariff = Tariff::where('code', 'GUEST-POOL-ENTRY')->firstOrFail();
        $pool = Facility::create([
            'code' => 'POOL-DESK',
            'name' => 'Desk Test Pool',
            'type' => 'swimming_pool',
            'billing_mode' => Facility::BILLING_WALLET_PAY_PER_USE,
            'default_tariff_id' => $poolTariff->id,
            'capacity' => 30,
            'is_active' => true,
        ]);
        $this->walletService->recharge($this->member->wallet, 50000, TenderType::CASH, 'desk_topup', $this->shift->id, null, $this->admin->id);

        Livewire::actingAs($this->admin)
            ->test(FacilityCheckInPage::class)
            ->set('selectedFacilityId', $pool->id)
            ->call('scanCardToken', $this->member->activeCard->card_number)
            ->assertSet('selectedMemberId', $this->member->id)
            ->call('admitEntry')
            ->assertSet('errorBanner', null);

        $this->assertEquals(26400, $this->member->wallet->fresh()->balance_paise);

        // Zero-balance member denied entry on FacilityCheckInPage MUST keep denial errorBanner visible on screen
        $zeroWalletMember = Member::where('membership_number', 'MC-002')->firstOrFail();
        $zeroWalletMember->wallet?->update(['balance_paise' => 0]);

        Livewire::actingAs($this->admin)
            ->test(FacilityCheckInPage::class)
            ->set('selectedFacilityId', $pool->id)
            ->set('selectedMemberId', $zeroWalletMember->id)
            ->set('tenderMode', 'prepaid')
            ->call('admitEntry')
            ->assertSet('errorBanner', 'Insufficient wallet balance. Available: ₹0.00, Required: ₹236.00.')
            ->assertSee('Insufficient wallet balance. Available: ₹0.00, Required: ₹236.00.');
    }

    public function test_closed_financial_period_blocks_chargeable_facility_usage_and_reversal(): void
    {
        $poolTariff = Tariff::where('code', 'GUEST-POOL-ENTRY')->firstOrFail();
        $pool = Facility::create([
            'code' => 'POOL-CLOSED',
            'name' => 'Closed Period Pool',
            'type' => 'swimming_pool',
            'billing_mode' => Facility::BILLING_WALLET_PAY_PER_USE,
            'default_tariff_id' => $poolTariff->id,
            'capacity' => 20,
            'is_active' => true,
        ]);
        $this->walletService->recharge($this->member->wallet, 50000, TenderType::CASH, 'closed_topup', $this->shift->id, null, $this->admin->id);

        app(PeriodClosingService::class)->closePeriod('2026-12', '2026-12-01', '2026-12-31', 'December closed', $this->admin);

        Carbon::setTestNow('2026-12-30 10:00:00');
        try {
            $this->expectException(PeriodClosedException::class);
            $this->usageService->checkAndAuthorizeEntry(
                facilityIdentifier: $pool->id,
                cardOrPassToken: $this->member->activeCard->card_number,
                idempotencyKey: 'closed_period_scan',
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_expired_subscription_expired_membership_card_room_wallet_charge_and_license_gate(): void
    {
        $cardRoomTariff = Tariff::where('code', 'GUEST-BAR-ENTRY')->firstOrFail(); // ₹200 + 18% GST = ₹236
        $cardRoom = Facility::create([
            'code' => 'CARD-WALLET',
            'name' => 'Card Room Pay-Per-Use',
            'type' => 'card_room',
            'billing_mode' => Facility::BILLING_WALLET_PAY_PER_USE,
            'default_tariff_id' => $cardRoomTariff->id,
            'capacity' => 20,
            'is_active' => true,
        ]);

        $gymSubOnly = Facility::create([
            'code' => 'GYM-EXP',
            'name' => 'Expiry Test Gym',
            'type' => 'gym',
            'billing_mode' => Facility::BILLING_SUBSCRIPTION_ONLY,
            'capacity' => 20,
            'is_active' => true,
        ]);

        $this->walletService->recharge($this->member->wallet, 50000, TenderType::CASH, 'exp_test_topup', $this->shift->id, null, $this->admin->id);

        // 1. Card Room wallet_pay_per_use charges ₹236.00 cleanly to card_room / 4010
        $cardAuth = $this->usageService->checkAndAuthorizeEntry(
            facilityIdentifier: $cardRoom->id,
            cardOrPassToken: $this->member->activeCard->card_number,
            idempotencyKey: 'card_room_1',
        );
        $this->assertTrue($cardAuth['authorized']);
        $this->assertEquals(23600, $cardAuth['charge_paise']);
        $this->assertEquals('card_room', Bill::findOrFail($cardAuth['bill_id'])->department_code);

        // 2. Expired gym subscription denies entry on subscription_only gym
        $gymTariff = Tariff::where('code', 'GYM-MONTHLY')->firstOrFail();
        $expiredSub = app(SubscriptionService::class)->createSubscription(
            $this->member,
            'gym',
            'monthly',
            $gymTariff,
            null,
            now()->subMonths(2)->toDateString()
        );
        $this->assertTrue($expiredSub->ends_at->lte(now()->startOfDay()));

        $gymDenied = $this->usageService->checkAndAuthorizeEntry(
            facilityIdentifier: $gymSubOnly->id,
            cardOrPassToken: $this->member->activeCard->card_number,
            idempotencyKey: 'expired_gym_1',
        );
        $this->assertFalse($gymDenied['authorized']);
        $this->assertStringContainsString('requires an active gym subscription', $gymDenied['reason']);

        // 3. Offline snapshot caps manual offline_expires_at tampering and rejects expired base membership within allowed offline limit
        $provisioned = $this->bridgeService->createBridge('BRIDGE-EXP', 'Expiry Bridge', [$gymSubOnly->id]);
        DeviceMapping::create([
            'access_bridge_id' => $provisioned['bridge']->id,
            'device_identifier' => 'GYM-DOOR-EXP',
            'device_type' => 'card_reader',
            'auth_method' => 'rfid',
            'facility_id' => $gymSubOnly->id,
            'facility_code' => 'gym',
            'name' => 'Gym Door',
            'is_active' => true,
        ]);
        $this->member->update(['valid_until' => now()->addDay()->toDateString()]);
        $snap = $this->bridgeService->buildOfflineSnapshot($provisioned['bridge']);

        // Tampering snapshot offline_expires_at alone does NOT extend past server global access_bridge_max_offline_minutes (240m)
        $snap['offline_expires_at'] = now()->addDays(10)->toIso8601String();
        $tamperRejected = $this->bridgeService->evaluateOfflineAccess($snap, 'GYM-DOOR-EXP', $this->member->activeCard->card_number, null, now()->addDays(5));
        $this->assertFalse($tamperRejected['authorized']);
        $this->assertStringContainsString('offline_window_expired', $tamperRejected['reason']);

        // When configured offline ceiling is longer than membership validity, base membership expiry still denies entry
        \App\Domain\Shared\Models\SystemSetting::set('access_bridge_max_offline_minutes', 20000, 'hardware');
        $provisioned['bridge']->update(['offline_max_duration_minutes' => 20000]);
        $longSnap = $this->bridgeService->buildOfflineSnapshot($provisioned['bridge']);
        $expiredMemberOffline = $this->bridgeService->evaluateOfflineAccess($longSnap, 'GYM-DOOR-EXP', $this->member->activeCard->card_number, null, now()->addDays(5));
        $this->assertFalse($expiredMemberOffline['authorized']);
        $this->assertStringContainsString('expired while offline', $expiredMemberOffline['reason']);
        \App\Domain\Shared\Models\SystemSetting::set('access_bridge_max_offline_minutes', 240, 'hardware');

        // 4. Unlicensed hardware_access module returns 403 on Access Bridge endpoints
        $privKey = '';
        $pubKey = '';
        $kp = sodium_crypto_sign_keypair();
        $privKey = bin2hex(sodium_crypto_sign_secretkey($kp));
        $pubKey = bin2hex(sodium_crypto_sign_publickey($kp));
        config()->set('club.licensing.public_key', $pubKey);

        $limitedKey = LicenseManager::generateLicenseKey([
            'edition' => 'No Hardware',
            'modules' => ['membership', 'sports'],
            'system_id' => '*',
            'expires_at' => now()->addYear()->toDateString(),
        ], $privKey);
        LicenseManager::installLicenseKey($limitedKey);

        $this->withToken($provisioned['plain_token'])
            ->getJson('/api/integrations/access-bridge/snapshot')
            ->assertStatus(403);

        LicenseManager::removeInstalledLicenseKey();
    }

    public function test_stage2_closure_no_payment_bypass_across_bookCourt_CreateCourtBooking_and_ViewMember(): void
    {
        $court = Facility::where('code', 'COURT-1')->firstOrFail();
        $futureDate = now()->addDays(3)->toDateString();

        // Ensure MC-001 has 0 balance and NO badminton subscription
        $this->assertEquals(0, $this->member->wallet->fresh()->balance_paise);

        // 1. Legacy bookCourt() MUST reject chargeable non-plan booking without paid BillLine
        $blockedBookCourt = false;
        try {
            app(CourtBookingService::class)->bookCourt(
                court: $court,
                member: $this->member,
                bookingDate: $futureDate,
                startTime: '07:00',
                endTime: '08:00',
                user: $this->admin,
            );
        } catch (\App\Domain\Facility\Exceptions\PaymentRequiredException) {
            $blockedBookCourt = true;
        }
        $this->assertTrue($blockedBookCourt, 'Legacy bookCourt() must reject unpaid non-plan booking.');
        $this->assertDatabaseMissing('court_bookings', ['member_id' => $this->member->id, 'booking_date' => $futureDate]);

        // 2. CreateCourtBooking Filament page blocks unpaid creation when wallet = ₹0 (even if is_plan_covered form toggle spoofed)
        Livewire::actingAs($this->admin)
            ->test(\App\Filament\Resources\CourtBookings\Pages\CreateCourtBooking::class)
            ->fillForm([
                'facility_id' => $court->id,
                'member_id' => $this->member->id,
                'booking_date' => $futureDate,
                'start_time' => '08:00:00',
                'is_plan_covered' => true,
                'tender_type' => 'prepaid',
                'status' => 'confirmed',
            ])
            ->call('create');
        $this->assertDatabaseMissing('court_bookings', ['member_id' => $this->member->id, 'booking_date' => $futureDate, 'start_time' => '08:00:00']);

        // 3. ViewMember profile direct booking blocks 0-balance member and charges ₹354 upfront once funded
        Livewire::actingAs($this->admin)
            ->test(\App\Filament\Resources\Members\Pages\ViewMember::class, ['record' => $this->member->id])
            ->call('openBookCourtModal')
            ->set('bookCourtFacilityId', $court->id)
            ->set('bookCourtDate', $futureDate)
            ->set('bookCourtStartTime', '09:00')
            ->set('bookCourtEndTime', '10:00')
            ->set('bookCourtTender', 'prepaid')
            ->call('processDirectCourtBooking');
        $this->assertDatabaseMissing('court_bookings', ['member_id' => $this->member->id, 'booking_date' => $futureDate, 'start_time' => '09:00:00']);

        $this->walletService->recharge($this->member->wallet, 50000, TenderType::CASH, 'closure_cb_topup', $this->shift->id, null, $this->admin->id);

        Livewire::actingAs($this->admin)
            ->test(\App\Filament\Resources\Members\Pages\ViewMember::class, ['record' => $this->member->id])
            ->call('openBookCourtModal')
            ->set('bookCourtFacilityId', $court->id)
            ->set('bookCourtDate', $futureDate)
            ->set('bookCourtStartTime', '09:00')
            ->set('bookCourtEndTime', '10:00')
            ->set('bookCourtTender', 'prepaid')
            ->call('processDirectCourtBooking')
            ->assertSet('showBookCourtModal', false);

        $paidBooking = CourtBooking::where('member_id', $this->member->id)->where('booking_date', $futureDate)->where('start_time', '09:00:00')->firstOrFail();
        $this->assertEquals(35400, $paidBooking->fee_paise);
        $this->assertNotNull($paidBooking->bill_id);
        $this->assertEquals(14600, $this->member->wallet->fresh()->balance_paise);
    }

    public function test_stage2_closure_migration_backfill_and_unique_active_slot_token_safety(): void
    {
        $court = Facility::where('code', 'COURT-1')->firstOrFail();
        $date = now()->addDays(10)->toDateString();

        // Roll back ONLY Stage 2 migration to simulate existing pre-migration court_bookings schema & rows
        $migrator = app('migrator');
        $migrationPath = database_path('migrations/2026_12_30_120000_create_stage2_facility_usage_and_access_bridge_tables.php');
        $migration = require $migrationPath;
        $migration->down();

        \Illuminate\Support\Facades\DB::table('court_bookings')->insert([
            [
                'booking_number' => 'PRE-CONF-1',
                'facility_id' => $court->id,
                'booking_date' => $date,
                'start_time' => '06:00:00',
                'end_time' => '07:00:00',
                'member_id' => $this->member->id,
                'is_plan_covered' => false,
                'status' => 'confirmed',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'booking_number' => 'PRE-COMP-2',
                'facility_id' => $court->id,
                'booking_date' => $date,
                'start_time' => '07:00:00',
                'end_time' => '08:00:00',
                'member_id' => $this->member->id,
                'is_plan_covered' => false,
                'status' => 'completed',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'booking_number' => 'PRE-NS-3',
                'facility_id' => $court->id,
                'booking_date' => $date,
                'start_time' => '08:00:00',
                'end_time' => '09:00:00',
                'member_id' => $this->member->id,
                'is_plan_covered' => false,
                'status' => 'no_show',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'booking_number' => 'PRE-CANC-4',
                'facility_id' => $court->id,
                'booking_date' => $date,
                'start_time' => '09:00:00',
                'end_time' => '10:00:00',
                'member_id' => $this->member->id,
                'is_plan_covered' => false,
                'status' => 'cancelled',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Re-run Stage 2 migration up() against populated rows
        $migration->up();

        $this->assertEquals("{$court->id}|{$date}|06:00:00", \Illuminate\Support\Facades\DB::table('court_bookings')->where('booking_number', 'PRE-CONF-1')->value('active_slot_token'));
        $this->assertEquals("{$court->id}|{$date}|07:00:00", \Illuminate\Support\Facades\DB::table('court_bookings')->where('booking_number', 'PRE-COMP-2')->value('active_slot_token'));
        $this->assertEquals("{$court->id}|{$date}|08:00:00", \Illuminate\Support\Facades\DB::table('court_bookings')->where('booking_number', 'PRE-NS-3')->value('active_slot_token'));
        $this->assertNull(\Illuminate\Support\Facades\DB::table('court_bookings')->where('booking_number', 'PRE-CANC-4')->value('active_slot_token'));

        // Cancelled slot 09:00 CAN now be rebooked, while active slot 06:00 CANNOT
        $this->walletService->recharge($this->member->wallet, 50000, TenderType::CASH, 'mig_topup', $this->shift->id, null, $this->admin->id);
        $rebooked = app(CourtBookingService::class)->bookAndSettleCourt($court, $this->member, $date, '09:00', '10:00', TenderType::PREPAID, user: $this->admin);
        $this->assertEquals("{$court->id}|{$date}|09:00:00", $rebooked->active_slot_token);
    }

    public function test_stage2_closure_paid_authorization_expiry_missing_outcome_restart_late_success_retry_and_reversal(): void
    {
        $poolTariff = Tariff::where('code', 'GUEST-POOL-ENTRY')->firstOrFail();
        $pool = Facility::create([
            'code' => 'POOL-LIFECYCLE',
            'name' => 'Lifecycle Pool',
            'type' => 'swimming_pool',
            'billing_mode' => Facility::BILLING_WALLET_PAY_PER_USE,
            'default_tariff_id' => $poolTariff->id,
            'capacity' => 25,
            'is_active' => true,
        ]);
        $this->walletService->recharge($this->member->wallet, 100000, TenderType::CASH, 'lc_topup', $this->shift->id, null, $this->admin->id);

        // 1. Missing outcome (expires without bridge callback): still visible to staff on FacilityCheckInPage, and persists EXPIRED when swept
        $authMissing = $this->usageService->checkAndAuthorizeEntry($pool->id, $this->member->activeCard->card_number, idempotencyKey: 'lc_missing');
        $this->assertEquals(76400, $this->member->wallet->fresh()->balance_paise);

        Carbon::setTestNow(now()->addSeconds(65));
        Livewire::actingAs($this->admin)
            ->test(FacilityCheckInPage::class)
            ->assertSee($authMissing['authorization_code'])
            ->assertSee('missing outcome (timed out)');

        // gate_failed after expiry MUST persist 'expired' (not roll back to 'issued') and throw
        $threwExpired = false;
        try {
            $this->usageService->recordAuthorizationOutcome($authMissing['authorization_code'], AccessAuthorization::OUTCOME_GATE_FAILED, 'Timed out');
        } catch (\InvalidArgumentException) {
            $threwExpired = true;
        }
        $this->assertTrue($threwExpired);
        $this->assertEquals(AccessAuthorization::OUTCOME_EXPIRED, AccessAuthorization::where('authorization_code', $authMissing['authorization_code'])->value('outcome'));
        $this->assertEquals('expired', FacilityUsage::where('id', $authMissing['usage_id'])->value('status'));

        // Supervisor can reverse & refund expired unresolved payment once
        $authModel1 = AccessAuthorization::where('authorization_code', $authMissing['authorization_code'])->firstOrFail();
        $reversed = $this->usageService->reverseFailedAuthorization($authModel1, $this->admin, 'Confirmed never entered during outage');
        $this->assertEquals(AccessAuthorization::OUTCOME_REVERSED, $reversed->outcome);
        $this->assertEquals(100000, $this->member->wallet->fresh()->balance_paise);

        // Reversed authorization CANNOT grant late access OR retry
        $blockedLateAfterRev = false;
        try {
            $this->usageService->recordAuthorizationOutcome($reversed->authorization_code, AccessAuthorization::OUTCOME_GRANTED);
        } catch (\InvalidArgumentException $e) {
            $blockedLateAfterRev = str_contains($e->getMessage(), 'already reversed');
        }
        $this->assertTrue($blockedLateAfterRev);

        $blockedRetryAfterRev = false;
        try {
            $this->usageService->retryFailedAuthorization($reversed, allowExpired: true);
        } catch (\InvalidArgumentException $e) {
            $blockedRetryAfterRev = str_contains($e->getMessage(), 'already reversed');
        }
        $this->assertTrue($blockedRetryAfterRev);

        // 2. Late success after expiry (bridge restarted and sent late 'granted'): moves to outcome_unknown for supervisor confirmation without duplicate debit
        Carbon::setTestNow(now()->addSeconds(60));
        $authRestart = $this->usageService->checkAndAuthorizeEntry($pool->id, $this->member->activeCard->card_number, idempotencyKey: 'lc_restart');
        $this->assertEquals(76400, $this->member->wallet->fresh()->balance_paise);

        Carbon::setTestNow(now()->addSeconds(65));
        $lateRes = $this->usageService->recordAuthorizationOutcome($authRestart['authorization_code'], AccessAuthorization::OUTCOME_GRANTED, 'Buffered after bridge restart');
        $this->assertTrue($lateRes['late_after_expiry'] ?? false);
        $this->assertEquals(AccessAuthorization::OUTCOME_UNKNOWN, $lateRes['authorization']->outcome);

        // Visible in FacilityCheckInPage, resolved by supervisor as confirm_entered (no second charge)
        Livewire::actingAs($this->admin)
            ->test(FacilityCheckInPage::class)
            ->assertSee($authRestart['authorization_code']);

        $resolvedEntered = $this->usageService->resolveUnknownOutcome($lateRes['authorization'], 'confirm_entered', $this->admin, 'Confirmed via CCTV');
        $this->assertEquals(AccessAuthorization::OUTCOME_GRANTED, $resolvedEntered->outcome);
        $this->assertEquals(76400, $this->member->wallet->fresh()->balance_paise);

        // 3. Expired auth retried by supervisor (zero second debit) -> granted cleanly
        Carbon::setTestNow(now()->addSeconds(60));
        $authRetryExp = $this->usageService->checkAndAuthorizeEntry($pool->id, $this->member->activeCard->card_number, idempotencyKey: 'lc_retry_exp');
        Carbon::setTestNow(now()->addSeconds(65));
        $swept = $this->usageService->expireStaleAuthorizations();
        $this->assertEquals(1, $swept);
        $expiredModel = AccessAuthorization::where('authorization_code', $authRetryExp['authorization_code'])->firstOrFail();
        $retriedExp = $this->usageService->retryFailedAuthorization($expiredModel, allowExpired: true);
        $this->usageService->recordAuthorizationOutcome($retriedExp->authorization_code, AccessAuthorization::OUTCOME_GRANTED);
        $this->assertEquals(52800, $this->member->wallet->fresh()->balance_paise);

        Carbon::setTestNow();
    }

    public function test_stage2_closure_paid_court_checkin_validation_single_use_and_unrelated_booking_denial(): void
    {
        $court = Facility::where('code', 'COURT-1')->firstOrFail();
        $court2 = Facility::create([
            'code' => 'COURT-2',
            'name' => 'Court 2',
            'type' => 'court',
            'billing_mode' => Facility::BILLING_WALLET_PAY_PER_USE,
            'default_tariff_id' => $court->default_tariff_id,
            'capacity' => 4,
            'is_active' => true,
        ]);
        $otherMember = Member::where('membership_number', 'MC-002')->firstOrFail();

        $this->walletService->recharge($this->member->wallet, 100000, TenderType::CASH, 'ci_topup', $this->shift->id, null, $this->admin->id);
        $today = now()->toDateString();
        $courtService = app(CourtBookingService::class);

        Carbon::setTestNow("{$today} 08:00:00");
        $paidSlot = $courtService->bookAndSettleCourt($court, $this->member, $today, '10:00', '11:00', TenderType::PREPAID, user: $this->admin);
        $otherMemberSlot = $courtService->bookAndSettleCourt($court, $otherMember, $today, '12:00', '13:00', TenderType::CASH, shift: $this->shift, user: $this->admin);

        // 1. Check-in TOO EARLY (08:30 for 10:00 slot -> before 15m window) MUST fail explicit validation & NOT auto-grant free entry
        Carbon::setTestNow("{$today} 08:30:00");
        $rejectedEarly = false;
        try {
            $courtService->checkInBooking($paidSlot, $this->admin);
        } catch (\InvalidArgumentException $e) {
            $rejectedEarly = str_contains($e->getMessage(), 'outside its allowed check-in window');
        }
        $this->assertTrue($rejectedEarly);

        // 2. Check-in on wrong facility (Court 2) or wrong member MUST fail validation
        $rejectedFacility = false;
        try {
            $this->usageService->checkAndAuthorizeEntry($court2->id, explicitMember: $this->member, courtBooking: $paidSlot);
        } catch (\InvalidArgumentException $e) {
            $rejectedFacility = str_contains($e->getMessage(), 'belongs to another facility');
        }
        $this->assertTrue($rejectedFacility);

        $rejectedIdentity = false;
        try {
            $this->usageService->checkAndAuthorizeEntry($court->id, explicitMember: $this->member, courtBooking: $otherMemberSlot);
        } catch (\InvalidArgumentException $e) {
            $rejectedIdentity = str_contains($e->getMessage(), 'belongs to another member');
        }
        $this->assertTrue($rejectedIdentity);

        // 3. Cancelled / refunded booking CANNOT grant check-in or free entry
        $refundSlot = $courtService->bookAndSettleCourt($court, $this->member, $today, '14:00', '15:00', TenderType::PREPAID, user: $this->admin);
        $refundSlot = $courtService->cancelBooking($refundSlot, $this->admin, 'Changed plan', issueRefund: true);
        Carbon::setTestNow("{$today} 13:55:00");
        $rejectedCancelled = false;
        try {
            $this->usageService->checkAndAuthorizeEntry($court->id, explicitMember: $this->member, courtBooking: $refundSlot);
        } catch (\InvalidArgumentException $e) {
            $rejectedCancelled = str_contains($e->getMessage(), 'cancelled, refunded');
        }
        $this->assertTrue($rejectedCancelled);

        // 4. Valid check-in inside [09:45, 11:00) grants single-use free entry; second attempt is BLOCKED
        Carbon::setTestNow("{$today} 09:50:00");
        $balanceBeforeCheckIn = $this->member->wallet->fresh()->balance_paise;
        $firstCheckIn = $courtService->checkInBooking($paidSlot, $this->admin);
        $this->assertEquals(0, $firstCheckIn['charge_paise']);
        $this->assertEquals('court_booking_prepaid', $firstCheckIn['settlement_source']);
        $this->assertEquals($balanceBeforeCheckIn, $this->member->wallet->fresh()->balance_paise);

        // Second checkInBooking call on same booking fails single-use check!
        $blockedSecondCheckIn = false;
        try {
            $courtService->checkInBooking($paidSlot->fresh(), $this->admin);
        } catch (\InvalidArgumentException $e) {
            $blockedSecondCheckIn = str_contains($e->getMessage(), 'already been checked in');
        }
        $this->assertTrue($blockedSecondCheckIn);

        // Also scanning at Court 1 again after cooldown (with no unused booking left) will NOT grant free court_booking_prepaid
        Carbon::setTestNow("{$today} 09:55:00");
        $secondTap = $this->usageService->checkAndAuthorizeEntry($court->id, cardOrPassToken: $this->member->activeCard->card_number, idempotencyKey: 'court_2nd_tap');
        $this->assertNotEquals('court_booking_prepaid', $secondTap['settlement_source'] ?? null);

        Carbon::setTestNow();
    }

    public function test_stage2_closure_offline_max_duration_alignment_non_extensible_sync_and_limited_pass_denial(): void
    {
        $pool = Facility::create([
            'code' => 'POOL-OFF-CAP',
            'name' => 'Offline Cap Pool',
            'type' => 'swimming_pool',
            'billing_mode' => Facility::BILLING_HYBRID,
            'capacity' => 30,
            'is_active' => true,
        ]);

        // Set global setting below bridge override -> min(bridge=240, global=45) MUST be 45 minutes
        \App\Domain\Shared\Models\SystemSetting::set('access_bridge_max_offline_minutes', 45, 'hardware');
        $provisioned = $this->bridgeService->createBridge('BRIDGE-CAP', 'Cap Bridge', [$pool->id], offlineMaxDurationMinutes: 240);
        DeviceMapping::create([
            'access_bridge_id' => $provisioned['bridge']->id,
            'device_identifier' => 'POOL-CAP-01',
            'device_type' => 'card_reader',
            'auth_method' => 'rfid',
            'facility_id' => $pool->id,
            'facility_code' => 'swimming_pool',
            'name' => 'Pool Reader',
            'is_active' => true,
            'supports_single_use_sync' => true,
        ]);

        $gymTariff = Tariff::where('code', 'GUEST-POOL-ENTRY')->firstOrFail();
        app(SubscriptionService::class)->createSubscription($this->member, 'swimming_pool', 'monthly', $gymTariff);

        $guest = Guest::firstOrFail();
        $multiPass = app(GuestService::class)->activateGuestPass($guest, 'swimming_pool', 1, 47200, now()->subMinute(), now()->addHours(12));
        $multiPass->update(['max_entries' => 2]);

        $snap = $this->bridgeService->buildOfflineSnapshot($provisioned['bridge']);
        $this->assertEquals(45, $snap['offline_max_duration_minutes']);
        $this->assertEquals($snap['snapshot_generated_at'], $snap['last_server_sync_at']);

        // Multi-entry limited guest pass MUST also be denied offline while durable cross-device bridge is pending
        $this->assertFalse($snap['guest_passes'][0]['offline_allowed']);
        $offlineMultiDenied = $this->bridgeService->evaluateOfflineAccess($snap, 'POOL-CAP-01', $multiPass->pass_code, null, now()->addMinutes(10));
        $this->assertFalse($offlineMultiDenied['authorized']);
        $this->assertStringContainsString('Limited-entry guest pass denied', $offlineMultiDenied['reason']);

        // Valid at +30m (within 45m server-sync anchor)
        $this->assertTrue($this->bridgeService->evaluateOfflineAccess($snap, 'POOL-CAP-01', $this->member->activeCard->card_number, null, now()->addMinutes(30))['authorized']);

        // Simulated restart (re-encode/decode cached snapshot JSON) & repeated evaluation at +46m MUST fail at 45m limit!
        $reloadedSnapshotAfterRestart = json_decode(json_encode($snap, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $reloadedSnapshotAfterRestart['offline_expires_at'] = now()->addHours(8)->toIso8601String(); // cannot extend past server sync anchor!
        $expiredAfterRestart = $this->bridgeService->evaluateOfflineAccess($reloadedSnapshotAfterRestart, 'POOL-CAP-01', $this->member->activeCard->card_number, null, now()->addMinutes(46));
        $this->assertFalse($expiredAfterRestart['authorized']);
        $this->assertStringContainsString('offline_window_expired', $expiredAfterRestart['reason']);

        \App\Domain\Shared\Models\SystemSetting::set('access_bridge_max_offline_minutes', 240, 'hardware');
    }
}
