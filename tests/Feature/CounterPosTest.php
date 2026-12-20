<?php

namespace Tests\Feature;

use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Models\Shift;
use App\Domain\Membership\Models\Member;
use App\Domain\Tariff\Models\Tariff;
use App\Livewire\CounterPos;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CounterPosTest extends TestCase
{
    use RefreshDatabase;

    protected User $cashier;
    protected Member $member;
    protected Counter $counter;
    protected Tariff $tariff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $this->cashier = User::where('email', 'cashier1@malabarclub.local')->firstOrFail();
        $this->member = Member::where('membership_number', 'MC-001')->firstOrFail();
        $this->counter = Counter::where('code', 'COUNTER-1')->firstOrFail();
        $this->tariff = Tariff::where('code', 'GUEST-BAR-ENTRY')->firstOrFail();
    }

    public function test_unauthenticated_user_redirected_to_login(): void
    {
        $response = $this->get('/pos');
        $response->assertRedirect('/login');
    }

    public function test_authenticated_cashier_can_access_pos(): void
    {
        $barCounter = Counter::where('code', 'COUNTER-2')->firstOrFail();
        app(\App\Domain\Billing\Services\ShiftService::class)->openShift(
            counterId: $barCounter->id,
            userId: $this->cashier->id,
            openingFloatPaise: 200000
        );

        $response = $this->actingAs($this->cashier)->get('/pos');
        $response->assertStatus(200);
        $response->assertSeeLivewire(CounterPos::class);
        $response->assertSee('id="top-bar-counter-title"', false);
        $response->assertSee(strtoupper($barCounter->name));
        $response->assertDontSee('⚡ Counter POS');
        $response->assertDontSee('Vadakkencherry');
        $response->assertSee('aria-label="User menu"', false);
        $response->assertSee('Change Password');
        $response->assertSee('Sign Out');
    }

    public function test_distraction_free_open_shift_gateway_hides_billing_workspace_until_opened(): void
    {
        $test = Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            // Shift is closed: only Open Shift form is visible
            ->assertSeeHtml('Open Counter Shift')
            ->assertSeeHtml('Opening Cash (₹)')
            ->assertDontSeeHtml('id="customer-search-input"')
            ->assertDontSeeHtml('id="item-search-input"')
            ->assertSeeHtml('SHIFT CLOSED');

        // Open shift
        $test->set('selectedCounterId', $this->counter->id)
            ->set('openingFloat', 2000.00)
            ->call('openShift')
            ->assertSet('errorMessage', null)
            // Now billing workspace is visible
            ->assertSeeHtml('id="customer-search-input"')
            ->assertSeeHtml('id="item-search-input"')
            ->assertSeeHtml('ONLINE')
            ->assertSeeHtml('Expected Cash');

        // Close shift
        $test->set('closingCashCounted', 2000.00)
            ->call('closeShift')
            ->assertSet('errorMessage', null)
            ->assertSet('activeShift', null)
            // Reverts to clean Open Shift screen
            ->assertSeeHtml('Open Counter Shift')
            ->assertDontSeeHtml('id="customer-search-input"')
            ->assertDontSeeHtml('id="item-search-input"');
    }

    public function test_cashier_counter_pos_full_workflow(): void
    {
        Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            // 1. Open shift with ₹2,000 float
            ->set('selectedCounterId', $this->counter->id)
            ->set('openingFloat', 2000.00)
            ->call('openShift')
            ->assertSet('errorMessage', null)
            ->assertSee('opened successfully')

            // 2. Search member by membership number
            ->set('searchQuery', 'MC-001')
            ->call('searchMember')
            ->assertSet('selectedMember.id', $this->member->id)
            ->assertSet('memberWalletBalancePaise', 0)

            // 3. Recharge wallet with ₹1,000 cash
            ->set('rechargeAmount', 1000.00)
            ->set('rechargeTender', 'cash')
            ->call('rechargeWallet')
            ->assertSet('errorMessage', null)
            ->assertSet('memberWalletBalancePaise', 100000)
            ->assertSet('showReceiptModal', true)
            ->call('closeReceiptModal')
            ->assertSet('showReceiptModal', false)

            // 4. Add guest entry tariff to cart (₹200 + 18% GST = ₹236)
            ->call('addToCart', $this->tariff->id)
            ->assertSet('cartNet', 236.00)

            // 5. Checkout via Prepaid Wallet
            ->call('checkout', 'prepaid')
            ->assertSet('errorMessage', null)
            ->assertSet('memberWalletBalancePaise', 76400) // ₹1,000 - ₹236 = ₹764.00
            ->assertSet('cart', [])
            ->assertSet('showReceiptModal', true)
            ->call('closeReceiptModal')

            // 6. Close Shift
            ->set('closingCashCounted', 3000.00) // Opening 2000 + Recharge 1000 = 3000
            ->call('closeShift')
            ->assertSet('errorMessage', null)
            ->assertSet('activeShift', null);
    }

    public function test_insufficient_prepaid_balance_blocks_checkout(): void
    {
        Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            ->set('selectedCounterId', $this->counter->id)
            ->set('openingFloat', 1000.00)
            ->call('openShift')
            ->set('searchQuery', 'MC-001')
            ->call('searchMember')
            ->assertSet('memberWalletBalancePaise', 0)
            ->call('addToCart', $this->tariff->id)
            ->call('checkout', 'prepaid')
            ->assertSee('Insufficient prepaid balance')
            ->assertSet('memberWalletBalancePaise', 0);
    }

    public function test_cannot_close_shift_with_unfilled_closing_cash(): void
    {
        Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            ->set('selectedCounterId', $this->counter->id)
            ->set('openingFloat', 2000.00)
            ->call('openShift')
            ->assertSet('errorMessage', null)
            ->assertSet('closingCashCounted', null)
            // Attempting to close without filling closingCashCounted should fail
            ->call('closeShift')
            ->assertSet('activeShift.status', \App\Domain\Shared\Enums\ShiftStatus::OPEN)
            ->assertSeeHtml('Please enter the physical closing cash counted or click &quot;Match Expected&quot;');
    }

    public function test_fill_expected_cash_populates_exact_expected_amount(): void
    {
        Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            ->set('selectedCounterId', $this->counter->id)
            ->set('openingFloat', 2000.00)
            ->call('openShift')
            ->assertSet('errorMessage', null)
            ->set('searchQuery', 'MC-001')
            ->call('searchMember')
            ->set('rechargeAmount', 500.00)
            ->set('rechargeTender', 'cash')
            ->call('rechargeWallet')
            ->assertSet('errorMessage', null)
            ->call('closeReceiptModal')
            // Expected cash is now 2000 + 500 = 2500
            ->assertSet('closingCashCounted', null)
            ->call('fillExpectedCash')
            ->assertSet('closingCashCounted', 2500.00)
            ->call('openCloseShiftModal')
            ->assertSet('showCloseShiftModal', true)
            ->assertSeeHtml('Close Shift')
            ->assertDontSeeHtml('Confirm Closing Cash &amp; End Shift')
            ->call('closeShift')
            ->assertSet('errorMessage', null)
            ->assertSet('showCloseShiftModal', false)
            ->assertSet('showReceiptModal', true)
            ->assertSet('activeShift', null)
            ->assertDispatched('shift-closed');
    }

    public function test_closing_shift_with_discrepancy_requires_remarks(): void
    {
        Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            ->set('selectedCounterId', $this->counter->id)
            ->set('openingFloat', 2000.00)
            ->call('openShift')
            ->assertSet('errorMessage', null)
            // Counted cash is 1900.00 (shortage of 100.00)
            ->set('closingCashCounted', 1900.00)
            ->set('shiftNotes', '')
            // Attempt close without remarks -> blocked with helpful guidance
            ->call('closeShift')
            ->assertSet('activeShift.status', \App\Domain\Shared\Enums\ShiftStatus::OPEN)
            ->assertSeeHtml('cash Shortage of ₹100.00 was detected')
            // Now provide mandatory variance explanation
            ->set('shiftNotes', 'Drawer counted ₹100 short; ₹100 note damaged and sent to treasury.')
            ->call('closeShift')
            ->assertSet('errorMessage', null)
            ->assertSet('activeShift', null)
            ->assertDispatched('shift-closed');
    }

    public function test_on_demand_wallet_recharge_modal_and_compact_toolbar_work_seamlessly(): void
    {
        Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            ->set('selectedCounterId', $this->counter->id)
            ->set('openingFloat', 2000.00)
            ->call('openShift')
            ->set('searchQuery', 'MC-001')
            ->call('searchMember')
            ->assertSeeHtml('Top Up Wallet')
            ->assertSet('showRechargeModal', false)
            ->call('openRechargeModal')
            ->assertSet('showRechargeModal', true)
            ->set('rechargeAmount', 500.00)
            ->set('rechargeTender', 'cash')
            ->call('rechargeWallet')
            ->assertSet('showRechargeModal', false)
            ->assertSet('showReceiptModal', true)
            ->assertSet('errorMessage', null);
    }

    public function test_three_column_running_tabs_rail_and_configurable_quick_items_visibility(): void
    {
        // Seeded active non-accommodation tariff exists (e.g. $this->tariff = GUEST-BAR-ENTRY)
        $this->assertNotEquals('accommodation', $this->tariff->department_code);

        // 1. Idle state (0 tabs, empty cart): Running Tabs sidebar hidden, Current Order hidden, Quick strip hidden
        $component = Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            ->set('selectedCounterId', $this->counter->id)
            ->set('openingFloat', 2000.00)
            ->call('openShift')
            ->assertDontSeeHtml('aria-label="Running Bar Tabs"')
            ->assertDontSeeHtml('<span>Current Order</span>')
            ->assertDontSeeHtml('No Member Selected')
            ->assertDontSeeHtml('Venu (MC-001)')
            ->assertSeeHtml('role="toolbar" aria-label="Counter shift actions"')
            ->assertSeeHtml('lg:col-span-12 space-y-3')
            ->assertDontSeeHtml('Quick:</span>');

        // 2. Selecting member reveals side-by-side Member Details card next to Member search; Current Order still hidden
        $component
            ->set('searchQuery', 'MC-001')
            ->call('searchMember')
            ->assertSeeHtml('lg:col-span-5')
            ->assertSeeHtml('lg:col-span-7')
            ->assertSeeHtml('Top Up Wallet')
            ->assertDontSeeHtml('<span>Current Order</span>');

        // Ensure Member Search (lg:col-span-5), Member Card (lg:col-span-7), and Add Items (#item-search-input) are properly closed siblings
        $renderedHtml = $component->html();
        $dom = new \DOMDocument();
        @$dom->loadHTML($renderedHtml);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(
            0,
            $xpath->query('//div[contains(@class, "lg:col-span-5")]//div[contains(@class, "lg:col-span-7")]')->length,
            'Member details card must sit beside the search card, not nested inside it.'
        );
        $this->assertSame(
            0,
            $xpath->query('//div[contains(@class, "lg:col-span-5") or contains(@class, "lg:col-span-7")]//*[@id="item-search-input"]')->length,
            'Item search must sit cleanly below the Member row, not inside it.'
        );

        // 3. Adding an item reveals Current Order & clean 2-button Table Check | Settle Bill controls
        $component
            ->call('addToCart', $this->tariff->id)
            ->assertSeeHtml('<span>Current Order</span>')
            ->assertSeeHtml('Hold Tab')
            ->assertSeeHtml('<span>Table Check</span>')
            ->assertSeeHtml('>F7</kbd>')
            ->assertSeeHtml('<span>Settle Bill</span>')
            ->assertSeeHtml('>F8</kbd>')
            ->call('openSettleBillModal')
            ->assertSet('showPaymentConfirmModal', true)
            // MC-001 has ₹0 balance initially, so smart default picks 'cash'
            ->assertSet('pendingTenderType', 'cash')
            ->call('selectPendingTender', 'digital')
            ->assertSet('pendingTenderType', 'digital')
            ->call('selectPendingTender', 'prepaid')
            ->assertSet('pendingTenderType', 'prepaid')
            ->call('closePaymentConfirmModal')
            ->assertSet('showPaymentConfirmModal', false);

        // With sufficient wallet balance, Settle Bill smart-defaults to 'prepaid'
        $this->member->wallet->update(['balance_paise' => 500000]);
        $component
            ->set('searchQuery', 'MC-001')
            ->call('searchMember')
            ->call('openSettleBillModal')
            ->assertSet('pendingTenderType', 'prepaid')
            ->call('closePaymentConfirmModal');

        // 4. Holding a tab reveals narrow 2-column Running Tabs sidebar (2/10 split) and clears/hides empty Current Order
        $component
            ->call('openHoldTabModal')
            ->set('tabTableIdentifier', 'T-5')
            ->call('holdCurrentCart')
            ->assertSet('errorMessage', null)
            ->assertSeeHtml('aria-label="Running Bar Tabs"')
            ->assertSeeHtml('lg:col-span-2 space-y-2.5')
            ->assertSeeHtml('lg:col-span-10 space-y-3')
            ->assertDontSeeHtml('<span>Current Order</span>');

        // 5. When Admin enables Quick Items in System Settings, the strip renders on POS
        \App\Domain\Shared\Models\SystemSetting::set('pos_show_quick_items', '1', 'billing');

        Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            ->assertSeeHtml('Quick:</span>')
            ->assertSee($this->tariff->name);
    }
}
