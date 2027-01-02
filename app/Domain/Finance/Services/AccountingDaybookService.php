<?php

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\AccountingVoucher;
use App\Domain\Finance\Models\BankAccount;
use App\Domain\Finance\Models\BankTransaction;
use App\Domain\Finance\Models\JournalHeader;
use App\Domain\Finance\Models\JournalReversal;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Shared\Services\AuditLogService;
use App\Domain\Shared\Services\BusinessDateService;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AccountingDaybookService
{
    public function __construct(
        protected JournalService $journalService,
        protected PeriodClosingService $periodClosingService,
        protected BusinessDateService $businessDateService,
        protected AuditLogService $auditLogService
    ) {}

    /**
     * Post a non-POS Receipt Voucher (Dr Cash 1010 / Bank Account -> Cr Revenue/Liability/Asset lines).
     *
     * @param array{
     *   business_date?: string,
     *   payment_mode?: string,
     *   bank_account_id?: int|null,
     *   party_name?: string|null,
     *   reference_number?: string|null,
     *   narration: string,
     *   notes?: string|null,
     *   lines: array<int, array{account_code: string, amount_paise: int, narration?: string, department_code?: string}>
     * } $data
     */
    public function postReceiptVoucher(array $data, ?User $actor = null): AccountingVoucher
    {
        $this->authorize($actor, ['daybook.manage', 'journals.manage']);

        $dateStr = $data['business_date'] ?? $this->businessDateService->getBusinessDate();
        $this->periodClosingService->assertDateNotClosed($dateStr);

        $narration = trim((string) ($data['narration'] ?? ''));
        if ($narration === '') {
            throw new InvalidArgumentException('Voucher narration is required.');
        }

        $paymentMode = $data['payment_mode'] ?? 'cash';
        $bankAccountId = ! empty($data['bank_account_id']) ? (int) $data['bank_account_id'] : null;

        return DB::transaction(function () use ($data, $dateStr, $narration, $paymentMode, $bankAccountId, $actor) {
            [$debitAccountCode, $bankAccount] = $this->resolveFundingSide($paymentMode, $bankAccountId);

            $creditLines = [];
            $totalPaise = 0;
            foreach ($data['lines'] ?? [] as $line) {
                $amt = (int) ($line['amount_paise'] ?? 0);
                if ($amt <= 0) {
                    continue;
                }
                $acct = Account::where('code', $line['account_code'])->firstOrFail();
                $totalPaise += $amt;
                $creditLines[] = [
                    'account_code' => $acct->code,
                    'credit_paise' => $amt,
                    'narration' => trim((string) ($line['narration'] ?? '')) ?: $narration,
                    'department_code' => $line['department_code'] ?? null,
                ];
            }

            if ($totalPaise <= 0 || empty($creditLines)) {
                throw new InvalidArgumentException('Receipt voucher requires at least one positive credit line.');
            }

            $journalLines = array_merge([
                [
                    'account_code' => $debitAccountCode,
                    'debit_paise' => $totalPaise,
                    'narration' => $bankAccount
                        ? "Receipt deposited into {$bankAccount->account_name}"
                        : "Cash receipt in hand ({$narration})",
                ],
            ], $creditLines);

            $voucher = $this->createVoucherRecord(
                voucherType: 'receipt',
                dateStr: $dateStr,
                partyName: $data['party_name'] ?? null,
                paymentMode: $paymentMode,
                referenceNumber: $data['reference_number'] ?? null,
                bankAccountId: $bankAccount?->id,
                contraBankAccountId: null,
                primaryAccountCode: $debitAccountCode,
                totalAmountPaise: $totalPaise,
                narration: $narration,
                notes: $data['notes'] ?? null,
                lineItems: $journalLines,
                actor: $actor
            );

            $journal = $this->journalService->post(
                sourceType: 'voucher_receipt',
                sourceId: $voucher->id,
                description: "{$voucher->voucher_number}: {$narration}",
                lines: $journalLines,
                businessDate: Carbon::parse($dateStr),
                userId: $actor?->id
            );

            DB::table('accounting_vouchers')->where('id', $voucher->id)->update(['journal_header_id' => $journal->id]);

            if ($bankAccount) {
                $lockedBank = BankAccount::lockForUpdate()->findOrFail($bankAccount->id);
                $lockedBank->increment('current_balance_paise', $totalPaise);
                $this->recordBankTransaction(
                    type: 'cash_deposit',
                    bankAccountId: $lockedBank->id,
                    transferToId: null,
                    amountPaise: $totalPaise,
                    dateStr: $dateStr,
                    referenceNumber: $data['reference_number'] ?? $voucher->voucher_number,
                    description: "{$voucher->voucher_number}: {$narration}",
                    journalHeaderId: $journal->id,
                    userId: $actor?->id
                );
            }

            $this->auditLogService->log('finance', 'daybook.receipt_posted', "Posted Receipt Voucher {$voucher->voucher_number} for ₹" . number_format($totalPaise / 100, 2), $voucher, user: $actor);

            return $voucher->fresh(['journalHeader.lines.account', 'bankAccount']);
        });
    }

    /**
     * Post a Payment Voucher (Dr Expense/Liability/Asset lines -> Cr Cash 1010 / Bank Account).
     */
    public function postPaymentVoucher(array $data, ?User $actor = null): AccountingVoucher
    {
        $this->authorize($actor, ['daybook.manage', 'journals.manage']);

        $dateStr = $data['business_date'] ?? $this->businessDateService->getBusinessDate();
        $this->periodClosingService->assertDateNotClosed($dateStr);

        $narration = trim((string) ($data['narration'] ?? ''));
        if ($narration === '') {
            throw new InvalidArgumentException('Voucher narration is required.');
        }

        $paymentMode = $data['payment_mode'] ?? 'cash';
        $bankAccountId = ! empty($data['bank_account_id']) ? (int) $data['bank_account_id'] : null;

        return DB::transaction(function () use ($data, $dateStr, $narration, $paymentMode, $bankAccountId, $actor) {
            [$creditAccountCode, $bankAccount] = $this->resolveFundingSide($paymentMode, $bankAccountId);

            $debitLines = [];
            $totalPaise = 0;
            foreach ($data['lines'] ?? [] as $line) {
                $amt = (int) ($line['amount_paise'] ?? 0);
                if ($amt <= 0) {
                    continue;
                }
                $acct = Account::where('code', $line['account_code'])->firstOrFail();
                $totalPaise += $amt;
                $debitLines[] = [
                    'account_code' => $acct->code,
                    'debit_paise' => $amt,
                    'narration' => trim((string) ($line['narration'] ?? '')) ?: $narration,
                    'department_code' => $line['department_code'] ?? null,
                ];
            }

            if ($totalPaise <= 0 || empty($debitLines)) {
                throw new InvalidArgumentException('Payment voucher requires at least one positive debit line.');
            }

            if ($bankAccount) {
                $lockedBank = BankAccount::lockForUpdate()->findOrFail($bankAccount->id);
                if ($lockedBank->current_balance_paise < $totalPaise) {
                    throw new InvalidArgumentException(sprintf(
                        'Insufficient balance in %s (Available: ₹%.2f, Required: ₹%.2f).',
                        $lockedBank->account_name,
                        $lockedBank->current_balance_paise / 100,
                        $totalPaise / 100
                    ));
                }
            }

            $journalLines = array_merge($debitLines, [
                [
                    'account_code' => $creditAccountCode,
                    'credit_paise' => $totalPaise,
                    'narration' => $bankAccount
                        ? "Paid via {$bankAccount->account_name}"
                        : "Cash paid from hand ({$narration})",
                ],
            ]);

            $voucher = $this->createVoucherRecord(
                voucherType: 'payment',
                dateStr: $dateStr,
                partyName: $data['party_name'] ?? null,
                paymentMode: $paymentMode,
                referenceNumber: $data['reference_number'] ?? null,
                bankAccountId: $bankAccount?->id,
                contraBankAccountId: null,
                primaryAccountCode: $creditAccountCode,
                totalAmountPaise: $totalPaise,
                narration: $narration,
                notes: $data['notes'] ?? null,
                lineItems: $journalLines,
                actor: $actor
            );

            $journal = $this->journalService->post(
                sourceType: 'voucher_payment',
                sourceId: $voucher->id,
                description: "{$voucher->voucher_number}: {$narration}",
                lines: $journalLines,
                businessDate: Carbon::parse($dateStr),
                userId: $actor?->id
            );

            DB::table('accounting_vouchers')->where('id', $voucher->id)->update(['journal_header_id' => $journal->id]);

            if ($bankAccount) {
                $lockedBank = BankAccount::lockForUpdate()->findOrFail($bankAccount->id);
                $lockedBank->decrement('current_balance_paise', $totalPaise);
                $this->recordBankTransaction(
                    type: 'expense_payout',
                    bankAccountId: $lockedBank->id,
                    transferToId: null,
                    amountPaise: $totalPaise,
                    dateStr: $dateStr,
                    referenceNumber: $data['reference_number'] ?? $voucher->voucher_number,
                    description: "{$voucher->voucher_number}: {$narration}",
                    journalHeaderId: $journal->id,
                    userId: $actor?->id
                );
            }

            $this->auditLogService->log('finance', 'daybook.payment_posted', "Posted Payment Voucher {$voucher->voucher_number} for ₹" . number_format($totalPaise / 100, 2), $voucher, user: $actor);

            return $voucher->fresh(['journalHeader.lines.account', 'bankAccount']);
        });
    }

    /**
     * Post a Contra Voucher (cash_to_bank, bank_to_cash, bank_to_bank).
     */
    public function postContraVoucher(array $data, ?User $actor = null): AccountingVoucher
    {
        $this->authorize($actor, ['daybook.manage', 'journals.manage']);

        $dateStr = $data['business_date'] ?? $this->businessDateService->getBusinessDate();
        $this->periodClosingService->assertDateNotClosed($dateStr);

        $direction = $data['direction'] ?? 'cash_to_bank';
        $amountPaise = (int) ($data['amount_paise'] ?? 0);
        if ($amountPaise <= 0) {
            throw new InvalidArgumentException('Contra transfer amount must be greater than zero.');
        }

        $narration = trim((string) ($data['narration'] ?? ''));

        return DB::transaction(function () use ($data, $dateStr, $direction, $amountPaise, $narration, $actor) {
            $sourceBankId = ! empty($data['bank_account_id']) ? (int) $data['bank_account_id'] : null;
            $destBankId = ! empty($data['contra_bank_account_id']) ? (int) $data['contra_bank_account_id'] : null;

            $debitCode = '1020';
            $creditCode = '1010';
            $primaryBank = null;
            $contraBank = null;

            if ($direction === 'cash_to_bank') {
                $primaryBank = BankAccount::lockForUpdate()->findOrFail($sourceBankId);
                $debitCode = $primaryBank->glAccount?->code ?? '1020';
                $creditCode = '1010';
                $narrationText = $narration ?: "Cash deposited to {$primaryBank->account_name}";
            } elseif ($direction === 'bank_to_cash') {
                $primaryBank = BankAccount::lockForUpdate()->findOrFail($sourceBankId);
                if ($primaryBank->current_balance_paise < $amountPaise) {
                    throw new InvalidArgumentException("Insufficient balance in {$primaryBank->account_name} for cash withdrawal.");
                }
                $debitCode = '1010';
                $creditCode = $primaryBank->glAccount?->code ?? '1020';
                $narrationText = $narration ?: "Cash withdrawn from {$primaryBank->account_name}";
            } elseif ($direction === 'bank_to_bank') {
                if (! $sourceBankId || ! $destBankId || $sourceBankId === $destBankId) {
                    throw new InvalidArgumentException('Select two distinct bank accounts for inter-bank contra transfer.');
                }
                $first = min($sourceBankId, $destBankId);
                $second = max($sourceBankId, $destBankId);
                BankAccount::lockForUpdate()->find($first);
                BankAccount::lockForUpdate()->find($second);

                $primaryBank = BankAccount::findOrFail($sourceBankId);
                $contraBank = BankAccount::findOrFail($destBankId);
                if ($primaryBank->current_balance_paise < $amountPaise) {
                    throw new InvalidArgumentException("Insufficient balance in {$primaryBank->account_name} for transfer.");
                }
                $debitCode = $contraBank->glAccount?->code ?? '1020';
                $creditCode = $primaryBank->glAccount?->code ?? '1020';
                $narrationText = $narration ?: "Inter-bank transfer: {$primaryBank->account_name} -> {$contraBank->account_name}";
            } else {
                throw new InvalidArgumentException("Unsupported contra direction: {$direction}");
            }

            $journalLines = [
                ['account_code' => $debitCode, 'debit_paise' => $amountPaise, 'narration' => $narrationText],
                ['account_code' => $creditCode, 'credit_paise' => $amountPaise, 'narration' => $narrationText],
            ];

            $voucher = $this->createVoucherRecord(
                voucherType: 'contra',
                dateStr: $dateStr,
                partyName: $direction,
                paymentMode: $direction === 'bank_to_bank' ? 'bank' : 'internal',
                referenceNumber: $data['reference_number'] ?? null,
                bankAccountId: $primaryBank?->id,
                contraBankAccountId: $contraBank?->id,
                primaryAccountCode: $debitCode,
                totalAmountPaise: $amountPaise,
                narration: $narrationText,
                notes: $data['notes'] ?? null,
                lineItems: $journalLines,
                actor: $actor
            );

            $journal = $this->journalService->post(
                sourceType: 'voucher_contra',
                sourceId: $voucher->id,
                description: "{$voucher->voucher_number}: {$narrationText}",
                lines: $journalLines,
                businessDate: Carbon::parse($dateStr),
                userId: $actor?->id
            );

            DB::table('accounting_vouchers')->where('id', $voucher->id)->update(['journal_header_id' => $journal->id]);

            if ($direction === 'cash_to_bank' && $primaryBank) {
                $primaryBank->increment('current_balance_paise', $amountPaise);
                $this->recordBankTransaction('cash_deposit', $primaryBank->id, null, $amountPaise, $dateStr, $data['reference_number'] ?? $voucher->voucher_number, $narrationText, $journal->id, $actor?->id);
            } elseif ($direction === 'bank_to_cash' && $primaryBank) {
                $primaryBank->decrement('current_balance_paise', $amountPaise);
                $this->recordBankTransaction('withdrawal', $primaryBank->id, null, $amountPaise, $dateStr, $data['reference_number'] ?? $voucher->voucher_number, $narrationText, $journal->id, $actor?->id);
            } elseif ($direction === 'bank_to_bank' && $primaryBank && $contraBank) {
                $primaryBank->decrement('current_balance_paise', $amountPaise);
                $contraBank->increment('current_balance_paise', $amountPaise);
                $this->recordBankTransaction('inter_bank_transfer', $primaryBank->id, $contraBank->id, $amountPaise, $dateStr, $data['reference_number'] ?? $voucher->voucher_number, $narrationText, $journal->id, $actor?->id);
            }

            $this->auditLogService->log('finance', 'daybook.contra_posted', "Posted Contra Voucher {$voucher->voucher_number} for ₹" . number_format($amountPaise / 100, 2), $voucher, user: $actor);

            return $voucher->fresh(['journalHeader.lines.account', 'bankAccount', 'contraBankAccount']);
        });
    }

    /**
     * Post a multi-line Journal Voucher (Debits === Credits strictly).
     */
    public function postJournalVoucher(array $data, ?User $actor = null): AccountingVoucher
    {
        $this->authorize($actor, ['daybook.manage', 'journals.manage']);

        $dateStr = $data['business_date'] ?? $this->businessDateService->getBusinessDate();
        $this->periodClosingService->assertDateNotClosed($dateStr);

        $narration = trim((string) ($data['narration'] ?? ''));
        if ($narration === '') {
            throw new InvalidArgumentException('Journal voucher narration is required.');
        }

        return DB::transaction(function () use ($data, $dateStr, $narration, $actor) {
            $journalLines = [];
            $totalDebits = 0;
            $totalCredits = 0;

            foreach ($data['lines'] ?? [] as $line) {
                $debit = (int) ($line['debit_paise'] ?? 0);
                $credit = (int) ($line['credit_paise'] ?? 0);
                if ($debit <= 0 && $credit <= 0) {
                    continue;
                }
                if ($debit > 0 && $credit > 0) {
                    throw new InvalidArgumentException('A single journal line cannot carry both debit and credit.');
                }
                $acct = Account::where('code', $line['account_code'])->firstOrFail();
                $totalDebits += $debit;
                $totalCredits += $credit;
                $journalLines[] = [
                    'account_code' => $acct->code,
                    'debit_paise' => $debit,
                    'credit_paise' => $credit,
                    'narration' => trim((string) ($line['narration'] ?? '')) ?: $narration,
                    'department_code' => $line['department_code'] ?? null,
                ];
            }

            if ($totalDebits <= 0 || $totalDebits !== $totalCredits) {
                throw new InvalidArgumentException(sprintf(
                    'Unbalanced journal voucher (Debits ₹%.2f vs Credits ₹%.2f).',
                    $totalDebits / 100,
                    $totalCredits / 100
                ));
            }

            $voucher = $this->createVoucherRecord(
                voucherType: 'journal',
                dateStr: $dateStr,
                partyName: $data['party_name'] ?? null,
                paymentMode: 'internal',
                referenceNumber: $data['reference_number'] ?? null,
                bankAccountId: null,
                contraBankAccountId: null,
                primaryAccountCode: $journalLines[0]['account_code'],
                totalAmountPaise: $totalDebits,
                narration: $narration,
                notes: $data['notes'] ?? null,
                lineItems: $journalLines,
                actor: $actor
            );

            $journal = $this->journalService->post(
                sourceType: 'voucher_journal',
                sourceId: $voucher->id,
                description: "{$voucher->voucher_number}: {$narration}",
                lines: $journalLines,
                businessDate: Carbon::parse($dateStr),
                userId: $actor?->id
            );

            DB::table('accounting_vouchers')->where('id', $voucher->id)->update(['journal_header_id' => $journal->id]);

            $this->auditLogService->log('finance', 'daybook.journal_posted', "Posted Journal Voucher {$voucher->voucher_number} for ₹" . number_format($totalDebits / 100, 2), $voucher, user: $actor);

            return $voucher->fresh(['journalHeader.lines.account']);
        });
    }

    /**
     * Safely reverse a posted AccountingVoucher with a linked contra-sign reversal voucher & journal.
     * Preserves immutable ledger history; enforces open reversal period and prevents double-reversal.
     *
     * @return array{reversed_voucher: AccountingVoucher, reversal_voucher: AccountingVoucher}
     */
    public function reverseVoucher(
        AccountingVoucher $voucher,
        string $reason,
        ?string $reversalDate = null,
        ?User $actor = null
    ): array {
        $this->authorize($actor, ['journals.reverse', 'daybook.manage']);

        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('Reversal reason is mandatory for audit compliance.');
        }

        $dateStr = $reversalDate ?? $this->businessDateService->getBusinessDate();
        $this->periodClosingService->assertDateNotClosed($dateStr);

        return DB::transaction(function () use ($voucher, $reason, $dateStr, $actor) {
            /** @var AccountingVoucher $locked */
            $locked = AccountingVoucher::with(['journalHeader.lines.account', 'bankAccount', 'contraBankAccount'])
                ->where('id', $voucher->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->isReversed() || $locked->reversed_by_voucher_id !== null) {
                throw new InvalidArgumentException("Voucher {$locked->voucher_number} has already been reversed.");
            }
            if ($locked->reversal_of_voucher_id !== null) {
                throw new InvalidArgumentException("Voucher {$locked->voucher_number} is itself a reversal entry and cannot be reversed.");
            }

            $origJournal = $locked->journalHeader;
            if (! $origJournal) {
                throw new InvalidArgumentException("Voucher {$locked->voucher_number} has no posted ledger journal.");
            }

            $mirrorLines = [];
            foreach ($origJournal->lines as $line) {
                $mirrorLines[] = [
                    'account_code' => $line->account->code,
                    'debit_paise' => (int) $line->credit_paise,
                    'credit_paise' => (int) $line->debit_paise,
                    'narration' => "REVERSAL ({$locked->voucher_number}): {$reason}",
                    'department_code' => $line->department_code,
                ];
            }

            $revVoucher = $this->createVoucherRecord(
                voucherType: $locked->voucher_type,
                dateStr: $dateStr,
                partyName: $locked->party_name,
                paymentMode: $locked->payment_mode,
                referenceNumber: "REV-{$locked->voucher_number}",
                bankAccountId: $locked->bank_account_id,
                contraBankAccountId: $locked->contra_bank_account_id,
                primaryAccountCode: $locked->primaryAccount?->code,
                totalAmountPaise: (int) $locked->total_amount_paise,
                narration: "REVERSAL of {$locked->voucher_number}: {$reason}",
                notes: "Original date: {$locked->business_date->toDateString()}",
                lineItems: $mirrorLines,
                actor: $actor,
                reversalOfVoucherId: $locked->id
            );

            $revJournal = $this->journalService->post(
                sourceType: 'voucher_reversal',
                sourceId: $revVoucher->id,
                description: "{$revVoucher->voucher_number} Reversal of {$locked->voucher_number}: {$reason}",
                lines: $mirrorLines,
                businessDate: Carbon::parse($dateStr),
                userId: $actor?->id
            );

            DB::table('accounting_vouchers')->where('id', $revVoucher->id)->update(['journal_header_id' => $revJournal->id]);

            $locked->update([
                'status' => 'reversed',
                'reversed_by_voucher_id' => $revVoucher->id,
                'reversal_reason' => $reason,
                'reversed_by_user_id' => $actor?->id ?? auth()->id(),
                'reversed_at' => now(),
            ]);

            JournalReversal::create([
                'original_journal_header_id' => $origJournal->id,
                'reversal_journal_header_id' => $revJournal->id,
                'reason' => $reason,
                'reversed_by_user_id' => $actor?->id ?? auth()->id(),
                'reversed_at' => now(),
            ]);

            // Reverse any bank account balance impacts cleanly
            $amt = (int) $locked->total_amount_paise;
            if ($locked->voucher_type === 'receipt' && $locked->bank_account_id) {
                $bank = BankAccount::lockForUpdate()->find($locked->bank_account_id);
                if ($bank) {
                    $bank->decrement('current_balance_paise', $amt);
                    $this->recordBankTransaction('adjustment', $bank->id, null, $amt, $dateStr, $revVoucher->voucher_number, "Reversal of Receipt {$locked->voucher_number}: {$reason}", $revJournal->id, $actor?->id);
                }
            } elseif ($locked->voucher_type === 'payment' && $locked->bank_account_id) {
                $bank = BankAccount::lockForUpdate()->find($locked->bank_account_id);
                if ($bank) {
                    $bank->increment('current_balance_paise', $amt);
                    $this->recordBankTransaction('adjustment', $bank->id, null, $amt, $dateStr, $revVoucher->voucher_number, "Reversal of Payment {$locked->voucher_number}: {$reason}", $revJournal->id, $actor?->id);
                }
            } elseif ($locked->voucher_type === 'contra' && $locked->bank_account_id) {
                $bank = BankAccount::lockForUpdate()->find($locked->bank_account_id);
                $contraBank = $locked->contra_bank_account_id ? BankAccount::lockForUpdate()->find($locked->contra_bank_account_id) : null;
                if ($locked->party_name === 'cash_to_bank' && $bank) {
                    $bank->decrement('current_balance_paise', $amt);
                    $this->recordBankTransaction('adjustment', $bank->id, null, $amt, $dateStr, $revVoucher->voucher_number, "Reversal of Contra {$locked->voucher_number}", $revJournal->id, $actor?->id);
                } elseif ($locked->party_name === 'bank_to_cash' && $bank) {
                    $bank->increment('current_balance_paise', $amt);
                    $this->recordBankTransaction('adjustment', $bank->id, null, $amt, $dateStr, $revVoucher->voucher_number, "Reversal of Contra {$locked->voucher_number}", $revJournal->id, $actor?->id);
                } elseif ($locked->party_name === 'bank_to_bank' && $bank && $contraBank) {
                    $bank->increment('current_balance_paise', $amt);
                    $contraBank->decrement('current_balance_paise', $amt);
                    $this->recordBankTransaction('adjustment', $contraBank->id, $bank->id, $amt, $dateStr, $revVoucher->voucher_number, "Reversal of Inter-Bank Contra {$locked->voucher_number}", $revJournal->id, $actor?->id);
                }
            }

            $this->auditLogService->log('finance', 'daybook.voucher_reversed', "Reversed Voucher {$locked->voucher_number} via {$revVoucher->voucher_number}: {$reason}", $locked, user: $actor);

            return [
                'reversed_voucher' => $locked->fresh(),
                'reversal_voucher' => $revVoucher->fresh(['journalHeader.lines.account']),
            ];
        });
    }

    /**
     * Reverse any standalone JournalHeader cleanly via linked contra JournalHeader (never modifying triggers).
     */
    public function reverseStandaloneJournal(
        JournalHeader $journal,
        string $reason,
        ?string $reversalDate = null,
        ?User $actor = null
    ): JournalHeader {
        $this->authorize($actor, ['journals.reverse', 'journals.manage']);

        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('Reversal reason is mandatory.');
        }

        $dateStr = $reversalDate ?? $this->businessDateService->getBusinessDate();
        $this->periodClosingService->assertDateNotClosed($dateStr);

        return DB::transaction(function () use ($journal, $reason, $dateStr, $actor) {
            $locked = JournalHeader::with('lines.account')->where('id', $journal->id)->lockForUpdate()->firstOrFail();

            $linkedVoucher = AccountingVoucher::where('journal_header_id', $locked->id)->first();
            if ($linkedVoucher) {
                return $this->reverseVoucher($linkedVoucher, $reason, $dateStr, $actor)['reversal_voucher']->journalHeader;
            }

            if (JournalReversal::where('original_journal_header_id', $locked->id)->exists()) {
                throw new InvalidArgumentException("Journal {$locked->journal_number} has already been reversed.");
            }
            if ($locked->source_type === 'journal_reversal') {
                throw new InvalidArgumentException("Journal {$locked->journal_number} is already a reversal entry.");
            }

            $mirrorLines = [];
            foreach ($locked->lines as $line) {
                $mirrorLines[] = [
                    'account_code' => $line->account->code,
                    'debit_paise' => (int) $line->credit_paise,
                    'credit_paise' => (int) $line->debit_paise,
                    'narration' => "REVERSAL ({$locked->journal_number}): {$reason}",
                    'department_code' => $line->department_code,
                ];
            }

            $revJournal = $this->journalService->post(
                sourceType: 'journal_reversal',
                sourceId: $locked->id,
                description: "Reversal of {$locked->journal_number}: {$reason}",
                lines: $mirrorLines,
                businessDate: Carbon::parse($dateStr),
                userId: $actor?->id
            );

            JournalReversal::create([
                'original_journal_header_id' => $locked->id,
                'reversal_journal_header_id' => $revJournal->id,
                'reason' => $reason,
                'reversed_by_user_id' => $actor?->id ?? auth()->id(),
                'reversed_at' => now(),
            ]);

            $this->auditLogService->log('finance', 'journals.reversed', "Reversed Journal {$locked->journal_number} via {$revJournal->journal_number}: {$reason}", $revJournal, user: $actor);

            return $revJournal;
        });
    }

    /**
     * Unified chronological Daybook view across all posted JournalHeaders & AccountingVouchers.
     */
    public function getDaybookEntries(
        string $startDate,
        string $endDate,
        ?string $sourceFilter = null,
        ?int $accountId = null,
        ?string $search = null
    ): array {
        $start = Carbon::parse($startDate)->toDateString();
        $end = Carbon::parse($endDate)->toDateString();

        $query = JournalHeader::with(['lines.account', 'creator', 'reversalRecord.reversalJournal', 'reversedFromRecord.originalJournal'])
            ->whereBetween('business_date', [$start, $end]);

        if ($sourceFilter && $sourceFilter !== 'all') {
            if ($sourceFilter === 'vouchers_only') {
                $query->whereIn('source_type', ['voucher_receipt', 'voucher_payment', 'voucher_contra', 'voucher_journal', 'voucher_reversal']);
            } else {
                $query->where('source_type', $sourceFilter);
            }
        }

        if ($accountId) {
            $query->whereHas('lines', fn ($q) => $q->where('account_id', $accountId));
        }

        if ($search && trim($search) !== '') {
            $s = trim($search);
            $query->where(function ($q) use ($s) {
                $q->where('journal_number', 'LIKE', "%{$s}%")
                    ->orWhere('description', 'LIKE', "%{$s}%");
            });
        }

        $headers = $query->orderByDesc('business_date')->orderByDesc('id')->get();
        $vouchersByJournalId = AccountingVoucher::whereIn('journal_header_id', $headers->pluck('id')->all())
            ->with(['bankAccount', 'contraBankAccount', 'reversedByVoucher', 'reversalOfVoucher'])
            ->get()
            ->keyBy('journal_header_id');

        $entries = [];
        $totalDebitsPaise = 0;

        foreach ($headers as $jh) {
            $voucher = $vouchersByJournalId->get($jh->id);
            $amountPaise = (int) $jh->lines->sum('debit_paise');
            $totalDebitsPaise += $amountPaise;

            $entries[] = [
                'journal_id' => $jh->id,
                'journal_number' => $jh->journal_number,
                'business_date' => $jh->business_date->toDateString(),
                'source_type' => $jh->source_type,
                'source_label' => $voucher ? $voucher->typeLabel() : ucfirst(str_replace('_', ' ', $jh->source_type)),
                'voucher_id' => $voucher?->id,
                'voucher_number' => $voucher?->voucher_number,
                'voucher_type' => $voucher?->voucher_type,
                'party_name' => $voucher?->party_name,
                'payment_mode' => $voucher?->payment_mode,
                'reference_number' => $voucher?->reference_number,
                'description' => $jh->description,
                'amount_paise' => $amountPaise,
                'is_reversed' => (bool) ($voucher?->isReversed() || $jh->reversalRecord !== null),
                'reversed_by_number' => $voucher?->reversedByVoucher?->voucher_number ?? $jh->reversalRecord?->reversalJournal?->journal_number,
                'is_reversal_entry' => (bool) ($voucher?->reversal_of_voucher_id !== null || $jh->reversedFromRecord !== null),
                'posted_by' => $jh->creator?->name ?? 'System',
                'can_reverse' => ! ($voucher?->isReversed() || $jh->reversalRecord !== null || $voucher?->reversal_of_voucher_id !== null || $jh->source_type === 'journal_reversal'),
                'lines' => $jh->lines->map(fn ($l) => [
                    'account_code' => $l->account?->code ?? '',
                    'account_name' => $l->account?->name ?? '',
                    'debit_paise' => (int) $l->debit_paise,
                    'credit_paise' => (int) $l->credit_paise,
                    'narration' => $l->narration,
                    'department_code' => $l->department_code,
                ])->all(),
            ];
        }

        return [
            'period' => ['start_date' => $start, 'end_date' => $end],
            'entries' => $entries,
            'summary' => [
                'total_entries' => count($entries),
                'total_volume_paise' => $totalDebitsPaise,
                'vouchers_count' => $vouchersByJournalId->count(),
            ],
        ];
    }

    protected function resolveFundingSide(string $paymentMode, ?int $bankAccountId): array
    {
        if (in_array($paymentMode, ['bank', 'upi', 'cheque', 'bank_transfer'], true)) {
            $bank = $bankAccountId
                ? BankAccount::with('glAccount')->findOrFail($bankAccountId)
                : BankAccount::with('glAccount')->where('is_active', true)->orderByDesc('is_primary')->first();

            if (! $bank) {
                throw new InvalidArgumentException('No active Club Bank Account found for bank/UPI settlement.');
            }

            return [$bank->glAccount?->code ?? '1020', $bank];
        }

        return ['1010', null];
    }

    protected function createVoucherRecord(
        string $voucherType,
        string $dateStr,
        ?string $partyName,
        ?string $paymentMode,
        ?string $referenceNumber,
        ?int $bankAccountId,
        ?int $contraBankAccountId,
        ?string $primaryAccountCode,
        int $totalAmountPaise,
        string $narration,
        ?string $notes,
        array $lineItems,
        ?User $actor,
        ?int $reversalOfVoucherId = null
    ): AccountingVoucher {
        $date = Carbon::parse($dateStr);
        $prefix = match ($voucherType) {
            'receipt' => 'RV',
            'payment' => 'PV',
            'contra' => 'CV',
            default => 'JV',
        };
        $ym = $date->format('Ym');
        $seq = AccountingVoucher::where('voucher_number', 'LIKE', "{$prefix}-{$ym}-%")->count() + 1;
        $voucherNumber = sprintf('%s-%s-%05d', $prefix, $ym, $seq);

        $primaryAcctId = $primaryAccountCode ? Account::where('code', $primaryAccountCode)->value('id') : null;

        return AccountingVoucher::create([
            'voucher_number' => $voucherNumber,
            'voucher_type' => $voucherType,
            'business_date' => $date->toDateString(),
            'party_name' => $partyName ? trim($partyName) : null,
            'payment_mode' => $paymentMode,
            'reference_number' => $referenceNumber ? trim($referenceNumber) : null,
            'bank_account_id' => $bankAccountId,
            'contra_bank_account_id' => $contraBankAccountId,
            'primary_account_id' => $primaryAcctId,
            'total_amount_paise' => $totalAmountPaise,
            'narration' => $narration,
            'notes' => $notes,
            'line_items' => $lineItems,
            'status' => 'posted',
            'reversal_of_voucher_id' => $reversalOfVoucherId,
            'created_by_user_id' => $actor?->id ?? auth()->id(),
        ]);
    }

    protected function recordBankTransaction(
        string $type,
        int $bankAccountId,
        ?int $transferToId,
        int $amountPaise,
        string $dateStr,
        ?string $referenceNumber,
        string $description,
        int $journalHeaderId,
        ?int $userId
    ): BankTransaction {
        $ym = Carbon::parse($dateStr)->format('Ym');
        $seq = BankTransaction::where('transaction_number', 'LIKE', "DBK-{$ym}-%")->count() + 1;

        return BankTransaction::create([
            'transaction_number' => sprintf('DBK-%s-%05d', $ym, $seq),
            'type' => $type,
            'bank_account_id' => $bankAccountId,
            'transfer_to_bank_account_id' => $transferToId,
            'amount_paise' => $amountPaise,
            'business_date' => $dateStr,
            'reference_number' => $referenceNumber,
            'description' => mb_strimwidth($description, 0, 250, '...'),
            'journal_header_id' => $journalHeaderId,
            'created_by_user_id' => $userId ?? auth()->id(),
        ]);
    }

    protected function authorize(?User $actor, array $permissions): void
    {
        if ($actor && ! $actor->hasAnyClubPermission($permissions)) {
            throw new UnauthorizedActionException('Insufficient permission to post or reverse accounting daybook entries.');
        }
    }
}
