<?php

namespace Tests\Feature;

use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Models\ShiftCashMovement;
use App\Domain\Billing\Services\ShiftService;
use App\Domain\Finance\Exceptions\PeriodClosedException;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\FinancialPeriod;
use App\Domain\Finance\Models\JournalHeader;
use App\Domain\Finance\Services\ExpenseService;
use App\Domain\Integrations\Contracts\ReceiptPrinterInterface;
use App\Domain\Shared\Enums\ShiftStatus;
use App\Domain\Shared\Exceptions\ShiftNotOpenException;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Shared\Services\LicenseManager;
use App\Domain\Tariff\Models\Department;
use App\Livewire\CounterPos;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class CounterPettyCashExpenseTest extends TestCase
{
    use RefreshDatabase;

    protected Counter $counter;
    protected User $cashier;
    protected User $manager;
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        LicenseManager::removeInstalledLicenseKey();

        $barDept = Department::where('code', 'bar')->first() ?? Department::first();
        $this->counter = Counter::firstOrCreate(
            ['code' => 'CNT-PETTY-1'],
            [
                'name' => 'Bar Petty Cash Counter',
                'department_id' => $barDept?->id,
                'is_active' => true,
            ]
        );

        $this->cashier = User::where('username', 'cashier1')->firstOrFail();
        $this->manager = User::where('username', 'manager')->firstOrFail();
        $this->admin = User::where('username', 'admin')->firstOrFail();
    }

    public function test_counter_petty_cash_expense_posts_balanced_journal_reduces_expected_cash_and_reconciles_zero_discrepancy(): void
    {
        $shift = Shift::create([
            'counter_id' => $this->counter->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SHF-PETTY-001',
            'business_date' => today(),
            'status' => ShiftStatus::OPEN,
            'opened_at' => now(),
            'opening_float_paise' => 200000, // ₹2,000.00
        ]);

        $powerAccount = Account::where('code', '5110')->first()
            ?? Account::where('code', '5030')->firstOrFail();

        $this->actingAs($this->cashier, 'web');

        // Cashier records ₹350.00 petty-cash payout from Counter POS modal
        Livewire::test(CounterPos::class)
            ->call('openPettyCashModal')
            ->assertSet('showPettyCashModal', true)
            ->set('pettyCashPayee', 'Vadakkencherry Ice Supply')
            ->set('pettyCashAmount', 350.00)
            ->set('pettyCashAccountId', $powerAccount->id)
            ->set('pettyCashRef', 'CASH-MEMO-44')
            ->set('pettyCashNotes', 'Emergency bar ice blocks')
            ->call('recordPettyCashExpense')
            ->assertSet('showPettyCashModal', false)
            ->assertHasNoErrors();

        $expense = Expense::where('shift_id', $shift->id)->firstOrFail();
        $this->assertSame(35000, $expense->amount_paise);
        $this->assertSame('cash', $expense->payment_method);
        $this->assertSame('Vadakkencherry Ice Supply', $expense->payee);
        $this->assertSame('CASH-MEMO-44', $expense->document_reference);
        $this->assertSame($this->counter->department_id, $expense->department_id);

        // Verify balanced GL journal (Debit Expense Account / Credit 1010 Till Cash)
        $journal = JournalHeader::with('lines.account')->findOrFail($expense->journal_header_id);
        $this->assertTrue($journal->isBalanced());
        $debitLine = $journal->lines->firstWhere('debit_paise', 35000);
        $creditLine = $journal->lines->firstWhere('credit_paise', 35000);
        $this->assertNotNull($debitLine);
        $this->assertNotNull($creditLine);
        $this->assertSame($powerAccount->code, $debitLine->account->code);
        $this->assertSame('1010', $creditLine->account->code);

        // Verify 1:1 ShiftCashMovement and expected drawer cash deduction
        $movement = ShiftCashMovement::where('expense_id', $expense->id)->firstOrFail();
        $this->assertSame($shift->id, $movement->shift_id);
        $this->assertSame('petty_cash_out', $movement->type);
        $this->assertSame(35000, $movement->amount_paise);

        // Expected cash: ₹2,000.00 - ₹350.00 = ₹1,650.00 (165000 paise)
        $shift->refresh();
        $this->assertSame(165000, $shift->calculateExpectedCashPaise());

        // Shift transaction details & 80mm thermal slip include the petty-cash payout
        $details = app(ShiftService::class)->getShiftTransactionDetails($shift);
        $this->assertSame(35000, $details['drawer_reconciliation']['petty_cash_out_paise']);
        $this->assertSame(165000, $details['drawer_reconciliation']['expected_cash_paise']);
        $this->assertCount(1, $details['expenses']);

        $slip = app(ReceiptPrinterInterface::class)->render80mmShiftHandoverSlip($details);
        $this->assertStringContainsString('(-) Counter Petty-Cash Expenses:        -₹350.00', $slip);
        $this->assertStringContainsString($expense->expense_number, $slip);
        $this->assertStringContainsString('Vadakkencherry', $slip);

        // Closing shift with exact ₹1,650.00 counted yields zero discrepancy
        $closedShift = app(ShiftService::class)->closeShift($shift, 165000, 'Balanced after ice payout');
        $this->assertSame(165000, $closedShift->expected_cash_paise);
        $this->assertSame(0, $closedShift->discrepancy_paise);

        // Admin Expenses list displays the linked Counter Shift reference
        $this->actingAs($this->admin, 'web')
            ->get('/admin/expenses')
            ->assertStatus(200)
            ->assertSee($expense->expense_number)
            ->assertSee("Counter Shift #{$shift->shift_number}");
    }

    public function test_counter_petty_cash_prevents_overdrawing_till_idempotent_retries_and_closed_period_or_shift(): void
    {
        $shift = Shift::create([
            'counter_id' => $this->counter->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SHF-PETTY-002',
            'business_date' => today(),
            'status' => ShiftStatus::OPEN,
            'opened_at' => now(),
            'opening_float_paise' => 100000, // ₹1,000.00
        ]);

        $service = app(ExpenseService::class);

        // 1. Overdrawing till cash (> ₹1,000.00) must reject with zero DB mutations
        try {
            $service->recordCounterPettyCashExpense($shift, [
                'payee' => 'Overdraw Vendor',
                'amount_paise' => 150000,
            ], $this->cashier, 'idem-overdraw-1');
            $this->fail('Expected InvalidArgumentException when expense exceeds drawer cash.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Insufficient cash in till drawer', $e->getMessage());
        }
        $this->assertSame(0, Expense::where('shift_id', $shift->id)->count());

        // 2. Idempotent retry must NOT double-charge the drawer
        $first = $service->recordCounterPettyCashExpense($shift, [
            'payee' => 'Gas Agency',
            'amount_paise' => 40000,
        ], $this->cashier, 'idem-petty-100');

        $retry = $service->recordCounterPettyCashExpense($shift, [
            'payee' => 'Gas Agency',
            'amount_paise' => 40000,
        ], $this->cashier, 'idem-petty-100');

        $this->assertSame($first->id, $retry->id);
        $this->assertSame(1, Expense::where('shift_id', $shift->id)->count());
        $this->assertSame(1, ShiftCashMovement::where('shift_id', $shift->id)->where('type', 'petty_cash_out')->count());
        $this->assertSame(60000, $shift->fresh()->calculateExpectedCashPaise());

        // Reusing same idempotency key with altered payload must throw
        $this->expectException(\InvalidArgumentException::class);
        $service->recordCounterPettyCashExpense($shift, [
            'payee' => 'Gas Agency',
            'amount_paise' => 50000,
        ], $this->cashier, 'idem-petty-100');
    }

    public function test_closed_shift_and_closed_period_and_other_cashier_shift_are_blocked(): void
    {
        $service = app(ExpenseService::class);
        $otherCashier = User::where('username', 'cashier2')->first()
            ?? User::factory()->create(['username' => 'cashier2_petty', 'is_active' => true]);
        if (! $otherCashier->hasRole('cashier')) {
            $otherCashier->assignRole('cashier');
        }

        $openShift = Shift::create([
            'counter_id' => $this->counter->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SHF-PETTY-003',
            'business_date' => today(),
            'status' => ShiftStatus::OPEN,
            'opened_at' => now(),
            'opening_float_paise' => 100000,
        ]);

        // Another cashier without shifts.manage cannot pay from cashier1's open drawer
        try {
            $service->recordCounterPettyCashExpense($openShift, [
                'payee' => 'Unauthorized Drawer Payout',
                'amount_paise' => 10000,
            ], $otherCashier);
            $this->fail('Expected UnauthorizedActionException');
        } catch (UnauthorizedActionException $e) {
            $this->assertStringContainsString('your own active counter shift', $e->getMessage());
        }

        // Closed financial period blocks petty-cash expense
        FinancialPeriod::create([
            'period_code' => 'FP-CLOSED-PETTY',
            'start_date' => today()->subDays(5),
            'end_date' => today()->addDays(5),
            'status' => 'closed',
        ]);

        try {
            $service->recordCounterPettyCashExpense($openShift, [
                'payee' => 'Closed Period Vendor',
                'amount_paise' => 10000,
            ], $this->cashier);
            $this->fail('Expected PeriodClosedException');
        } catch (PeriodClosedException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Closed shift blocks petty-cash expense
        $closedShift = Shift::create([
            'counter_id' => $this->counter->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SHF-PETTY-004',
            'business_date' => today()->subDay(),
            'status' => ShiftStatus::CLOSED,
            'opened_at' => now()->subDay(),
            'closed_at' => now()->subHours(12),
            'opening_float_paise' => 100000,
            'expected_cash_paise' => 100000,
            'closing_cash_counted_paise' => 100000,
            'discrepancy_paise' => 0,
        ]);

        $this->expectException(ShiftNotOpenException::class);
        $service->recordCounterPettyCashExpense($closedShift, [
            'payee' => 'Closed Shift Vendor',
            'amount_paise' => 10000,
        ], $this->cashier);
    }

    public function test_pos_petty_cash_permission_gates_ui_and_preserves_cashier_admin_lockout(): void
    {
        $shift = Shift::create([
            'counter_id' => $this->counter->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SHF-PETTY-RBAC',
            'business_date' => today(),
            'status' => ShiftStatus::OPEN,
            'opened_at' => now(),
            'opening_float_paise' => 150000,
        ]);

        $cashierRole = Role::where('name', 'cashier')->firstOrFail();

        // 1. Cashier WITH counter.operate + pos.petty_cash can see Petty Cash in /pos, yet remains locked out of /admin
        $cashierRole->syncPermissions(['counter.operate', 'sales.checkout', 'pos.petty_cash']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $freshCashier = $this->cashier->fresh(['roles', 'permissions']);
        $this->actingAs($freshCashier, 'web')
            ->get('/pos')
            ->assertOk()
            ->assertSee('Petty Cash');

        $this->actingAs($freshCashier, 'web')
            ->get('/admin')
            ->assertForbidden();

        // 2. Revoking pos.petty_cash hides Petty Cash button and rejects Livewire execution
        $cashierRole->syncPermissions(['counter.operate', 'sales.checkout']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $unprivilegedCashier = $this->cashier->fresh(['roles', 'permissions']);
        $this->actingAs($unprivilegedCashier, 'web')
            ->get('/pos')
            ->assertOk()
            ->assertDontSee('openPettyCashModal');

        Livewire::actingAs($unprivilegedCashier)
            ->test(CounterPos::class)
            ->set('pettyCashPayee', 'Blocked Vendor')
            ->set('pettyCashAmount', 100)
            ->call('recordPettyCashExpense')
            ->assertSet('errorMessage', 'Access denied. Recording counter petty-cash expenses requires Counter Petty-Cash or Expense Management permission.');

        $this->assertSame(0, Expense::where('shift_id', $shift->id)->count());
    }
}
