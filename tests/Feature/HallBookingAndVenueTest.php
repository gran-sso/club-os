<?php

namespace Tests\Feature;

use App\Domain\Access\Models\Guest;
use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Services\ShiftService;
use App\Domain\Facility\Exceptions\PaymentRequiredException;
use App\Domain\Facility\Exceptions\SlotUnavailableException;
use App\Domain\Facility\Models\HallBooking;
use App\Domain\Facility\Services\HallBookingService;
use App\Domain\Membership\Models\Member;
use App\Domain\Prepaid\Services\WalletService;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Exceptions\InsufficientFundsException;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Shared\Services\LicenseManager;
use App\Domain\Tariff\Models\Facility;
use App\Filament\Pages\HallSchedulePage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class HallBookingAndVenueTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $cashier;
    protected User $reception;
    protected Member $member;
    protected Shift $shift;
    protected Facility $hall;
    protected HallBookingService $hallService;
    protected WalletService $walletService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->admin = User::where('email', 'admin@malabarclub.local')->firstOrFail();
        $this->cashier = User::where('email', 'cashier1@malabarclub.local')->firstOrFail();
        $this->reception = User::where('email', 'reception@malabarclub.local')->firstOrFail();
        $this->member = Member::where('membership_number', 'MC-001')->firstOrFail();
        $this->hall = Facility::where('code', 'HALL-MAIN')->firstOrFail();
        $this->hallService = app(HallBookingService::class);
        $this->walletService = app(WalletService::class);

        $counter = Counter::where('code', 'COUNTER-1')->firstOrFail();
        $this->shift = app(ShiftService::class)->openShift($counter->id, $this->admin->id, 500000, 'Hall test shift');
    }

    public function test_hall_sessions_overlap_rules_and_maintenance_locks(): void
    {
        $date = now()->addDays(4)->toDateString();
        $this->walletService->recharge($this->member->wallet, 6000000, TenderType::CASH, 'hall_topup_1', $this->shift->id, null, $this->admin->id);

        // 1. Morning and Evening on the SAME day do NOT overlap and both succeed
        $morning = $this->hallService->bookHall(
            hall: $this->hall,
            eventDate: $date,
            sessionType: HallBooking::SESSION_MORNING,
            eventTitle: 'Morning Engagement',
            member: $this->member,
            expectedGuests: 120,
            tenderType: TenderType::PREPAID,
            user: $this->admin,
        );
        $evening = $this->hallService->bookHall(
            hall: $this->hall,
            eventDate: $date,
            sessionType: HallBooking::SESSION_EVENING,
            eventTitle: 'Evening Reception',
            member: $this->member,
            expectedGuests: 200,
            tenderType: TenderType::PREPAID,
            user: $this->admin,
        );

        $this->assertEquals('09:00:00', $morning->start_time);
        $this->assertEquals('16:00:00', $evening->start_time);

        // 2. Overlapping Custom (13:00-17:00) or Full-Day on same day is BLOCKED
        $blockedCustom = false;
        try {
            $this->hallService->bookHall(
                hall: $this->hall,
                eventDate: $date,
                sessionType: HallBooking::SESSION_CUSTOM,
                eventTitle: 'Overlap Custom',
                member: $this->member,
                customStart: '13:00',
                customEnd: '17:00',
                tenderType: TenderType::PREPAID,
                user: $this->admin,
            );
        } catch (SlotUnavailableException) {
            $blockedCustom = true;
        }
        $this->assertTrue($blockedCustom);

        // 3. Maintenance blocks future empty dates and prevents booking until cleared
        $maintDate = now()->addDays(6)->toDateString();
        $this->hallService->setHallMaintenance($this->hall->id, true, $maintDate, now()->addDays(7)->toDateString(), 'Polishing floor', $this->admin);

        $blockedMaint = false;
        try {
            $this->hallService->bookHall(
                hall: $this->hall,
                eventDate: $maintDate,
                sessionType: HallBooking::SESSION_FULL_DAY,
                eventTitle: 'Function During Maintenance',
                member: $this->member,
                tenderType: TenderType::PREPAID,
                user: $this->admin,
            );
        } catch (SlotUnavailableException) {
            $blockedMaint = true;
        }
        $this->assertTrue($blockedMaint);

        // Cannot place active confirmed booking day under maintenance
        $blockedMaintOnBooked = false;
        try {
            $this->hallService->setHallMaintenance($this->hall->id, true, $date, now()->addDays(5)->toDateString(), 'Conflict', $this->admin);
        } catch (SlotUnavailableException) {
            $blockedMaintOnBooked = true;
        }
        $this->assertTrue($blockedMaintOnBooked);

        // Clearing maintenance restores availability
        $this->hallService->setHallMaintenance($this->hall->id, false, $maintDate, user: $this->admin);
        $afterClear = $this->hallService->bookHall(
            hall: $this->hall,
            eventDate: $maintDate,
            sessionType: HallBooking::SESSION_FULL_DAY,
            eventTitle: 'Wedding Reception',
            member: $this->member,
            tenderType: TenderType::PREPAID,
            user: $this->admin,
        );
        $this->assertEquals('confirmed', $afterClear->status);
    }

    public function test_hall_zero_credit_advance_deposit_balance_handover_and_completion(): void
    {
        $date = now()->addDays(7)->toDateString();
        SystemSetting::set('hall_min_advance_percent', 25, 'facilities');
        $this->walletService->recharge($this->member->wallet, 3000000, TenderType::CASH, 'hall_topup_2', $this->shift->id, null, $this->admin->id);

        // Base ₹15,000 + Add-on ₹2,000 = ₹17,000 taxable + 18% GST = ₹20,060 (2,006,000 paise)
        // Minimum 25% deposit = ₹5,015 (501,500 paise). ₹4,000 (400,000 paise) MUST be rejected!
        $blockedShortDeposit = false;
        try {
            $this->hallService->bookHall(
                hall: $this->hall,
                eventDate: $date,
                sessionType: HallBooking::SESSION_FULL_DAY,
                eventTitle: 'Silver Jubilee Dinner',
                member: $this->member,
                expectedGuests: 180,
                extrasItems: [['label' => 'AC & Sound', 'amount_paise' => 200000]],
                depositPaise: 400000,
                tenderType: TenderType::PREPAID,
                user: $this->admin,
            );
        } catch (PaymentRequiredException) {
            $blockedShortDeposit = true;
        }
        $this->assertTrue($blockedShortDeposit);

        // Book with valid ₹6,000 deposit (600,000 paise) via Prepaid Wallet
        $booking = $this->hallService->bookHall(
            hall: $this->hall,
            eventDate: $date,
            sessionType: HallBooking::SESSION_FULL_DAY,
            eventTitle: 'Silver Jubilee Dinner',
            member: $this->member,
            expectedGuests: 180,
            extrasItems: [['label' => 'AC & Sound', 'amount_paise' => 200000]],
            depositPaise: 600000,
            tenderType: TenderType::PREPAID,
            user: $this->admin,
        );

        $this->assertEquals(2006000, $booking->total_charge_paise);
        $this->assertEquals(600000, $booking->paid_amount_paise);
        $this->assertEquals(1406000, $booking->remainingBalancePaise());
        $this->assertFalse($booking->isFullyPaid());
        $this->assertEquals(2400000, $this->member->wallet->fresh()->balance_paise);

        // Handover / Start Event MUST fail while balance remains due
        $blockedUnpaidHandover = false;
        try {
            $this->hallService->startEvent($booking, $this->admin);
        } catch (PaymentRequiredException) {
            $blockedUnpaidHandover = true;
        }
        $this->assertTrue($blockedUnpaidHandover);

        // Collect remaining ₹14,060 balance via Cash on open shift
        $settled = $this->hallService->collectBalance($booking, 1406000, TenderType::CASH, $this->shift, $this->admin);
        $this->assertTrue($settled->isFullyPaid());
        $this->assertEquals(2006000, $settled->paid_amount_paise);
        $this->assertNotNull($settled->balance_bill_id);

        // Now handover & completion succeed
        $started = $this->hallService->startEvent($settled, $this->admin);
        $this->assertNotNull($started->checked_in_at);

        $completed = $this->hallService->completeEvent($started, $this->admin);
        $this->assertEquals('completed', $completed->status);
    }

    public function test_hall_guest_sponsorship_refund_noshow_and_filament_ui_plus_licensing(): void
    {
        $date = now()->addDays(8)->toDateString();
        $otherDate = now()->addDays(9)->toDateString();

        // 1. Livewire HallSchedulePage booking by Reception
        $this->walletService->recharge($this->member->wallet, 3000000, TenderType::CASH, 'hall_topup_3', $this->shift->id, null, $this->admin->id);

        Livewire::actingAs($this->reception)
            ->test(HallSchedulePage::class)
            ->set('selectedDate', $date)
            ->call('openBookModal', HallBooking::SESSION_EVENING)
            ->set('bookMemberId', $this->member->id)
            ->set('bookEventTitle', 'Birthday Party')
            ->set('bookExpectedGuests', 80)
            ->set('bookTenderType', 'prepaid')
            ->call('confirmBooking')
            ->assertHasNoErrors();

        /** @var HallBooking $uiBooking */
        $uiBooking = HallBooking::where('facility_id', $this->hall->id)->where('event_date', $date)->firstOrFail();
        $this->assertEquals('Birthday Party', $uiBooking->event_title);
        $this->assertEquals(1770000, $uiBooking->paid_amount_paise);
        $this->assertEquals(1230000, $this->member->wallet->fresh()->balance_paise);

        // Cashier cannot approve pre-event refund
        $cashierDenied = false;
        try {
            $this->hallService->cancelBooking($uiBooking, $this->cashier, 'Attempt', issueRefund: true);
        } catch (UnauthorizedActionException) {
            $cashierDenied = true;
        }
        $this->assertTrue($cashierDenied);

        // Admin cancels prior to event with refund -> wallet restored cleanly and slot reopened
        $cancelled = $this->hallService->cancelBooking($uiBooking, $this->admin, 'Postponed by member', issueRefund: true);
        $this->assertEquals('cancelled', $cancelled->status);
        $this->assertNotNull($cancelled->refund_id);
        $this->assertEquals(3000000, $this->member->wallet->fresh()->balance_paise);

        // 2. Sponsored Guest booking + No-Show forfeits advance
        $guest = Guest::firstOrFail();
        $guestBooking = $this->hallService->bookHall(
            hall: $this->hall,
            eventDate: $otherDate,
            sessionType: HallBooking::SESSION_MORNING,
            eventTitle: 'Sponsored Engagement',
            guest: $guest,
            sponsorMember: $this->member,
            depositPaise: 500000,
            tenderType: TenderType::PREPAID,
            user: $this->admin,
        );
        $this->assertEquals(2500000, $this->member->wallet->fresh()->balance_paise);

        $noShow = $this->hallService->markNoShow($guestBooking, $this->admin, 'Family did not arrive');
        $this->assertEquals('no_show', $noShow->status);
        $this->assertNull($noShow->refund_id);
        $this->assertEquals(2500000, $this->member->wallet->fresh()->balance_paise);

        // 3. Zero-wallet member cannot book via Prepaid; past booking blocked
        $poorMember = Member::where('membership_number', 'MC-003')->firstOrFail();
        $poorMember->wallet?->update(['balance_paise' => 0]);
        $rejectedFunds = false;
        try {
            $this->hallService->bookHall($this->hall, now()->addDays(10)->toDateString(), HallBooking::SESSION_FULL_DAY, 'Dry Run', member: $poorMember, tenderType: TenderType::PREPAID);
        } catch (InsufficientFundsException) {
            $rejectedFunds = true;
        }
        $this->assertTrue($rejectedFunds);

        $rejectedPast = false;
        try {
            $this->hallService->bookHall($this->hall, now()->subDay()->toDateString(), HallBooking::SESSION_FULL_DAY, 'Past Event', member: $this->member, tenderType: TenderType::PREPAID);
        } catch (InvalidArgumentException) {
            $rejectedPast = true;
        }
        $this->assertTrue($rejectedPast);

        // 4. Unlicensed 'lodging' module returns 403 on /admin/hall-schedule
        $kp = sodium_crypto_sign_keypair();
        config()->set('club.licensing.public_key', bin2hex(sodium_crypto_sign_publickey($kp)));
        $noLodgingKey = LicenseManager::generateLicenseKey([
            'edition' => 'Sports Only',
            'modules' => ['membership', 'sports'],
            'system_id' => '*',
            'expires_at' => now()->addYear()->toDateString(),
        ], bin2hex(sodium_crypto_sign_secretkey($kp)));
        LicenseManager::installLicenseKey($noLodgingKey);

        $this->actingAs($this->admin)->get('/admin/hall-schedule')->assertStatus(403);
        LicenseManager::removeInstalledLicenseKey();
    }

    public function test_hall_seven_day_strip_remains_anchored_when_clicking_dates_inside_window(): void
    {
        $today = now()->toDateString();
        $dayThree = now()->addDays(2)->toDateString();
        $daySix = now()->addDays(5)->toDateString();
        $outside = now()->addDays(12)->toDateString();

        Livewire::actingAs($this->reception)
            ->test(HallSchedulePage::class)
            ->assertSet('selectedDate', $today)
            ->assertSet('stripStartDate', $today)
            ->call('selectStripDate', $dayThree)
            ->assertSet('selectedDate', $dayThree)
            ->assertSet('stripStartDate', $today)
            ->call('selectStripDate', $daySix)
            ->assertSet('selectedDate', $daySix)
            ->assertSet('stripStartDate', $today)
            ->set('selectedDate', $outside)
            ->assertSet('stripStartDate', $outside)
            ->call('previousWeek')
            ->assertSet('stripStartDate', now()->addDays(5)->toDateString())
            ->call('todayWindow')
            ->assertSet('stripStartDate', $today)
            ->assertSet('selectedDate', $today);
    }
}
