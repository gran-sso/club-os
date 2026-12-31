<?php

namespace Tests\Feature;

use App\Domain\Access\Models\Guest;
use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Services\ShiftService;
use App\Domain\Facility\Models\HallBooking;
use App\Domain\Facility\Models\RoomReservation;
use App\Domain\Facility\Services\HallBookingService;
use App\Domain\Facility\Services\RoomReservationService;
use App\Domain\Membership\Models\AffiliatedClub;
use App\Domain\Membership\Models\AffiliatedMember;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\Person;
use App\Domain\Prepaid\Services\WalletService;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Tariff\Models\Facility;
use App\Domain\Tariff\Models\Tariff;
use App\Filament\Pages\HallSchedulePage;
use App\Filament\Pages\RoomRackPage;
use App\Filament\Resources\Facilities\Pages\ListFacilities;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TieredFacilityTariffTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $reception;
    protected Member $member;
    protected AffiliatedMember $affiliatedMember;
    protected Guest $guest;
    protected Facility $room;
    protected Facility $hall;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->admin = User::where('email', 'admin@malabarclub.local')->firstOrFail();
        $this->reception = User::where('email', 'reception@malabarclub.local')->firstOrFail();
        $this->member = Member::where('membership_number', 'MC-001')->firstOrFail();
        $this->guest = Guest::firstOrFail();
        $this->room = Facility::where('code', 'ROOM-101')->firstOrFail();
        $this->hall = Facility::where('code', 'HALL-MAIN')->firstOrFail();

        $this->affiliatedMember = AffiliatedMember::where('is_verified', true)->first()
            ?? $this->createAffiliatedMember(verified: true, validUntil: now()->addYear()->toDateString());

        $counter = Counter::where('code', 'COUNTER-1')->firstOrFail();
        app(ShiftService::class)->openShift($counter->id, $this->admin->id, 500000, 'Tier tariff test shift');
    }

    private function createAffiliatedMember(bool $verified, string $validUntil, string $code = 'AFF-900'): AffiliatedMember
    {
        $club = AffiliatedClub::first() ?? AffiliatedClub::create([
            'name' => 'Lotus Club Cochin',
            'short_code' => 'LCC',
            'city' => 'Kochi',
            'is_active' => true,
        ]);

        $person = Person::create([
            'first_name' => 'Arjun',
            'last_name' => 'Menon',
            'phone' => '9895001122',
        ]);

        return AffiliatedMember::create([
            'affiliated_club_id' => $club->id,
            'person_id' => $person->id,
            'home_membership_number' => $code,
            'valid_until' => $validUntil,
            'is_verified' => $verified,
        ]);
    }

    public function test_facility_resolves_member_affiliated_and_guest_tariffs_with_safe_fallback(): void
    {
        $memTariff = Tariff::create([
            'code' => 'ROOM-101-MEM',
            'department_code' => 'accommodation',
            'name' => 'Room 101 Member Rate',
            'rate_paise' => 150000,
            'tax_percent' => 0.00,
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);
        $affTariff = Tariff::create([
            'code' => 'ROOM-101-AFF',
            'department_code' => 'accommodation',
            'name' => 'Room 101 Affiliated Rate',
            'rate_paise' => 220000,
            'tax_percent' => 0.00,
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);
        $gstTariff = Tariff::create([
            'code' => 'ROOM-101-GST',
            'department_code' => 'accommodation',
            'name' => 'Room 101 Guest Rate',
            'rate_paise' => 300000,
            'tax_percent' => 0.00,
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);

        $this->room->update([
            'default_tariff_id' => $memTariff->id,
            'affiliated_tariff_id' => null,
            'guest_tariff_id' => $gstTariff->id,
        ]);

        // When affiliated_tariff_id is blank, it safely falls back to guest tariff before member tariff
        $this->room->refresh();
        $this->assertEquals($memTariff->id, $this->room->resolveTariffForTier(Facility::TIER_MEMBER)?->id);
        $this->assertEquals($gstTariff->id, $this->room->resolveTariffForTier(Facility::TIER_AFFILIATED_MEMBER)?->id);
        $this->assertEquals($gstTariff->id, $this->room->resolveTariffForTier(Facility::TIER_GUEST)?->id);

        // When explicit affiliated tariff is configured, all three resolve distinctly
        $this->room->update(['affiliated_tariff_id' => $affTariff->id]);
        $this->room->refresh();
        $this->assertEquals($affTariff->id, $this->room->resolveTariffForTier(Facility::TIER_AFFILIATED_MEMBER)?->id);

        // FacilitiesTable renders cleanly with tier tariffs column
        Livewire::actingAs($this->admin)
            ->test(ListFacilities::class)
            ->assertSuccessful()
            ->assertSee($this->room->code);
    }

    public function test_room_rack_auto_switches_rates_supports_affiliated_member_and_guards_override(): void
    {
        $memTariff = Tariff::create([
            'code' => 'R101-MEM',
            'department_code' => 'accommodation',
            'name' => 'Room 101 Member Tariff',
            'rate_paise' => 150000,
            'tax_percent' => 0.00,
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);
        $affTariff = Tariff::create([
            'code' => 'R101-AFF',
            'department_code' => 'accommodation',
            'name' => 'Room 101 Affiliated Tariff',
            'rate_paise' => 220000,
            'tax_percent' => 0.00,
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);
        $gstTariff = Tariff::create([
            'code' => 'R101-GST',
            'department_code' => 'accommodation',
            'name' => 'Room 101 Guest Tariff',
            'rate_paise' => 300000,
            'tax_percent' => 0.00,
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);

        $this->room->update([
            'default_tariff_id' => $memTariff->id,
            'affiliated_tariff_id' => $affTariff->id,
            'guest_tariff_id' => $gstTariff->id,
        ]);

        // Reception sees dynamic tier switching and cannot manually undercut the guest tariff
        Livewire::actingAs($this->reception)
            ->test(RoomRackPage::class)
            ->call('openNewBookingModal', $this->room->id)
            ->assertSet('newBooking.rate_per_night_rupees', 3000)
            ->set('newBooking.guest_type', 'member')
            ->assertSet('newBooking.rate_per_night_rupees', 1500)
            ->set('newBooking.guest_type', 'affiliated_member')
            ->assertSet('newBooking.rate_per_night_rupees', 2200)
            ->set('newBooking.affiliated_member_id', $this->affiliatedMember->id)
            ->set('newBooking.rate_per_night_rupees', 1000)
            ->call('confirmNewBooking');

        $this->assertEquals(0, RoomReservation::where('affiliated_member_id', $this->affiliatedMember->id)->count());

        // Reception books cleanly at the authoritative Affiliated Member rate (₹2,200)
        Livewire::actingAs($this->reception)
            ->test(RoomRackPage::class)
            ->call('openNewBookingModal', $this->room->id)
            ->set('newBooking.guest_type', 'affiliated_member')
            ->assertSet('newBooking.rate_per_night_rupees', 2200)
            ->assertSet('newBooking.paid_amount_rupees', 2200)
            ->set('newBooking.affiliated_member_id', $this->affiliatedMember->id)
            ->set('newBooking.payment_mode', 'cash')
            ->call('confirmNewBooking')
            ->assertHasNoErrors();

        $res = RoomReservation::where('affiliated_member_id', $this->affiliatedMember->id)->latest('id')->firstOrFail();
        $this->assertEquals(Facility::TIER_AFFILIATED_MEMBER, $res->tariff_tier);
        $this->assertEquals($affTariff->id, $res->applied_tariff_id);
        $this->assertEquals(220000, $res->rate_per_night_paise);
        $this->assertEquals(AffiliatedMember::class, $res->payer_type);
        $this->assertStringStartsWith('Affiliated (', $res->occupant_badge);

        // Expired affiliated member is blocked at service level
        $expired = $this->createAffiliatedMember(verified: true, validUntil: now()->subDay()->toDateString(), code: 'AFF-EXP-1');
        $blockedExpired = false;
        try {
            app(RoomReservationService::class)->createReservation([
                'facility_id' => $this->room->id,
                'affiliated_member_id' => $expired->id,
                'check_in_date' => now()->addDays(5)->toDateString(),
                'check_out_date' => now()->addDays(6)->toDateString(),
            ], $this->admin);
        } catch (UnauthorizedActionException) {
            $blockedExpired = true;
        }
        $this->assertTrue($blockedExpired);
    }

    public function test_hall_schedule_applies_member_affiliated_and_guest_tariffs_cleanly(): void
    {
        $memTariff = $this->hall->defaultTariff ?? Tariff::where('code', 'HALL-FULL-DAY')->firstOrFail();
        $affTariff = Tariff::create([
            'code' => 'HALL-AFF-DAY',
            'department_code' => 'accommodation',
            'name' => 'Banquet Hall Affiliated Member Package',
            'rate_paise' => 2200000, // ₹22,000 + 18% GST = ₹25,960
            'tax_percent' => 18.00,
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);
        $gstTariff = Tariff::create([
            'code' => 'HALL-GST-DAY',
            'department_code' => 'accommodation',
            'name' => 'Banquet Hall Guest Package',
            'rate_paise' => 3000000, // ₹30,000 + 18% GST = ₹35,400
            'tax_percent' => 18.00,
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);

        $this->hall->update([
            'default_tariff_id' => $memTariff->id,
            'affiliated_tariff_id' => $affTariff->id,
            'guest_tariff_id' => $gstTariff->id,
        ]);

        $date1 = now()->addDays(12)->toDateString();
        $date2 = now()->addDays(13)->toDateString();
        $date3 = now()->addDays(14)->toDateString();

        // 1. Livewire modal updates tariff & total dynamically across customerMode changes
        Livewire::actingAs($this->reception)
            ->test(HallSchedulePage::class)
            ->set('selectedDate', $date1)
            ->call('openBookModal', HallBooking::SESSION_FULL_DAY)
            ->assertSet('bookBaseRupees', 15000)
            ->assertSet('bookDepositRupees', 17700)
            ->set('customerMode', 'affiliated_member')
            ->assertSet('bookBaseRupees', 22000)
            ->assertSet('bookDepositRupees', 25960)
            ->assertSet('bookTenderType', 'cash')
            ->set('customerMode', 'guest')
            ->assertSet('bookBaseRupees', 30000)
            ->assertSet('bookDepositRupees', 35400)
            // Unauthorized reception rate override fails cleanly
            ->set('bookBaseRupees', 12000)
            ->call('confirmBooking');

        $this->assertEquals(0, HallBooking::where('event_date', $date1)->count());

        // 2. Reception completes Affiliated Member booking via Cash at ₹25,960 (₹22,000 + 18% GST)
        Livewire::actingAs($this->reception)
            ->test(HallSchedulePage::class)
            ->set('selectedDate', $date1)
            ->call('openBookModal', HallBooking::SESSION_FULL_DAY)
            ->set('customerMode', 'affiliated_member')
            ->set('bookAffiliatedMemberId', $this->affiliatedMember->id)
            ->set('bookEventTitle', 'Affiliated Jubilee Meet')
            ->set('bookTenderType', 'cash')
            ->call('confirmBooking')
            ->assertHasNoErrors();

        $affBooking = HallBooking::where('event_date', $date1)->firstOrFail();
        $this->assertEquals(Facility::TIER_AFFILIATED_MEMBER, $affBooking->tariff_tier);
        $this->assertEquals($affTariff->id, $affBooking->applied_tariff_id);
        $this->assertEquals(2200000, $affBooking->base_tariff_paise);
        $this->assertEquals(2596000, $affBooking->total_charge_paise);
        $this->assertEquals($this->affiliatedMember->id, $affBooking->affiliated_member_id);

        // 3. Prepaid Wallet rejected for standalone Affiliated Member
        $blockedAffWallet = false;
        try {
            app(HallBookingService::class)->bookHall(
                hall: $this->hall,
                eventDate: $date2,
                sessionType: HallBooking::SESSION_FULL_DAY,
                eventTitle: 'Wallet Attempt',
                affiliatedMember: $this->affiliatedMember,
                tenderType: TenderType::PREPAID,
                user: $this->admin,
            );
        } catch (UnauthorizedActionException) {
            $blockedAffWallet = true;
        }
        $this->assertTrue($blockedAffWallet);

        // 4. Guest booking via sponsor applies Guest Tariff (₹30,000 + 18% GST = ₹35,400)
        $shift = \App\Domain\Billing\Models\Shift::where('status', 'open')->firstOrFail();
        app(WalletService::class)->recharge($this->member->wallet, 5000000, TenderType::CASH, 'hall_gst_topup', $shift->id, null, $this->admin->id);

        $guestBooking = app(HallBookingService::class)->bookHall(
            hall: $this->hall,
            eventDate: $date3,
            sessionType: HallBooking::SESSION_FULL_DAY,
            eventTitle: 'Sponsored Wedding Dinner',
            guest: $this->guest,
            sponsorMember: $this->member,
            depositPaise: 1000000,
            tenderType: TenderType::PREPAID,
            user: $this->admin,
        );

        $this->assertEquals(Facility::TIER_GUEST, $guestBooking->tariff_tier);
        $this->assertEquals($gstTariff->id, $guestBooking->applied_tariff_id);
        $this->assertEquals(3000000, $guestBooking->base_tariff_paise);
        $this->assertEquals(3540000, $guestBooking->total_charge_paise);

        // Partial balance settlement on Affiliated Member Cash booking works seamlessly
        $affPartial = app(HallBookingService::class)->bookHall(
            hall: $this->hall,
            eventDate: $date2,
            sessionType: HallBooking::SESSION_FULL_DAY,
            eventTitle: 'Affiliated Partial Advance',
            affiliatedMember: $this->affiliatedMember,
            depositPaise: 1000000,
            tenderType: TenderType::CASH,
            shift: $shift,
            user: $this->admin,
        );
        $settled = app(HallBookingService::class)->collectBalance($affPartial, 1596000, TenderType::CASH, $shift, $this->admin);
        $this->assertTrue($settled->isFullyPaid());
    }
}
