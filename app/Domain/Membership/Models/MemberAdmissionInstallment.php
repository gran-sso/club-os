<?php

namespace App\Domain\Membership\Models;

use App\Domain\Billing\Models\PaymentReceipt;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemberAdmissionInstallment extends Model
{
    use HasFactory;

    protected $fillable = [
        'member_id',
        'amount_paise',
        'tender_type',
        'payment_reference',
        'receipt_number',
        'payment_receipt_id',
        'notes',
        'paid_at',
        'recorded_by_user_id',
    ];

    protected $casts = [
        'amount_paise' => 'integer',
        'paid_at' => 'datetime',
    ];

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(PaymentReceipt::class, 'payment_receipt_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
