<?php

namespace Tests\Feature;

use App\Domain\Access\Models\Guest;
use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Services\ShiftService;
use App\Domain\Facility\Models\FacilitySubscription;
use App\Domain\Facility\Services\SubscriptionService;
use App\Domain\Finance\Services\FinancialReportService;
use App\Domain\Integrations\Contracts\AccessControlProviderInterface;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Services\MemberService;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Tariff\Models\Facility;
use App\Domain\Tariff\Models\Tariff;
use App\Filament\Pages\SystemSettingsPage;
use App\Filament\Resources\Facilities\Pages\ListFacilities;
use App\Filament\Resources\Guests\Pages\ListGuests;
use App\Filament\Resources\Subscriptions\Pages\CreateFacilitySubscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SwimmingPoolAndSubscriptionCycleTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Member $member;

    protected Shift $shift;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->admin = User::where('email', 'admin@malabarclub.local')->firstOrFail();
        $this->member = Member::where('membership_number', 'MC-001')->firstOrFail();
        $counter = Counter::where('code', 'COUNTER-1')->firstOrFail();
        $this->shift = app(ShiftService::class)->openShift(
            counterId: $counter->id,
            userId: $this->admin->id,
            openingFloatPaise: 200000
        );
    }

    public function test_can_create_multiple_swimming_pools_and_event_halls_with_billing_modes(): void
    {
        $poolTariff = Tariff::where('code', 'GUEST-POOL-ENTRY')->firstOrFail();

        Livewire::actingAs($this->admin)
            ->test(ListFacilities::class)
            ->callAction('create', [
                'code' => 'POOL-MAIN',
                'name' => 'Olympic Main Swimming Pool',
                'type' => 'swimming_pool',
                'billing_mode' => Facility::BILLING_HYBRID,
                'default_tariff_id' => $poolTariff->id,
                'capacity' => 40,
                'is_active' => true,
            ])
            ->assertHasNoActionErrors()
            ->callAction('create', [
                'code' => 'POOL-KIDS',
                'name' => 'Shallow Kids Pool',
                'type' => 'swimming_pool',
                'billing_mode' => Facility::BILLING_WALLET_PAY_PER_USE,
                'default_tariff_id' => $poolTariff->id,
                'capacity' => 15,
                'is_active' => true,
            ])
            ->assertHasNoActionErrors()
            ->callAction('create', [
                'code' => 'HALL-GRAND',
                'name' => 'Grand Malabar Banquet Hall',
                'type' => 'hall',
                'billing_mode' => Facility::BILLING_WALLET_PAY_PER_USE,
                'capacity' => 300,
                'is_active' => true,
            ])
            ->assertHasNoActionErrors();

        $this->assertEquals(2, Facility::where('type', 'swimming_pool')->count());
        $this->assertDatabaseHas('facilities', [
            'code' => 'POOL-KIDS',
            'type' => 'swimming_pool',
            'billing_mode' => Facility::BILLING_WALLET_PAY_PER_USE,
            'default_tariff_id' => $poolTariff->id,
        ]);
        $this->assertDatabaseHas('facilities', [
            'code' => 'HALL-GRAND',
            'type' => 'hall',
            'capacity' => 300,
        ]);
    }

    public function test_swimming_pool_subscriptions_half_yearly_plans_and_sports_report(): void
    {
        $poolTariff = Tariff::where('code', 'POOL-MONTHLY')->firstOrFail();

        $poolHalfYearlyTariff = Tariff::create([
            'code' => 'POOL-HALF-YEARLY',
            'department_code' => 'sports',
            'name' => 'Swimming Pool 6-Month Pass',
            'rate_paise' => 1000000,
            'tax_percent' => 18.00,
            'effective_from' => '2026-01-01',
            'is_active' => true,
        ]);

        // 1. Tariff resolution detects swimming_pool & half_yearly cleanly
        $subService = app(SubscriptionService::class);
        $resolvedMonthly = $subService->resolvePlanDetailsFromTariff($poolTariff);
        $resolvedHalf = $subService->resolvePlanDetailsFromTariff($poolHalfYearlyTariff);

        $this->assertEquals(['facility_code' => 'swimming_pool', 'plan_type' => 'monthly'], $resolvedMonthly);
        $this->assertEquals(['facility_code' => 'swimming_pool', 'plan_type' => 'half_yearly'], $resolvedHalf);

        // 2. Enroll MC-001 in 6-month Swimming Pool plan via Admin Form
        $start = now()->startOfDay();
        $expectedEnd = $subService->calculateEndDate('half_yearly', $start);
        $this->assertEquals(
            $start->isEndOfMonth()
                ? $start->copy()->addMonthsNoOverflow(6)->endOfMonth()->addDay()->toDateString()
                : $start->copy()->addMonthsNoOverflow(6)->toDateString(),
            $expectedEnd->toDateString()
        );

        Livewire::actingAs($this->admin)
            ->test(CreateFacilitySubscription::class)
            ->fillForm([
                'member_id' => $this->member->id,
                'facility_code' => 'swimming_pool',
                'plan_type' => 'half_yearly',
                'tariff_id' => $poolHalfYearlyTariff->id,
                'starts_at' => $start->toDateString(),
                'ends_at' => $expectedEnd->toDateString(),
                'total_fee_paise' => 11800.00,
                'status' => 'active',
                'tender_type' => 'cash',
                'shift_id' => $this->shift->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $entitlement = $subService->checkEntitlement($this->member, 'swimming_pool', $start);
        $this->assertTrue($entitlement['allowed']);
        $this->assertTrue($entitlement['is_plan_covered']);

        // 3. FinancialReportService breaks out swimming_pool & half_yearly counts
        $report = app(FinancialReportService::class)->getSportsFacilityIncomeReport(
            now()->startOfMonth()->toDateString(),
            now()->endOfMonth()->toDateString()
        );
        $this->assertEquals(1, $report['swimming_pool']['subscriptions_count']);
        $this->assertEquals(1, $report['swimming_pool']['half_yearly_count']);
        $this->assertEquals(1180000, $report['swimming_pool']['revenue_paise']);
    }

    public function test_guest_swimming_pool_pass_billing_and_access_check(): void
    {
        $guest = Guest::whereHas('person')->firstOrFail();

        Livewire::actingAs($this->admin)
            ->test(ListGuests::class)
            ->callTableAction('issuePass', $guest, [
                'facility_code' => 'swimming_pool',
                'tender_type' => 'cash',
            ])
            ->assertHasNoTableActionErrors();

        $pass = $guest->passes()->where('facility_code', 'swimming_pool')->latest('id')->firstOrFail();
        $this->assertEquals('active', $pass->status->value);

        $accessResult = app(AccessControlProviderInterface::class)
            ->authorizeEntry($pass->pass_code, 'swimming_pool');

        $this->assertTrue($accessResult['granted']);
        $this->assertEquals('guest', $accessResult['holder_type']);
    }

    public function test_configurable_financial_year_subscription_cycle_settings(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

        try {
            Livewire::actingAs($this->admin)
                ->test(SystemSettingsPage::class)
                ->set('financialYearStartMonth', 4)
                ->set('subscriptionStartMode', 'fy_start')
                ->set('subscriptionEndMode', 'fy_end')
                ->set('membershipCycleMode', 'financial_year')
                ->set('poolOpeningTime', '05:30')
                ->set('poolClosingTime', '20:30')
                ->set('guestPoolEntryFee', 250.00)
                ->call('saveSettings')
                ->assertHasNoErrors();

            $this->assertEquals('fy_start', SystemSetting::get('subscription_start_mode'));
            $this->assertEquals('fy_end', SystemSetting::get('subscription_end_mode'));
            $this->assertEquals('financial_year', SystemSetting::get('membership_cycle_mode'));

            $subService = app(SubscriptionService::class);
            $poolTariff = Tariff::where('code', 'POOL-MONTHLY')->firstOrFail();

            // Even subscribing mid-year on 2026-12-20 starts 2026-04-01 and settles by 2027-03-31 (exclusive 2027-04-01)
            $sub = $subService->enrollWithPayment(
                member: $this->member,
                facilityCode: 'swimming_pool',
                planType: 'monthly',
                tariff: $poolTariff,
                totalFeePaise: 236000,
                tenderType: \App\Domain\Shared\Enums\TenderType::CASH,
                shiftId: $this->shift->id,
                user: $this->admin,
            );

            $this->assertEquals('2026-04-01', $sub->starts_at->toDateString());
            $this->assertEquals('2027-04-01', $sub->ends_at->toDateString());
            $this->assertTrue($sub->isValidOn(Carbon::parse('2027-03-31')));
            $this->assertFalse($sub->isValidOn(Carbon::parse('2027-04-01')));

            // Advance renewal of existing active FY plan starts at 2027-04-01 -> 2028-04-01
            $nextStart = $subService->calculateStartDate(now(), $sub->ends_at);
            $nextEnd = $subService->calculateEndDate('annual', $nextStart);
            $this->assertEquals('2027-04-01', $nextStart->toDateString());
            $this->assertEquals('2028-04-01', $nextEnd->toDateString());

            // Base annual membership cycle respects financial_year mode (2027-03-31)
            $this->assertEquals('2027-03-31', MemberService::resolveAnnualValidUntilDate(now(), 1));

            // Tenure capped at FY end: 6-month plan on Dec 20 caps at Apr 1 instead of Jun 20, while 1-month stays Jan 20
            SystemSetting::set('subscription_start_mode', 'purchase_date', 'facilities');
            SystemSetting::set('subscription_end_mode', 'tenure_capped_at_fy_end', 'facilities');

            $cappedStart = $subService->calculateStartDate();
            $this->assertEquals('2026-12-20', $cappedStart->toDateString());
            $this->assertEquals('2027-01-20', $subService->calculateEndDate('monthly', $cappedStart)->toDateString());
            $this->assertEquals('2027-04-01', $subService->calculateEndDate('half_yearly', $cappedStart)->toDateString());
        } finally {
            Carbon::setTestNow();
        }
    }
}
