<?php

namespace App\Domain\Finance\Models;

use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingVoucher extends Model
{
    use HasFactory;

    protected $table = 'accounting_vouchers';

    protected $fillable = [
        'voucher_number',
        'voucher_type',
        'business_date',
        'party_name',
        'payment_mode',
        'reference_number',
        'bank_account_id',
        'contra_bank_account_id',
        'primary_account_id',
        'total_amount_paise',
        'narration',
        'notes',
        'line_items',
        'status',
        'journal_header_id',
        'reversed_by_voucher_id',
        'reversal_of_voucher_id',
        'reversal_reason',
        'reversed_by_user_id',
        'reversed_at',
        'created_by_user_id',
    ];

    protected $casts = [
        'business_date' => 'date',
        'total_amount_paise' => 'integer',
        'line_items' => 'array',
        'reversed_at' => 'datetime',
    ];

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function contraBankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'contra_bank_account_id');
    }

    public function primaryAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'primary_account_id');
    }

    public function journalHeader(): BelongsTo
    {
        return $this->belongsTo(JournalHeader::class, 'journal_header_id');
    }

    public function reversedByVoucher(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_by_voucher_id');
    }

    public function reversalOfVoucher(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_voucher_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by_user_id');
    }

    public function isReversed(): bool
    {
        return $this->status === 'reversed';
    }

    public function typeLabel(): string
    {
        return match ($this->voucher_type) {
            'receipt' => 'Receipt Voucher',
            'payment' => 'Payment Voucher',
            'contra' => 'Contra Voucher',
            'journal' => 'Journal Voucher',
            default => ucfirst((string) $this->voucher_type),
        };
    }

    protected static function booted(): void
    {
        static::updating(function (AccountingVoucher $voucher) {
            if ($voucher->isDirty(['voucher_number', 'voucher_type', 'business_date', 'total_amount_paise', 'journal_header_id'])) {
                throw new UnauthorizedActionException('Posted accounting vouchers are immutable. Use an authorized reversal entry to correct mistakes.');
            }
        });

        static::deleting(function () {
            throw new UnauthorizedActionException('Posted accounting vouchers cannot be deleted. Use an authorized reversal entry.');
        });
    }
}
