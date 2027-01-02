<?php

namespace App\Filament\Pages;

use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\AccountingVoucher;
use App\Domain\Finance\Models\BankAccount;
use App\Domain\Finance\Models\JournalHeader;
use App\Domain\Finance\Services\AccountingDaybookService;
use App\Domain\Shared\Services\LicenseManager;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class AccountingDaybookPage extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|\UnitEnum|null $navigationGroup = 'Finance & Audit Ledger';

    protected static ?int $navigationSort = 0;

    protected static ?string $navigationLabel = 'Accounting Daybook & Vouchers';

    protected static ?string $title = 'Accounting Daybook & Voucher Entry';

    protected static ?string $slug = 'accounting-daybook';

    protected string $view = 'filament.pages.accounting-daybook';

    public static function canAccess(): bool
    {
        if (! LicenseManager::isActive('accounting')) {
            return false;
        }

        $user = auth()->user();

        return (bool) ($user && $user->hasAnyClubPermission(['daybook.view', 'journals.view']));
    }

    // Active Workspace Tab ('daybook' | 'receipt' | 'payment' | 'contra' | 'journal')
    public string $activeTab = 'daybook';

    // Daybook Filter State
    public string $startDate = '';
    public string $endDate = '';
    public string $sourceFilter = 'all';
    public ?int $accountFilter = null;
    public string $searchQuery = '';
    public array $daybookData = [];
    public ?int $expandedJournalId = null;

    // Receipt / Payment Form State
    public string $voucherDate = '';
    public string $paymentMode = 'cash'; // cash | bank | upi | cheque
    public ?int $bankAccountId = null;
    public string $partyName = '';
    public string $referenceNumber = '';
    public string $narration = '';
    public string $notes = '';
    public array $voucherLines = [];

    // Contra Form State
    public string $contraDirection = 'cash_to_bank'; // cash_to_bank | bank_to_cash | bank_to_bank
    public ?int $contraFromBankId = null;
    public ?int $contraToBankId = null;
    public float $contraAmountRupees = 0;
    public string $contraReference = '';
    public string $contraNarration = '';

    // Journal Voucher Form State (Dr = Cr lines)
    public array $journalLines = [];

    // Reversal Modal State
    public bool $showReverseModal = false;
    public ?int $reversingJournalId = null;
    public ?int $reversingVoucherId = null;
    public string $reversingLabel = '';
    public string $reversalDate = '';
    public string $reversalReason = '';

    // Print Voucher Modal State
    public bool $showPrintModal = false;
    public ?array $printVoucherData = null;

    public function mount(): void
    {
        $today = now()->toDateString();
        $this->startDate = now()->startOfMonth()->toDateString();
        $this->endDate = $today;
        $this->voucherDate = $today;
        $this->reversalDate = $today;

        $primaryBank = BankAccount::where('is_active', true)->orderByDesc('is_primary')->first();
        $this->bankAccountId = $primaryBank?->id;
        $this->contraFromBankId = $primaryBank?->id;

        $this->resetVoucherLines('4060');
        $this->resetJournalLines();
        $this->refreshDaybook();
    }

    public function canManageDaybook(): bool
    {
        return (bool) auth()->user()?->hasAnyClubPermission(['daybook.manage', 'journals.manage']);
    }

    public function canReverseEntries(): bool
    {
        return (bool) auth()->user()?->hasAnyClubPermission(['journals.reverse', 'daybook.manage']);
    }

    public function getAccountsProperty()
    {
        return Account::where('is_active', true)->orderBy('code')->get();
    }

    public function getBankAccountsProperty()
    {
        return BankAccount::where('is_active', true)->orderByDesc('is_primary')->orderBy('bank_name')->get();
    }

    public function switchTab(string $tab): void
    {
        $this->activeTab = $tab;

        if ($tab === 'receipt' && empty($this->voucherLines)) {
            $this->resetVoucherLines('4060');
        } elseif ($tab === 'payment' && empty($this->voucherLines)) {
            $this->resetVoucherLines('5210');
        } elseif ($tab === 'journal' && empty($this->journalLines)) {
            $this->resetJournalLines();
        } elseif ($tab === 'daybook') {
            $this->refreshDaybook();
        }
    }

    public function refreshDaybook(): void
    {
        $this->daybookData = app(AccountingDaybookService::class)->getDaybookEntries(
            startDate: $this->startDate,
            endDate: $this->endDate,
            sourceFilter: $this->sourceFilter,
            accountId: $this->accountFilter,
            search: $this->searchQuery,
        );
    }

    public function toggleExpand(int $journalId): void
    {
        $this->expandedJournalId = $this->expandedJournalId === $journalId ? null : $journalId;
    }

    public function addVoucherLine(): void
    {
        $defaultCode = $this->activeTab === 'receipt' ? '4060' : '5210';
        $this->voucherLines[] = [
            'account_code' => $defaultCode,
            'amount_rupees' => '',
            'narration' => '',
        ];
    }

    public function removeVoucherLine(int $idx): void
    {
        if (count($this->voucherLines) <= 1) {
            return;
        }
        unset($this->voucherLines[$idx]);
        $this->voucherLines = array_values($this->voucherLines);
    }

    public function addJournalLine(): void
    {
        $this->journalLines[] = [
            'account_code' => '5030',
            'debit_rupees' => '',
            'credit_rupees' => '',
            'narration' => '',
        ];
    }

    public function removeJournalLine(int $idx): void
    {
        if (count($this->journalLines) <= 2) {
            return;
        }
        unset($this->journalLines[$idx]);
        $this->journalLines = array_values($this->journalLines);
    }

    public function submitReceiptOrPayment(string $type): void
    {
        abort_unless($this->canManageDaybook(), 403);

        $this->validate([
            'voucherDate' => 'required|date',
            'paymentMode' => 'required|in:cash,bank,upi,cheque',
            'narration' => 'required|string|max:240',
        ]);

        try {
            $lines = [];
            foreach ($this->voucherLines as $line) {
                $amtPaise = (int) round(((float) ($line['amount_rupees'] ?? 0)) * 100);
                if ($amtPaise > 0) {
                    $lines[] = [
                        'account_code' => (string) ($line['account_code'] ?? '4060'),
                        'amount_paise' => $amtPaise,
                        'narration' => (string) ($line['narration'] ?? ''),
                    ];
                }
            }

            $payload = [
                'business_date' => $this->voucherDate,
                'payment_mode' => $this->paymentMode,
                'bank_account_id' => $this->bankAccountId,
                'party_name' => $this->partyName,
                'reference_number' => $this->referenceNumber,
                'narration' => $this->narration,
                'notes' => $this->notes,
                'lines' => $lines,
            ];

            $service = app(AccountingDaybookService::class);
            $voucher = $type === 'receipt'
                ? $service->postReceiptVoucher($payload, auth()->user())
                : $service->postPaymentVoucher($payload, auth()->user());

            Notification::make()
                ->title("{$voucher->typeLabel()} Posted")
                ->body("Posted {$voucher->voucher_number} (₹" . number_format($voucher->total_amount_paise / 100, 2) . ") cleanly to ledger.")
                ->success()
                ->send();

            $this->resetCommonVoucherInputs();
            $this->resetVoucherLines($type === 'receipt' ? '4060' : '5210');
            $this->activeTab = 'daybook';
            $this->refreshDaybook();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Could Not Post Voucher')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function submitContraVoucher(): void
    {
        abort_unless($this->canManageDaybook(), 403);

        $this->validate([
            'voucherDate' => 'required|date',
            'contraDirection' => 'required|in:cash_to_bank,bank_to_cash,bank_to_bank',
            'contraAmountRupees' => 'required|numeric|min:0.01',
        ]);

        try {
            $voucher = app(AccountingDaybookService::class)->postContraVoucher([
                'business_date' => $this->voucherDate,
                'direction' => $this->contraDirection,
                'bank_account_id' => $this->contraFromBankId,
                'contra_bank_account_id' => $this->contraToBankId,
                'amount_paise' => (int) round($this->contraAmountRupees * 100),
                'reference_number' => $this->contraReference,
                'narration' => $this->contraNarration,
            ], auth()->user());

            Notification::make()
                ->title('Contra Voucher Posted')
                ->body("Posted {$voucher->voucher_number} (₹" . number_format($voucher->total_amount_paise / 100, 2) . ").")
                ->success()
                ->send();

            $this->contraAmountRupees = 0;
            $this->contraReference = '';
            $this->contraNarration = '';
            $this->activeTab = 'daybook';
            $this->refreshDaybook();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Contra Voucher Failed')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function submitJournalVoucher(): void
    {
        abort_unless($this->canManageDaybook(), 403);

        $this->validate([
            'voucherDate' => 'required|date',
            'narration' => 'required|string|max:240',
        ]);

        try {
            $lines = [];
            foreach ($this->journalLines as $line) {
                $dr = (int) round(((float) ($line['debit_rupees'] ?? 0)) * 100);
                $cr = (int) round(((float) ($line['credit_rupees'] ?? 0)) * 100);
                if ($dr > 0 || $cr > 0) {
                    $lines[] = [
                        'account_code' => (string) ($line['account_code'] ?? ''),
                        'debit_paise' => $dr,
                        'credit_paise' => $cr,
                        'narration' => (string) ($line['narration'] ?? ''),
                    ];
                }
            }

            $voucher = app(AccountingDaybookService::class)->postJournalVoucher([
                'business_date' => $this->voucherDate,
                'party_name' => $this->partyName,
                'reference_number' => $this->referenceNumber,
                'narration' => $this->narration,
                'notes' => $this->notes,
                'lines' => $lines,
            ], auth()->user());

            Notification::make()
                ->title('Journal Voucher Posted')
                ->body("Posted {$voucher->voucher_number} cleanly.")
                ->success()
                ->send();

            $this->resetCommonVoucherInputs();
            $this->resetJournalLines();
            $this->activeTab = 'daybook';
            $this->refreshDaybook();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Journal Voucher Rejected')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function openReverseModal(int $journalId, ?int $voucherId, string $label): void
    {
        abort_unless($this->canReverseEntries(), 403);

        $this->reversingJournalId = $journalId;
        $this->reversingVoucherId = $voucherId;
        $this->reversingLabel = $label;
        $this->reversalDate = now()->toDateString();
        $this->reversalReason = '';
        $this->showReverseModal = true;
    }

    public function confirmReversal(bool $reenterAfter = false): void
    {
        abort_unless($this->canReverseEntries(), 403);

        $this->validate([
            'reversalDate' => 'required|date',
            'reversalReason' => 'required|string|max:240',
        ]);

        try {
            $service = app(AccountingDaybookService::class);
            $origVoucher = $this->reversingVoucherId ? AccountingVoucher::with('journalHeader.lines.account')->find($this->reversingVoucherId) : null;

            if ($origVoucher) {
                $res = $service->reverseVoucher($origVoucher, $this->reversalReason, $this->reversalDate, auth()->user());
                $revNum = $res['reversal_voucher']->voucher_number;
            } else {
                $journal = JournalHeader::findOrFail($this->reversingJournalId);
                $revJournal = $service->reverseStandaloneJournal($journal, $this->reversalReason, $this->reversalDate, auth()->user());
                $revNum = $revJournal->journal_number;
            }

            $this->showReverseModal = false;
            $this->refreshDaybook();

            if ($reenterAfter && $origVoucher) {
                $this->prefillFromMistakenVoucher($origVoucher);
                Notification::make()
                    ->title("Reversed via {$revNum} — Form Pre-Filled")
                    ->body('Edit the corrected figures below and post the clean replacement voucher.')
                    ->warning()
                    ->send();
                return;
            }

            Notification::make()
                ->title('Entry Reversed Safely')
                ->body("Linked reversal {$revNum} posted to ledger. Original history preserved.")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Reversal Blocked')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function openPrintVoucher(int $journalId): void
    {
        $jh = JournalHeader::with(['lines.account', 'creator'])->findOrFail($journalId);
        $voucher = AccountingVoucher::where('journal_header_id', $jh->id)->first();

        $this->printVoucherData = [
            'title' => $voucher ? $voucher->typeLabel() : 'General Ledger Journal Voucher',
            'number' => $voucher?->voucher_number ?? $jh->journal_number,
            'journal_number' => $jh->journal_number,
            'date' => $jh->business_date->format('d M Y'),
            'party' => $voucher?->party_name,
            'mode' => $voucher?->payment_mode ? strtoupper($voucher->payment_mode) : null,
            'reference' => $voucher?->reference_number,
            'narration' => $jh->description,
            'posted_by' => $jh->creator?->name ?? 'System',
            'total_rupees' => number_format($jh->totalDebits() / 100, 2),
            'lines' => $jh->lines->map(fn ($l) => [
                'code' => $l->account?->code,
                'name' => $l->account?->name,
                'debit' => $l->debit_paise > 0 ? number_format($l->debit_paise / 100, 2) : '—',
                'credit' => $l->credit_paise > 0 ? number_format($l->credit_paise / 100, 2) : '—',
            ])->all(),
        ];

        $this->showPrintModal = true;
    }

    protected function prefillFromMistakenVoucher(AccountingVoucher $voucher): void
    {
        $this->voucherDate = $voucher->business_date->toDateString();
        $this->partyName = (string) ($voucher->party_name ?? '');
        $this->paymentMode = $voucher->payment_mode ?: 'cash';
        $this->bankAccountId = $voucher->bank_account_id;
        $this->referenceNumber = (string) ($voucher->reference_number ?? '');
        $this->narration = preg_replace('/^REVERSAL of [^:]+:\s*/', '', (string) $voucher->narration);

        if ($voucher->voucher_type === 'contra') {
            $this->activeTab = 'contra';
            $this->contraDirection = in_array($voucher->party_name, ['cash_to_bank', 'bank_to_cash', 'bank_to_bank'], true)
                ? $voucher->party_name
                : 'cash_to_bank';
            $this->contraFromBankId = $voucher->bank_account_id;
            $this->contraToBankId = $voucher->contra_bank_account_id;
            $this->contraAmountRupees = round($voucher->total_amount_paise / 100, 2);
            $this->contraReference = (string) ($voucher->reference_number ?? '');
            $this->contraNarration = (string) $voucher->narration;
            return;
        }

        if ($voucher->voucher_type === 'journal') {
            $this->activeTab = 'journal';
            $this->journalLines = collect($voucher->line_items ?? [])->map(fn ($l) => [
                'account_code' => $l['account_code'] ?? '5030',
                'debit_rupees' => ! empty($l['debit_paise']) ? round($l['debit_paise'] / 100, 2) : '',
                'credit_rupees' => ! empty($l['credit_paise']) ? round($l['credit_paise'] / 100, 2) : '',
                'narration' => $l['narration'] ?? '',
            ])->values()->all();
            return;
        }

        $this->activeTab = $voucher->voucher_type === 'receipt' ? 'receipt' : 'payment';
        $counterSideKey = $voucher->voucher_type === 'receipt' ? 'credit_paise' : 'debit_paise';
        $mapped = collect($voucher->line_items ?? [])
            ->filter(fn ($l) => ! empty($l[$counterSideKey]))
            ->map(fn ($l) => [
                'account_code' => $l['account_code'] ?? '4060',
                'amount_rupees' => round($l[$counterSideKey] / 100, 2),
                'narration' => $l['narration'] ?? '',
            ])
            ->values()
            ->all();

        $this->voucherLines = ! empty($mapped) ? $mapped : [['account_code' => '4060', 'amount_rupees' => '', 'narration' => '']];
    }

    protected function resetCommonVoucherInputs(): void
    {
        $this->partyName = '';
        $this->referenceNumber = '';
        $this->narration = '';
        $this->notes = '';
    }

    protected function resetVoucherLines(string $defaultCode): void
    {
        $this->voucherLines = [[
            'account_code' => $defaultCode,
            'amount_rupees' => '',
            'narration' => '',
        ]];
    }

    protected function resetJournalLines(): void
    {
        $this->journalLines = [
            ['account_code' => '5030', 'debit_rupees' => '', 'credit_rupees' => '', 'narration' => ''],
            ['account_code' => '1010', 'debit_rupees' => '', 'credit_rupees' => '', 'narration' => ''],
        ];
    }
}
