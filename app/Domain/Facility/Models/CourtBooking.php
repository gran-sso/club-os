<?php

namespace App\Domain\Facility\Models;

use App\Domain\Billing\Models\Bill;
use App\Domain\Billing\Models\BillLine;
use App\Domain\Billing\Models\PaymentReceipt;
use App\Domain\Billing\Models\Refund;
use App\Domain\Membership\Models\Member;
use App\Domain\Tariff\Models\Facility;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourtBooking extends Model
{
    use HasFactory;

    protected $fillable = [
        'booking_number',
        'facility_id',
        'booking_date',
        'start_time',
        'active_slot_token',
        'end_time',
        'member_id',
        'is_plan_covered',
        'fee_paise',
        'bill_line_id',
        'bill_id',
        'payment_receipt_id',
        'refund_id',
        'status',
        'checked_in_at',
        'cancelled_at',
        'cancellation_reason',
        'notes',
        'created_by_user_id',
    ];

    protected $casts = [
        'booking_date' => 'date',
        'is_plan_covered' => 'boolean',
        'fee_paise' => 'integer',
        'checked_in_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function billLine(): BelongsTo
    {
        return $this->belongsTo(BillLine::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function paymentReceipt(): BelongsTo
    {
        return $this->belongsTo(PaymentReceipt::class);
    }

    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function isPaidOrPlanCovered(): bool
    {
        if ($this->refund_id !== null || $this->cancelled_at !== null) {
            return false;
        }

        if (! in_array($this->status, ['confirmed', 'completed'], true)) {
            return false;
        }

        return $this->is_plan_covered
            || $this->bill_line_id !== null
            || $this->bill_id !== null
            || $this->payment_receipt_id !== null;
    }
}
