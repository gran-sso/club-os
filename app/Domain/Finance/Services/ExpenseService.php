<?php

namespace App\Domain\Finance\Services;

use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Models\ShiftCashMovement;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\BankAccount;
use App\Domain\Finance\Models\Expense;
use App\Domain\Shared\Enums\AccountType;
use App\Domain\Shared\Exceptions\ShiftNotOpenException;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Shared\Services\AuditLogService;
use App\Domain\Tariff\Models\Department;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ExpenseService
{
    public function __construct(
        protected JournalService $journalService,
        protected PeriodClosingService $periodClosingService
    ) {}

    /**
     * Record and approve an operating expense with balanced journal posting.
     */
    public function recordExpense(array $data, ?User $user = null): Expense
    {
        $amountPaise = (int) $data['amount_paise'];
        if ($amountPaise <= 0) {
            throw new InvalidArgumentException("Expense amount must be greater than zero.");
        }

        $expenseDate = Carbon::parse($data['expense_date'] ?? now());

        // Enforce period lock (R04)
        $this->periodClosingService->assertDateNotClosed($expenseDate);

        return DB::transaction(function () use ($data, $amountPaise, $expenseDate, $user) {
            return $this->createExpenseWithJournal($data, $amountPaise, $expenseDate, $user);
        });
    }

    /**
     * Atomically record a petty-cash expense paid out of an active counter shift drawer.
     * Enforces authorization, shift ownership/open status, period lock, idempotency,
     * available drawer cash, double-entry GL posting (5xxx / 1010), and 1:1 shift movement.
     */
    public function recordCounterPettyCashExpense(
        Shift $shift,
        array $data,
        User $user,
        ?string $idempotencyKey = null
    ): Expense {
        if (! $user->hasAnyClubPermission(['pos.petty_cash', 'expenses.manage'])) {
            throw new UnauthorizedActionException('Access denied. Recording counter petty-cash expenses requires Counter Petty-Cash or Expense Management permission.');
        }

        $payee = trim((string) ($data['payee'] ?? ''));
        if ($payee === '') {
            throw new InvalidArgumentException('Payee / vendor name is required for petty-cash expenses.');
        }

        $amountPaise = (int) ($data['amount_paise'] ?? 0);
        if ($amountPaise <= 0) {
            throw new InvalidArgumentException('Expense amount must be greater than zero.');
        }

        $idempotencyKey = filled($idempotencyKey) ? trim((string) $idempotencyKey) : null;

        return DB::transaction(function () use ($shift, $data, $payee, $amountPaise, $user, $idempotencyKey) {
            if ($idempotencyKey !== null) {
                $existing = Expense::with(['account', 'department', 'cashMovement', 'shift'])
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    if (
                        (int) $existing->shift_id !== (int) $shift->id
                        || (int) $existing->amount_paise !== $amountPaise
                        || $existing->payee !== $payee
                    ) {
                        throw new InvalidArgumentException('Idempotency key conflict: petty-cash payload does not match original submission.');
                    }

                    return $existing;
                }
            }

            $lockedShift = Shift::with('counter')->lockForUpdate()->findOrFail($shift->id);

            if (! $lockedShift->isOpen()) {
                throw new ShiftNotOpenException("Cannot record petty-cash expense on closed shift #{$lockedShift->shift_number}.");
            }

            if ((int) $lockedShift->user_id !== (int) $user->id && ! $user->hasClubPermission('shifts.manage')) {
                throw new UnauthorizedActionException("You may only record petty-cash expenses on your own active counter shift.");
            }

            $expenseDate = $lockedShift->business_date
                ? Carbon::parse($lockedShift->business_date)
                : now();

            // Enforce accounting period lock (R04)
            $this->periodClosingService->assertDateNotClosed($expenseDate);

            // Prevent negative cash drawer balance under shift lock
            $availableDrawerPaise = $lockedShift->calculateExpectedCashPaise();
            if ($amountPaise > $availableDrawerPaise) {
                throw new InvalidArgumentException(
                    'Insufficient cash in till drawer. Available expected cash is ₹'
                    . number_format($availableDrawerPaise / 100, 2)
                    . ', requested payout is ₹'
                    . number_format($amountPaise / 100, 2) . '.'
                );
            }

            $expense = $this->createExpenseWithJournal(
                data: [
                    'account_id' => $data['account_id'] ?? null,
                    'department_id' => $data['department_id'] ?? $lockedShift->counter?->department_id,
                    'department_code' => $data['department_code'] ?? $lockedShift->counter?->department?->code,
                    'shift_id' => $lockedShift->id,
                    'payee' => $payee,
                    'document_reference' => filled($data['document_reference'] ?? null) ? trim((string) $data['document_reference']) : null,
                    'idempotency_key' => $idempotencyKey,
                    'payment_method' => 'cash',
                    'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                ],
                amountPaise: $amountPaise,
                expenseDate: $expenseDate,
                user: $user,
                requireExpenseTypeAccount: true,
            );

            $movementNotes = "[{$expense->expense_number}] {$payee}"
                . (filled($expense->notes) ? " — {$expense->notes}" : '');

            ShiftCashMovement::create([
                'shift_id' => $lockedShift->id,
                'expense_id' => $expense->id,
                'type' => 'petty_cash_out',
                'amount_paise' => $amountPaise,
                'notes' => Str::limit($movementNotes, 250),
                'created_by_user_id' => $user->id,
            ]);

            app(AuditLogService::class)->log(
                category: 'shifts',
                action: 'shift.petty_cash_expense',
                description: "Counter petty-cash expense {$expense->expense_number} of ₹"
                    . number_format($amountPaise / 100, 2)
                    . " paid to {$payee} from Shift #{$lockedShift->shift_number}",
                auditable: $expense,
                newValues: [
                    'shift_id' => $lockedShift->id,
                    'shift_number' => $lockedShift->shift_number,
                    'amount_paise' => $amountPaise,
                    'account_code' => $expense->account?->code,
                ]
            );

            return $expense->fresh(['account', 'department', 'cashMovement', 'shift']);
        });
    }

    /**
     * Persist Expense, post balanced GL journal, and record Bank disbursement when applicable.
     */
    protected function createExpenseWithJournal(
        array $data,
        int $amountPaise,
        Carbon $expenseDate,
        ?User $user,
        bool $requireExpenseTypeAccount = false
    ): Expense {
        $department = null;
        if (! empty($data['department_id'])) {
            $department = Department::find($data['department_id']);
        } elseif (! empty($data['department_code'])) {
            $department = Department::where('code', $data['department_code'])->first();
        }

        $expenseAccountId = $data['account_id'] ?? null;
        if (! $expenseAccountId) {
            $expenseAccount = Account::where('code', '5030')->firstOrFail();
        } else {
            $expenseAccount = Account::findOrFail($expenseAccountId);
            if ($requireExpenseTypeAccount) {
                $typeVal = $expenseAccount->type instanceof AccountType
                    ? $expenseAccount->type->value
                    : (string) $expenseAccount->type;
                if ($typeVal !== AccountType::EXPENSE->value || ! $expenseAccount->is_active) {
                    throw new InvalidArgumentException('Selected ledger head must be an active Expense account.');
                }
            }
        }

        $paymentMethod = $data['payment_method'] ?? 'bank_transfer';
        $bankAccountId = $data['bank_account_id'] ?? null;
        $bankAccount = $bankAccountId ? BankAccount::find($bankAccountId) : null;

        if ($bankAccount && in_array($paymentMethod, ['bank_transfer', 'cheque'], true)) {
            $paymentAccountCode = $bankAccount->glAccount?->code ?? '1020';
        } else {
            $paymentAccountCode = ($paymentMethod === 'cash') ? '1010' : '1020';
        }
        $paymentAccount = Account::where('code', $paymentAccountCode)->first()
            ?? Account::where('code', '1020')->firstOrFail();

        $expenseNumber = 'EXP-' . $expenseDate->format('Ymd') . '-' . strtoupper(Str::random(6));

        $expense = Expense::create([
            'expense_number' => $expenseNumber,
            'department_id' => $department?->id,
            'shift_id' => $data['shift_id'] ?? null,
            'account_id' => $expenseAccount->id,
            'bank_account_id' => $bankAccount?->id,
            'payee' => $data['payee'],
            'document_reference' => $data['document_reference'] ?? null,
            'idempotency_key' => $data['idempotency_key'] ?? null,
            'amount_paise' => $amountPaise,
            'payment_method' => $paymentMethod,
            'status' => 'paid',
            'expense_date' => $expenseDate->toDateString(),
            'approved_by_user_id' => $user?->id,
            'journal_header_id' => null,
            'notes' => $data['notes'] ?? null,
            'created_by_user_id' => $user?->id,
        ]);

        $lines = [
            [
                'account_code' => $expenseAccount->code,
                'debit_paise' => $amountPaise,
                'credit_paise' => 0,
                'department_code' => $department?->code,
                'narration' => "Expense: {$data['payee']} - " . ($data['notes'] ?? 'Operational disbursement'),
            ],
            [
                'account_code' => $paymentAccount->code,
                'debit_paise' => 0,
                'credit_paise' => $amountPaise,
                'department_code' => $department?->code,
                'narration' => "Disbursement via {$paymentMethod} to {$data['payee']}",
            ],
        ];

        $journal = $this->journalService->post(
            'Expense',
            $expense->id,
            "Operating Expense: {$data['payee']} [{$expenseNumber}]",
            $lines,
            $expenseDate,
            $user?->id
        );

        $expense->update(['journal_header_id' => $journal->id]);

        if ($bankAccount && in_array($paymentMethod, ['bank_transfer', 'cheque'], true)) {
            app(BankingService::class)->recordDisbursement(
                bankAccount: $bankAccount,
                amountPaise: $amountPaise,
                type: 'expense_payout',
                description: "Operating Expense: {$data['payee']} [{$expenseNumber}]",
                businessDate: $expenseDate->toDateString(),
                referenceNumber: $data['document_reference'] ?? null,
                journalHeaderId: $journal->id,
                userId: $user?->id
            );
        }

        return $expense;
    }
}
