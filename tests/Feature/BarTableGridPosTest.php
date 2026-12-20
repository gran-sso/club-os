<?php

namespace Tests\Feature;

use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Models\PosHeldTab;
use App\Domain\Membership\Models\Member;
use App\Domain\Tariff\Models\Tariff;
use App\Livewire\CounterPos;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BarTableGridPosTest extends TestCase
{
    use RefreshDatabase;

    protected User $cashier;
    protected Counter $standardCounter;
    protected Counter $barCounter;
    protected Member $member;
    protected Tariff $beerTariff;
    protected Tariff $foodTariff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $this->cashier = User::where('email', 'cashier1@malabarclub.local')->firstOrFail();
        $this->standardCounter = Counter::where('code', 'COUNTER-1')->firstOrFail();
        $this->barCounter = Counter::where('code', 'COUNTER-2')->firstOrFail();
        $this->member = Member::where('membership_number', 'MC-001')->firstOrFail();
        $this->member->wallet->update(['balance_paise' => 500000]);

        $this->beerTariff = Tariff::where('code', 'BAR-BEER-KF')->firstOrFail();
        $this->foodTariff = Tariff::where('code', 'FOOD-MEALS')->firstOrFail();
    }

    public function test_bar_counter_opens_into_table_grid_and_supports_custom_table_labels(): void
    {
        $this->assertFalse($this->standardCounter->isBarTableGrid());
        $this->assertTrue($this->barCounter->isBarTableGrid());

        // Custom configured bar tables render as equal squares
        $this->barCounter->update([
            'table_labels' => ['Bar T-1', 'Bar T-2', 'Lawn 1', 'AC Lounge'],
        ]);

        Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            ->set('selectedCounterId', $this->barCounter->id)
            ->set('openingFloat', 2000.00)
            ->call('openShift')
            ->assertSet('barGridView', 'tables')
            ->assertSeeHtml('aria-label="Bar Tables Grid"')
            ->assertSeeHtml('id="bar-walkup-btn"')
            ->assertSeeHtml('wire.openWalkUpBarOrder()')
            ->assertSeeHtml('lg:grid-cols-8 xl:grid-cols-10')
            ->assertSeeHtml('bottom-12 right-4')
            ->assertSee('Bar T-1')
            ->assertSee('Lawn 1')
            ->assertSee('AC Lounge')
            ->assertSee('Available')
            ->assertDontSeeHtml('id="item-search-input"');
    }

    public function test_bar_table_tap_unified_incremental_ot_and_settlement_lifecycle(): void
    {
        $component = Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            ->set('selectedCounterId', $this->barCounter->id)
            ->set('openingFloat', 2000.00)
            ->call('openShift')
            ->assertSet('barGridView', 'tables');

        // 1. Tap free "Table 4" square -> opens focused order screen pre-bound to Table 4
        $component
            ->call('openBarTable', 'Table 4')
            ->assertSet('barGridView', 'order')
            ->assertSet('tableNumber', 'Table 4')
            ->assertDispatched('focus-customer-search');

        // 2. Select Member & add both Bar + Food items on keyboard search
        $component
            ->set('searchQuery', 'MC-001')
            ->call('searchMember')
            ->call('addToCart', $this->beerTariff->id)
            ->call('addToCart', $this->foodTariff->id)
            ->assertCount('cart', 2)
            ->assertSeeHtml('id="bar-print-ot-btn"');

        // 3. Print unified OT & Back -> saves held tab, prints Round #1 with BOTH bar & food on one slip
        $component
            ->call('printOrderTicketAndParkTab')
            ->assertSet('errorMessage', null)
            ->assertSet('showReceiptModal', true)
            ->assertSet('isOrderTicketReceipt', true);

        $round1Ot = $component->get('receiptContent');
        $this->assertStringContainsString('ORDER TICKET (OT) - ROUND #1', $round1Ot);
        $this->assertStringContainsString('Table:    Table 4', $round1Ot);
        $this->assertStringContainsString('Kingfisher', $round1Ot);
        $this->assertStringContainsString('Meals', $round1Ot);
        $this->assertStringContainsString('x 1', $round1Ot);

        // Closing the OT returns automatically to the distraction-free Table Grid
        $component
            ->call('closeReceiptModal')
            ->assertSet('showReceiptModal', false)
            ->assertSet('barGridView', 'tables')
            ->assertSet('cart', [])
            ->assertSee('OT #1')
            ->assertSee($this->member->name);

        // Verify persisted tab OT state
        $tab = PosHeldTab::where('table_identifier', 'Table 4')->firstOrFail();
        $this->assertSame(1, $tab->ot_round_count);

        // 4. Tap occupied "Table 4" -> loads existing tab, adds 1 more Beer (Round 2)
        $component
            ->call('openBarTable', 'Table 4')
            ->assertSet('barGridView', 'order')
            ->assertSet('activeHeldTabId', $tab->id)
            ->assertCount('cart', 2);

        // Calling Print OT without adding new items refuses empty duplicate OT cleanly
        $component
            ->call('printOrderTicketAndParkTab')
            ->assertSet('showReceiptModal', false)
            ->assertSee('No new items added since OT Round #1');

        // Bump Beer from 1 -> 3 (so Round 2 OT must print ONLY "x 2" Beer and NOT repeat Meals)
        $component
            ->call('setCartQuantity', 0, 3)
            ->call('printOrderTicketAndParkTab')
            ->assertSet('showReceiptModal', true)
            ->assertSet('isOrderTicketReceipt', true);

        $round2Ot = $component->get('receiptContent');
        $this->assertStringContainsString('ROUND #2 ADD-ON', $round2Ot);
        $this->assertStringContainsString('Kingfisher', $round2Ot);
        $this->assertStringContainsString('x 2', $round2Ot);
        $this->assertStringNotContainsString('Meals', $round2Ot);

        $component
            ->call('closeReceiptModal')
            ->assertSet('barGridView', 'tables')
            ->assertSee('OT #2');

        // 5. Reopen Table 4, click Back to Tables -> keeps tab intact; then Settle Bill -> frees Table 4
        $component
            ->call('openBarTable', 'Table 4')
            ->call('returnToBarTableGrid')
            ->assertSet('barGridView', 'tables')
            ->assertSee('OT #2');

        $component
            ->call('openBarTable', 'Table 4')
            ->call('openSettleBillModal')
            ->assertSet('showPaymentConfirmModal', true)
            ->assertSet('pendingTenderType', 'prepaid')
            ->call('confirmCheckout')
            ->assertSet('showReceiptModal', true)
            ->assertSet('isOrderTicketReceipt', false)
            ->call('closeReceiptModal')
            ->assertSet('barGridView', 'tables')
            ->assertDontSee('OT #2');

        $this->assertSame('settled', $tab->fresh()->status);
    }

    public function test_saved_guest_appears_in_pos_search_and_can_print_ot_and_settle_cash(): void
    {
        /** @var \App\Domain\Access\Services\GuestService $guestService */
        $guestService = app(\App\Domain\Access\Services\GuestService::class);
        $guest = $guestService->registerGuest(
            personData: [
                'first_name' => 'Arjun',
                'last_name' => 'Nair',
                'phone' => '9847012345',
            ],
            sponsorType: Member::class,
            sponsorId: $this->member->id
        );

        $component = Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            ->set('selectedCounterId', $this->barCounter->id)
            ->set('openingFloat', 2000.00)
            ->call('openShift')
            ->call('openWalkUpBarOrder')
            ->assertSet('barGridView', 'order');

        // Typing full saved guest name displays the saved guest in POS search results
        $component
            ->set('searchQuery', 'Arjun Nair')
            ->assertSet('customerSearchResults.0.type', 'guest')
            ->assertSet('customerSearchResults.0.id', $guest->id)
            ->assertSee('Arjun Nair')
            ->assertSee('Saved Guest')
            ->call('selectHighlightedCustomer')
            ->assertSet('customerType', 'guest')
            ->assertSet('selectedGuest.id', $guest->id)
            ->assertSet('selectedMember', null)
            ->assertSee('Cash or UPI settlement');

        // Add bar item, print unified OT, reload tab, and settle via Cash (smart default for guests)
        $component
            ->call('addToCart', $this->beerTariff->id)
            ->call('printOrderTicketAndParkTab')
            ->assertSet('showReceiptModal', true)
            ->assertSet('isOrderTicketReceipt', true);

        $this->assertStringContainsString('Arjun Nair', $component->get('receiptContent'));

        $tab = PosHeldTab::where('guest_id', $guest->id)->firstOrFail();
        $this->assertSame('guest', $tab->customer_type);

        $component
            ->call('closeReceiptModal')
            ->assertSet('barGridView', 'tables')
            ->call('loadHeldTab', $tab->id)
            ->assertSet('selectedGuest.id', $guest->id)
            ->call('openSettleBillModal')
            ->assertSet('pendingTenderType', 'cash')
            ->call('confirmCheckout')
            ->assertSet('errorMessage', null)
            ->assertSet('showReceiptModal', true);

        $bill = \App\Domain\Billing\Models\Bill::where('customer_type', \App\Domain\Access\Models\Guest::class)
            ->where('customer_id', $guest->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($bill);
        $this->assertSame('paid', $bill->status->value);
    }
}
