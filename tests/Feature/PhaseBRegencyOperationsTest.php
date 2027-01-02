<?php

namespace Tests\Feature;

use App\Domain\Access\Models\Guest;
use App\Domain\Access\Services\GuestService;
use App\Domain\Billing\Models\Bill;
use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Models\PosHeldTab;
use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Billing\Services\ShiftService;
use App\Domain\Facility\Exceptions\PaymentRequiredException;
use App\Domain\Facility\Models\HousekeepingLog;
use App\Domain\Facility\Models\RoomFolioCharge;
use App\Domain\Facility\Models\RoomReservation;
use App\Domain\Facility\Services\RoomReservationService;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\JournalHeader;
use App\Domain\Finance\Models\JournalLine;
use App\Domain\Finance\Services\FinancialReportService;
use App\Domain\Inventory\Models\InventoryItem;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\Models\PurchaseReceipt;
use App\Domain\Inventory\Models\Supplier;
use App\Domain\Inventory\Services\InventoryService;
use App\Domain\Membership\Models\Member;
use App\Domain\Shared\Enums\BillStatus;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Shared\Services\LicenseManager;
use App\Domain\Tariff\Models\Facility;
use App\Domain\Tariff\Models\Tariff;
use App\Filament\Pages\HousekeepingPage;
use App\Filament\Pages\RoomRackPage;
use App\Livewire\CounterPos;
use App\Livewire\Waiter\WaiterOrderApp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PhaseBRegencyOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_in_house_kitchen_posts_food_sales_to_4050_cogs_to_5025_and_updates_shift_label(): void
    {
        $cashier = User::where('email', 'cashier1@malabarclub.com')->firstOrFail();
        $this->actingAs($cashier);

        // Disable food_contractor module in license info cache to simulate Regency Club In-House Kitchen mode
        $allExceptContractor = array_values(array_diff(array_keys(LicenseManager::MODULES), ['food_contractor']));
        Cache::put('club_os_license_info', [
            'valid' => true,
            'status' => 'evaluation',
            'modules' => $allExceptContractor,
        ], 60);

        $counter = Counter::where('code', 'COUNTER-2')->firstOrFail();
        $shift = app(ShiftService::class)->openShift($counter->id, $cashier->id, 100000, 'Kitchen Test Shift');

        $kitchenItem = InventoryItem::create([
            'sku' => 'KIT-CHICKEN-01',
            'name' => 'Chicken Raw Cut (Kitchen)',
            'department_code' => 'food',
            'category' => 'food',
            'base_unit' => 'kg',
            'current_stock_qty' => 20.0,
            'current_avg_cost_paise' => 24000, // Rs 240 / kg
            'reorder_level' => 2.0,
            'is_active' => true,
        ]);

        $foodTariff = Tariff::firstOrCreate(
            ['code' => 'FOOD-CHICKEN-ROAST'],
            [
                'department_code' => 'food',
                'name' => 'Malabar Chicken Roast',
                'rate_paise' => 25000, // Rs 250
                'tax_percent' => 5.00,
                'effective_from' => now()->toDateString(),
                'is_active' => true,
            ]
        );

        $member = Member::firstOrFail();
        $billingService = app(BillingService::class);
        $bill = $billingService->createDraftBill(
            shift: $shift,
            customer: $member,
            departmentCode: 'food',
            items: [[
                'department_code' => 'food',
                'item_type' => 'tariff',
                'item_id' => $foodTariff->id,
                'item_name' => $foodTariff->name,
                'quantity' => 2,
                'unit_price_paise' => $foodTariff->rate_paise,
                'tax_percent' => 5.00,
            ]],
            idempotencyKey: 'kitchen_4050_' . uniqid(),
            notes: 'In-house kitchen food sale',
            userId: $cashier->id
        );

        $billingService->checkout($bill, [
            ['tender_type' => TenderType::CASH, 'amount_paise' => $bill->net_amount_paise],
        ], $cashier->id);

        // Revenue posted to 4050 (Food & Kitchen Sales Revenue)
        $acct4050 = Account::where('code', '4050')->firstOrFail();
        $credit4050 = JournalLine::whereHas('header', fn ($q) => $q->where('source_type', 'bill')->where('source_id', $bill->id))
            ->where('account_id', $acct4050->id)
            ->sum('credit_paise');
        $this->assertEquals(50000, (int) $credit4050);

        $manager = User::where('email', 'manager@malabarclub.com')->firstOrFail();

        // Internal kitchen ingredient issue posts COGS to 5025 with department 'food'
        $movement = app(InventoryService::class)->issueInternalConsumable(
            item: $kitchenItem,
            qty: 2.5,
            departmentCode: 'food',
            reason: 'Evening kitchen prep batch',
            facilityId: null,
            actor: $manager
        );
        $this->assertEquals('internal_issue', $movement->type);
        $this->assertEquals('food', $movement->department_code);
        $this->assertEquals(17.5, $kitchenItem->fresh()->current_stock_qty);

        $acct5025 = Account::where('code', '5025')->firstOrFail();
        $debit5025 = JournalLine::whereHas('header', fn ($q) => $q->where('source_type', 'internal_consumable_issue')->where('source_id', $movement->id))
            ->where('account_id', $acct5025->id)
            ->sum('debit_paise');
        $this->assertEquals(60000, (int) $debit5025);

        // Shift summary flips label to In-House Kitchen while preserving key
        $shiftDetails = app(ShiftService::class)->getShiftTransactionDetails($shift);
        $this->assertEquals('In-House Kitchen', $shiftDetails['contractor_turnover']['food_section_label']);
        $this->assertEquals(52500, $shiftDetails['contractor_turnover']['food_contractor_paise']);
        Cache::forget('club_os_license_info');
    }

    public function test_kerala_excise_fl4_register_calculates_opening_ksbc_receipts_sales_breakage_and_bulk_litres(): void
    {
        $manager = User::where('email', 'manager@malabarclub.com')->firstOrFail();
        $cashier = User::where('email', 'cashier1@malabarclub.com')->firstOrFail();
        $this->actingAs($manager);

        $liquor = InventoryItem::create([
            'sku' => 'FL4-MH-750',
            'name' => 'Mansion House Brandy',
            'department_code' => 'bar',
            'category' => 'liquor',
            'excise_category' => 'IMFL',
            'base_unit' => 'ml',
            'bottle_size_ml' => 750,
            'current_stock_qty' => 1500.0, // Opening: 2 bottles = 1.500 BL
            'current_avg_cost_paise' => 100, // Re 1 / ml
            'reorder_level' => 750.0,
            'is_active' => true,
        ]);

        // Historical movement yesterday so Opening balance on today is 1500 ml
        InventoryMovement::create([
            'inventory_item_id' => $liquor->id,
            'type' => 'opening_stock',
            'quantity' => 1500.0,
            'balance_after_qty' => 1500.0,
            'unit_cost_paise' => 100,
            'total_cost_paise' => 150000,
            'avg_cost_after_paise' => 100,
            'department_code' => 'bar',
            'created_by_user_id' => $manager->id,
            'created_at' => now()->subDays(2),
        ]);

        $supplier = Supplier::firstOrCreate(
            ['code' => 'KSBC-TSR'],
            ['name' => 'KSBC Thrissur Depot', 'gstin' => '32AAACK1234A1Z5', 'is_active' => true]
        );

        // Purchase 4 bottles (3000 ml) with KSBC permit details
        $invService = app(InventoryService::class);
        $invService->receivePurchase(
            supplier: $supplier,
            invoiceNumber: 'INV-KSBC-001',
            invoiceDate: now()->toDateString(),
            items: [[
                'inventory_item_id' => $liquor->id,
                'quantity' => 3000.0,
                'unit_cost_paise' => 100,
                'tax_percent' => 0.0,
            ]],
            idempotencyKey: 'ksbc_test_' . uniqid(),
            userId: $manager->id,
            permitNumber: 'KSBC/TSR/2027/8891',
            permitDate: now()->toDateString()
        );

        // Simulate sale of 750 ml (1 bottle) and breakage of 150 ml
        InventoryMovement::create([
            'inventory_item_id' => $liquor->id,
            'type' => 'sale_issue',
            'quantity' => -750.0,
            'balance_after_qty' => 3750.0,
            'unit_cost_paise' => 100,
            'total_cost_paise' => 75000,
            'avg_cost_after_paise' => 100,
            'department_code' => 'bar',
            'created_by_user_id' => $cashier->id,
            'created_at' => now(),
        ]);
        $liquor->update(['current_stock_qty' => 3750.0]);

        $invService->recordWastage($liquor->fresh(), 150.0, 'Dropped bottle behind bar counter', null, $manager->id);

        $report = app(FinancialReportService::class)->getKeralaExciseRegister(now()->toDateString(), now()->toDateString());

        $row = collect($report['items'])->firstWhere('sku', 'FL4-MH-750');
        $this->assertNotNull($row);
        $this->assertEquals('IMFL', $row['excise_group']);
        $this->assertEquals(750, $row['bottle_size_ml']);
        $this->assertEquals(1500.0, $row['opening_ml']);
        $this->assertEquals(3000.0, $row['receipts_ml']);
        $this->assertEquals(750.0, $row['sales_ml']);
        $this->assertEquals(150.0, $row['wastage_ml']);
        $this->assertEquals(3600.0, $row['closing_ml']);
        // 3600 ml / 750 ml = 4 full bottles + 600 ml loose, 3.600 BL
        $this->assertEquals('4 Btl + 600 ml', $row['closing_bottles_str']);
        $this->assertEquals(3.6, $row['closing_bl']);
        $this->assertStringContainsString('KSBC/TSR/2027/8891', $row['permit_refs']);
        $this->assertEquals(1, PurchaseReceipt::where('permit_number', 'KSBC/TSR/2027/8891')->count());
    }

    public function test_mobile_waiter_order_app_enforces_rbac_and_creates_held_tab_for_counter_pos(): void
    {
        $cashier = User::where('email', 'cashier1@malabarclub.com')->firstOrFail();
        $barCounter = Counter::where('code', 'COUNTER-2')->firstOrFail();
        $shift = app(ShiftService::class)->openShift($barCounter->id, $cashier->id, 200000, 'Bar Table Shift');

        $waiterUser = User::create([
            'name' => 'Rajan Bearer',
            'email' => 'waiter.rajan@malabarclub.com',
            'password' => Hash::make('WaiterPass@123'),
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $waiterUser->assignRole('waiter');

        $receptionUser = User::create([
            'name' => 'Front Desk Only',
            'email' => 'frontdesk.only@malabarclub.com',
            'password' => Hash::make('Pass@123'),
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $receptionUser->assignRole('reception');

        $this->actingAs($receptionUser)->get(route('waiter.orders'))->assertForbidden();

        // Waiter cannot open /pos settlement screen
        $this->actingAs($waiterUser)->get(route('pos'))->assertForbidden();
        $this->actingAs($waiterUser)->get(route('waiter.orders'))->assertOk();

        $member = Member::firstOrFail();
        $foodTariff = Tariff::where('department_code', 'food')->where('is_active', true)->first()
            ?? Tariff::where('department_code', 'bar')->where('is_active', true)->firstOrFail();

        Livewire::actingAs($waiterUser)
            ->test(WaiterOrderApp::class)
            ->call('selectTable', 'Table 3')
            ->call('selectMember', $member->id)
            ->call('addItemToCart', $foodTariff->id)
            ->call('sendOrderTicket')
            ->assertSet('lastOtRound', 1)
            ->assertSet('viewStep', 'ticket');

        $tab = PosHeldTab::forShift($shift->id)->where('table_identifier', 'Table 3')->first();
        $this->assertNotNull($tab);
        $this->assertEquals('open', $tab->status);
        $this->assertEquals(1, $tab->ot_round_count);
        $this->assertEquals($member->id, $tab->member_id);
        $this->assertEquals(1, $tab->item_count);
    }

    public function test_room_folio_with_advance_deposit_allows_orders_above_deposit_and_settles_balance_at_checkout(): void
    {
        $cashier = User::where('email', 'cashier1@malabarclub.com')->firstOrFail();
        $this->actingAs($cashier);

        $barCounter = Counter::where('code', 'COUNTER-2')->firstOrFail();
        app(ShiftService::class)->openShift($barCounter->id, $cashier->id, 200000, 'Bar & Kitchen Shift');

        $member = Member::firstOrFail();
        $guest = app(GuestService::class)->registerGuest([
            'first_name' => 'Arun',
            'last_name' => 'Menon',
            'phone' => '9847111222',
        ], Member::class, $member->id);

        $room = Facility::where('code', 'ROOM-101')->firstOrFail();
        $resService = app(RoomReservationService::class);

        // Scenario mirrors user example: Guest pays ₹500 advance/security deposit and accumulates ₹3,500 total charges -> ₹3,000 balance at checkout
        $res = $resService->createReservation([
            'facility_id' => $room->id,
            'guest_id' => $guest->id,
            'sponsor_member_id' => $member->id,
            'payer_type' => Guest::class,
            'payer_id' => $guest->id,
            'check_in_date' => now()->toDateString(),
            'check_out_date' => now()->addDay()->toDateString(),
            'rate_per_night_paise' => 200000, // ₹2,000 room rent
            'paid_amount_paise' => 0,
            'housekeeping_status' => 'clean',
        ], $cashier);

        // Cannot check in without payment or upfront deposit
        try {
            $resService->checkIn($res, $cashier);
            $this->fail('Expected PaymentRequiredException when checking in with zero payment & zero deposit');
        } catch (PaymentRequiredException $e) {
            $this->assertStringContainsString('requires full payment', $e->getMessage());
        }

        // Collect ₹500 upfront room security deposit & check in
        $res = $resService->collectSecurityDeposit($res, 50000, 'cash', $cashier);
        $res = $resService->checkIn($res, $cashier);
        $this->assertEquals(50000, $res->security_deposit_paise);

        // Charge ₹1,500 dining/bar order to Room Folio on Counter POS (total bill = ₹2,000 room + ₹1,500 folio = ₹3,500 > ₹500 advance!)
        $steakTariff = Tariff::firstOrCreate(
            ['code' => 'FOOD-PLATTER-1500'],
            [
                'department_code' => 'food',
                'name' => 'Club Family Grill Platter',
                'rate_paise' => 150000,
                'tax_percent' => 0.00,
                'effective_from' => now()->toDateString(),
                'is_active' => true,
            ]
        );

        Livewire::test(CounterPos::class)
            ->call('selectRoomGuest', $res->id)
            ->call('addToCart', $steakTariff->id)
            ->call('openSettleBillModal')
            ->call('chargeToRoomFolio')
            ->assertHasNoErrors();

        $res->refresh();
        $this->assertEquals(150000, $res->folio_charges_paise);
        $summary = $res->getFolioSummary();
        $this->assertEquals(350000, $summary['total_bill_paise']); // ₹3,500 total
        $this->assertEquals(50000, $summary['total_advance_paise']); // ₹500 advance
        $this->assertEquals(300000, $summary['balance_due_paise']); // ₹3,000 due at checkout

        // Direct checkOut() without collecting balance must be blocked!
        try {
            $resService->checkOut($res, $cashier);
            $this->fail('Expected PaymentRequiredException on checkOut with ₹3,000 unpaid balance');
        } catch (PaymentRequiredException $e) {
            $this->assertStringContainsString('3,000.00', $e->getMessage());
        }

        // Collect ₹3,000 remaining balance at Checkout via Digital UPI and check out room
        $checkedOut = $resService->collectCheckoutSettlement($res, 'upi', 300000, $cashier);
        $this->assertEquals('checked_out', $checkedOut->status);
        $this->assertEquals('dirty', $checkedOut->housekeeping_status);
        $this->assertEquals('dirty', $room->fresh()->housekeeping_status);

        $folioCharge = RoomFolioCharge::where('room_reservation_id', $res->id)->firstOrFail();
        $this->assertEquals('settled', $folioCharge->status);
        $this->assertEquals(BillStatus::PAID, $folioCharge->bill->fresh()->status);

        // Verify settlement journal balances exactly (Debits = Credits = ₹3,500)
        $checkoutJournal = JournalHeader::where('source_type', 'room_checkout')
            ->where('source_id', $res->id)
            ->with('lines')
            ->firstOrFail();
        $debits = $checkoutJournal->lines->sum('debit_paise');
        $credits = $checkoutJournal->lines->sum('credit_paise');
        $this->assertEquals(350000, $debits);
        $this->assertEquals(350000, $credits);
    }

    public function test_housekeeping_cleans_dirty_room_issues_facility_consumables_and_blocks_unauthorized_users(): void
    {
        $hkUser = User::create([
            'name' => 'Lakshmi Housekeeping',
            'email' => 'hk@malabarclub.com',
            'password' => Hash::make('HkPass@123'),
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $hkUser->assignRole('housekeeping');

        $waiterUser = User::create([
            'name' => 'Waiter Denied HK',
            'email' => 'waiter.denied.hk@malabarclub.com',
            'password' => Hash::make('WaiterPass@123'),
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $waiterUser->assignRole('waiter');

        $this->flushSession();
        $this->actingAs($waiterUser, 'web')->get('/admin/housekeeping')->assertForbidden();
        $this->flushSession();
        $this->actingAs($hkUser, 'web')->get('/admin/housekeeping')->assertOk();

        $room = Facility::where('code', 'ROOM-101')->firstOrFail();
        $room->update(['housekeeping_status' => 'dirty']);

        $amenity = InventoryItem::create([
            'sku' => 'RM-SOAP-KIT',
            'name' => 'Room Toiletry & Towel Kit',
            'department_code' => 'accommodation',
            'category' => 'rooms',
            'base_unit' => 'pcs',
            'current_stock_qty' => 50.0,
            'current_avg_cost_paise' => 12000, // ₹120/kit
            'reorder_level' => 10.0,
            'is_active' => true,
        ]);

        Livewire::actingAs($hkUser)
            ->test(HousekeepingPage::class)
            ->set('cleaningNotes', 'Deep sanitized Room 101')
            ->call('markRoomClean', $room->id)
            ->set('consumableItemId', $amenity->id)
            ->set('consumableDepartment', 'accommodation')
            ->set('consumableFacilityId', $room->id)
            ->set('consumableQty', 2)
            ->set('consumableReason', 'Fresh guest arrival kit for Room 101')
            ->call('issueConsumable')
            ->assertHasNoErrors();

        $this->assertEquals('clean', $room->fresh()->housekeeping_status);
        $this->assertNotNull($room->fresh()->last_cleaned_at);
        $this->assertEquals($hkUser->id, $room->fresh()->last_cleaned_by_user_id);
        $this->assertEquals(48.0, $amenity->fresh()->current_stock_qty);

        $this->assertEquals(1, HousekeepingLog::where('facility_id', $room->id)->where('action', 'cleaned')->count());
        $this->assertEquals(1, InventoryMovement::where('inventory_item_id', $amenity->id)->where('type', 'internal_issue')->where('facility_id', $room->id)->count());

        // Direct service check: unauthorized user without stock.issue_internal / stock.manage cannot issue consumables
        $this->expectException(UnauthorizedActionException::class);
        app(InventoryService::class)->issueInternalConsumable(
            item: $amenity->fresh(),
            qty: 1,
            departmentCode: 'sports',
            reason: 'Unauthorized shuttlecock issue',
            facilityId: null,
            actor: $waiterUser
        );
    }
}
