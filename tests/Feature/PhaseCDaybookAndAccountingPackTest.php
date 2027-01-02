<?php

namespace Tests\Feature;

use App\Domain\Finance\Exceptions\PeriodClosedException;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\AccountingVoucher;
use App\Domain\Finance\Models\BankAccount;
use App\Domain\Finance\Models\JournalHeader;
use App\Domain\Finance\Services\AccountingDaybookService;
use App\Domain\Finance\Services\BankingService;
use App\Domain\Finance\Services\FinancialReportService;
use App\Domain\Finance\Services\JournalService;
use App\Domain\Finance\Services\PeriodClosingService;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Filament\Pages\AccountingDaybookPage;
use App\Filament\Pages\FinancialReportsPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class PhaseCDaybookAndAccountingPackTest extends TestCase
{
    use RefreshDatabase;

    protected User $accountant;
    protected User $auditor;
    protected User $cashier;
    protected BankAccount $bankA;
    protected BankAccount $bankB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->accountant = User::create([
            'name' => 'Club Accountant',
            'email' => 'accountant.phasec@malabarclub.com',
            'password' => Hash::make('AcctPass@123'),
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $this->accountant->assignRole('accountant');

        $this->auditor = User::create([
            'name' => 'External Auditor',
            'email' => 'auditor.phasec@malabarclub.com',
            'password' => Hash::make('AuditPass@123'),
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $this->auditor->assignRole('auditor');

        $this->cashier = User::where('email', 'cashier1@malabarclub.com')->firstOrFail();

        $banking = app(BankingService::class);
        $this->bankA = $banking->createBankAccount([
            'account_name' => 'Main Operational Current',
            'bank_name' => 'State Bank of India',
            'branch_name' => 'Thrissur',
            'account_number' => '1122334455',
            'ifsc_code' => 'SBIN0001234',
            'opening_balance_paise' => 500000, // ₹5,000
            'is_primary' => true,
        ]);

        $this->bankB = $banking->createBankAccount([
            'account_name' => 'Reserve Savings A/c',
            'bank_name' => 'Federal Bank',
            'branch_name' => 'Thrissur',
            'account_number' => '9988776655',
            'ifsc_code' => 'FDRL0004321',
            'opening_balance_paise' => 100000, // ₹1,000
            'is_primary' => false,
        ]);
    }

    public function test_daybook_vouchers_receipt_payment_contra_journal_and_bank_balances(): void
    {
        $service = app(AccountingDaybookService::class);
        $today = now()->toDateString();

        // 1. Receipt Voucher into Bank A (₹2,500 Interest Income 4070)
        $rv = $service->postReceiptVoucher([
            'business_date' => $today,
            'payment_mode' => 'bank',
            'bank_account_id' => $this->bankA->id,
            'party_name' => 'State Bank of India',
            'reference_number' => 'NEFT-FD-INT',
            'narration' => 'Quarterly FD interest credited',
            'lines' => [
                ['account_code' => '4070', 'amount_paise' => 250000],
            ],
        ], $this->accountant);

        $this->assertEquals(750000, $this->bankA->fresh()->current_balance_paise); // 5000 + 2500
        $this->assertTrue($rv->journalHeader->isBalanced());

        // 2. Payment Voucher out of Bank A (₹1,200 Clubhouse repairs 5210)
        $pv = $service->postPaymentVoucher([
            'business_date' => $today,
            'payment_mode' => 'bank',
            'bank_account_id' => $this->bankA->id,
            'party_name' => 'Kerala Electricals',
            'reference_number' => 'CHQ-1042',
            'narration' => 'DG set panel repair charges',
            'lines' => [
                ['account_code' => '5210', 'amount_paise' => 120000],
            ],
        ], $this->accountant);

        $this->assertEquals(630000, $this->bankA->fresh()->current_balance_paise); // 7500 - 1200
        $this->assertTrue($pv->journalHeader->isBalanced());

        // 3. Contra Voucher (Inter-bank transfer Bank A -> Bank B ₹1,300)
        $cv = $service->postContraVoucher([
            'business_date' => $today,
            'direction' => 'bank_to_bank',
            'bank_account_id' => $this->bankA->id,
            'contra_bank_account_id' => $this->bankB->id,
            'amount_paise' => 130000,
            'reference_number' => 'TRF-001',
            'narration' => 'Move corpus surplus to reserve savings',
        ], $this->accountant);

        $this->assertEquals(500000, $this->bankA->fresh()->current_balance_paise); // 6300 - 1300
        $this->assertEquals(230000, $this->bankB->fresh()->current_balance_paise); // 1000 + 1300

        // 4. Journal Voucher (Provision for TDS Payable 5440 -> 2050 ₹500)
        $jv = $service->postJournalVoucher([
            'business_date' => $today,
            'narration' => 'Monthly audit fee TDS accrual',
            'lines' => [
                ['account_code' => '5440', 'debit_paise' => 50000],
                ['account_code' => '2050', 'credit_paise' => 50000],
            ],
        ], $this->accountant);

        $this->assertEquals(50000, $jv->total_amount_paise);
        $this->assertTrue($jv->journalHeader->isBalanced());

        $daybook = $service->getDaybookEntries($today, $today, 'vouchers_only');
        $this->assertEquals(4, $daybook['summary']['total_entries']);
    }

    public function test_safe_voucher_and_standalone_journal_reversal_and_period_locks(): void
    {
        $service = app(AccountingDaybookService::class);
        $today = now()->toDateString();

        // Post an erroneous Payment Voucher from Bank A (₹1,000)
        $pv = $service->postPaymentVoucher([
            'business_date' => $today,
            'payment_mode' => 'bank',
            'bank_account_id' => $this->bankA->id,
            'party_name' => 'Wrong Vendor',
            'narration' => 'Typo payout entry',
            'lines' => [
                ['account_code' => '5210', 'amount_paise' => 100000],
            ],
        ], $this->accountant);
        $this->assertEquals(400000, $this->bankA->fresh()->current_balance_paise);

        // Reverse via AccountingDaybookPage Livewire ("Reverse & Edit")
        Livewire::actingAs($this->accountant)
            ->test(AccountingDaybookPage::class)
            ->call('openReverseModal', $pv->journal_header_id, $pv->id, $pv->voucher_number)
            ->set('reversalReason', 'Entered against wrong vendor and wrong GL head')
            ->set('reversalDate', $today)
            ->call('confirmReversal', true)
            ->assertSet('activeTab', 'payment')
            ->assertSet('partyName', 'Wrong Vendor');

        // Original is marked reversed, Bank A balance restored cleanly, cannot reverse twice
        $this->assertTrue($pv->fresh()->isReversed());
        $this->assertEquals(500000, $this->bankA->fresh()->current_balance_paise);

        try {
            $service->reverseVoucher($pv->fresh(), 'Double reversal attempt', $today, $this->accountant);
            $this->fail('Expected InvalidArgumentException when reversing already-reversed voucher');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('already been reversed', $e->getMessage());
        }

        // Test standalone journal reversal
        $standalone = app(JournalService::class)->post(
            sourceType: 'manual_journal',
            sourceId: 998877,
            description: 'Standalone wrong journal',
            lines: [
                ['account_code' => '5030', 'debit_paise' => 25000],
                ['account_code' => '1010', 'credit_paise' => 25000],
            ],
            userId: $this->accountant->id
        );
        $revJournal = $service->reverseStandaloneJournal($standalone, 'Reversing wrong expense', $today, $this->accountant);
        $this->assertEquals('journal_reversal', $revJournal->source_type);
        $this->assertTrue($standalone->fresh()->isReversed());

        // Closed financial period must block both new vouchers and reversals on closed dates
        $pastDate = now()->subMonths(2)->startOfMonth()->toDateString();
        app(PeriodClosingService::class)->closePeriod(
            'CLOSED-PRIOR',
            now()->subMonths(2)->startOfMonth()->toDateString(),
            now()->subMonths(2)->endOfMonth()->toDateString(),
            'Locked prior month',
            $this->accountant
        );

        $this->expectException(PeriodClosedException::class);
        $service->postReceiptVoucher([
            'business_date' => $pastDate,
            'payment_mode' => 'cash',
            'narration' => 'Backdated attempt',
            'lines' => [['account_code' => '4060', 'amount_paise' => 10000]],
        ], $this->accountant);
    }

    public function test_daybook_rbac_enforces_accountant_auditor_and_blocks_cashier(): void
    {
        $this->flushSession();
        $this->actingAs($this->cashier, 'web')->get('/admin/accounting-daybook')->assertForbidden();

        $this->flushSession();
        $this->actingAs($this->auditor, 'web')->get('/admin/accounting-daybook')->assertOk();

        $this->flushSession();
        $this->actingAs($this->accountant, 'web')->get('/admin/accounting-daybook')->assertOk();

        // Auditor is read-only: cannot post vouchers
        $this->expectException(UnauthorizedActionException::class);
        app(AccountingDaybookService::class)->postReceiptVoucher([
            'business_date' => now()->toDateString(),
            'payment_mode' => 'cash',
            'narration' => 'Unauthorized auditor post',
            'lines' => [['account_code' => '4060', 'amount_paise' => 10000]],
        ], $this->auditor);
    }

    public function test_statutory_accounting_pack_trial_balance_balance_sheet_ledger_cashbook_and_gst(): void
    {
        $daybook = app(AccountingDaybookService::class);
        $today = now()->toDateString();

        // Seed opening corpus & cash activity cleanly in Ledger:
        // 1. Capital corpus introduced into Cash (₹50,000): Dr 1010 Cash / Cr 3010 Corpus
        $daybook->postJournalVoucher([
            'business_date' => $today,
            'narration' => 'Opening Cash Corpus Verification',
            'lines' => [
                ['account_code' => '1010', 'debit_paise' => 5000000],
                ['account_code' => '3010', 'credit_paise' => 5000000],
            ],
        ], $this->accountant);

        // 2. Receipt of Hall Hire ₹10,000 + ₹1,800 GST via Cash (Dr 1010 ₹11,800 -> Cr 4060 ₹10,000 + Cr 2030 ₹1,800)
        $daybook->postReceiptVoucher([
            'business_date' => $today,
            'payment_mode' => 'cash',
            'party_name' => 'Member Event',
            'narration' => 'Banquet hall advance receipt',
            'lines' => [
                ['account_code' => '4060', 'amount_paise' => 1000000],
                ['account_code' => '2030', 'amount_paise' => 180000],
            ],
        ], $this->accountant);

        // 3. Payment of Kitchen Gas ₹3,000 via Cash
        $daybook->postPaymentVoucher([
            'business_date' => $today,
            'payment_mode' => 'cash',
            'party_name' => 'HP Commercial Gas',
            'narration' => 'LPG Cylinders for Kitchen',
            'lines' => [
                ['account_code' => '5460', 'amount_paise' => 300000],
            ],
        ], $this->accountant);

        $reports = app(FinancialReportService::class);

        // Trial Balance
        $tb = $reports->getTrialBalance($today, $today);
        $this->assertTrue($tb['summary']['is_balanced']);
        $this->assertGreaterThan(0, $tb['summary']['total_closing_debits_paise']);
        $this->assertEquals(
            $tb['summary']['total_closing_debits_paise'],
            $tb['summary']['total_closing_credits_paise']
        );

        // Balance Sheet: Assets === Liabilities + Corpus & Surplus
        $bs = $reports->getBalanceSheet($today);
        $this->assertTrue($bs['summary']['is_balanced']);
        $this->assertEquals(
            $bs['summary']['total_assets_paise'],
            $bs['summary']['total_liabilities_and_equity_paise']
        );
        $this->assertEquals(700000, $bs['current_net_surplus_paise']); // 10,000 Revenue - 3,000 Expense = 7,000

        // Account Ledger Statement for Cash (1010): 50,000 + 11,800 - 3,000 = 58,800 Dr
        $cashAcct = Account::where('code', '1010')->firstOrFail();
        $ledger = $reports->getAccountLedgerStatement($cashAcct->id, $today, $today);
        $this->assertEquals(5880000, $ledger['closing_abs_paise']);
        $this->assertEquals('Dr', $ledger['closing_side']);

        // Cash & Bank Book + GST Summary
        $cashBook = $reports->getCashAndBankBook($today, $today);
        $this->assertEquals(5880000, $cashBook['cash_book']['closing_abs_paise']);

        $gst = $reports->getGstSummaryReport($today, $today);
        $this->assertEquals(180000, $gst['summary']['gl_2030_closing_paise']);

        // Reports Hub UI tabs render cleanly for Accountant
        Livewire::actingAs($this->accountant)
            ->test(FinancialReportsPage::class)
            ->call('setActiveTab', 'trial_balance')
            ->assertSee('Trial Balance')
            ->call('setActiveTab', 'balance_sheet')
            ->assertSee('Liabilities')
            ->call('setActiveTab', 'account_ledger')
            ->assertSee('Opening:')
            ->call('setActiveTab', 'cash_bank_book')
            ->assertSee('Cash in Hand Book (1010)')
            ->call('setActiveTab', 'gst_summary')
            ->assertSee('Statutory GST Tax Summary');
    }
}
