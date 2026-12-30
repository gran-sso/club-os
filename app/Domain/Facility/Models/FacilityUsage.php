<?php

namespace App\Domain\Facility\Models;

use App\Domain\Access\Models\Guest;
use App\Domain\Access\Models\GuestPass;
use App\Domain\Billing\Models\Bill;
use App\Domain\Billing\Models\PaymentReceipt;
use App\Domain\Billing\Models\Refund;
use App\Domain\Membership\Models\Member;
use App\Domain\Prepaid\Models\WalletTransaction;
use App\Domain\Tariff\Models\Facility;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FacilityUsage extends Model
{
    use HasFactory;

    protected $fillable = [
        'usage_number',
        'facility_id',
        'facility_code',
        'member_id',
        'guest_id',
        'guest_pass_id',
        'subscription_id',
        'court_booking_id',
        'bill_id',
        'payment_receipt_id',
        'wallet_transaction_id',
        'refund_id',
        'billing_mode_snapshot',
        'settlement_source',
        'charge_paise',
        'status',
        'idempotency_key',
        'used_at',
        'created_by_user_id',
        'notes',
    ];

    protected $casts = [
        'charge_paise' => 'integer',
        'used_at' => 'datetime',
    ];

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function guestPass(): BelongsTo
    {
        return $this->belongsTo(GuestPass::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(FacilitySubscription::class);
    }

    public function courtBooking(): BelongsTo
    {
        return $this->belongsTo(CourtBooking::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function paymentReceipt(): BelongsTo
    {
        return $this->belongsTo(PaymentReceipt::class);
    }

    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }

    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
