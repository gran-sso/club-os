<?php

namespace App\Domain\Facility\Models;

use App\Domain\Access\Models\Guest;
use App\Domain\Billing\Models\Bill;
use App\Domain\Billing\Models\Refund;
use App\Domain\Membership\Models\AffiliatedMember;
use App\Domain\Membership\Models\Member;
use App\Domain\Tariff\Models\Facility;
use App\Domain\Tariff\Models\Tariff;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HallBooking extends Model
{
    use HasFactory;

    public const SESSION_MORNING = 'morning';
    public const SESSION_EVENING = 'evening';
    public const SESSION_FULL_DAY = 'full_day';
    public const SESSION_CUSTOM = 'custom';

    protected $fillable = [
        'booking_number',
        'facility_id',
        'member_id',
        'guest_id',
        'affiliated_member_id',
        'sponsor_member_id',
        'tariff_tier',
        'applied_tariff_id',
        'event_date',
        'session_type',
        'start_time',
        'end_time',
        'event_title',
        'expected_guests',
        'base_tariff_paise',
        'extras_paise',
        'tax_percent',
        'tax_paise',
        'total_charge_paise',
        'advance_paid_paise',
        'paid_amount_paise',
        'bill_id',
        'balance_bill_id',
        'refund_id',
        'status',
        'checked_in_at',
        'completed_at',
        'cancelled_at',
        'cancellation_reason',
        'idempotency_key',
        'extras_breakdown',
        'notes',
        'created_by_user_id',
    ];

    protected $casts = [
        'affiliated_member_id' => 'integer',
        'applied_tariff_id' => 'integer',
        'event_date' => 'date',
        'expected_guests' => 'integer',
        'base_tariff_paise' => 'integer',
        'extras_paise' => 'integer',
        'tax_percent' => 'float',
        'tax_paise' => 'integer',
        'total_charge_paise' => 'integer',
        'advance_paid_paise' => 'integer',
        'paid_amount_paise' => 'integer',
        'checked_in_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'extras_breakdown' => 'array',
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

    public function affiliatedMember(): BelongsTo
    {
        return $this->belongsTo(AffiliatedMember::class, 'affiliated_member_id');
    }

    public function sponsorMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'sponsor_member_id');
    }

    public function appliedTariff(): BelongsTo
    {
        return $this->belongsTo(Tariff::class, 'applied_tariff_id');
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class, 'bill_id');
    }

    public function balanceBill(): BelongsTo
    {
        return $this->belongsTo(Bill::class, 'balance_bill_id');
    }

    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function remainingBalancePaise(): int
    {
        return max(0, (int) $this->total_charge_paise - (int) $this->paid_amount_paise);
    }

    public function isFullyPaid(): bool
    {
        return $this->remainingBalancePaise() === 0;
    }

    public function sessionLabel(): string
    {
        return match ($this->session_type) {
            self::SESSION_MORNING => 'Morning Session (09:00–14:00)',
            self::SESSION_EVENING => 'Evening Session (16:00–22:00)',
            self::SESSION_FULL_DAY => 'Full Day (09:00–22:00)',
            default => 'Custom (' . substr((string) $this->start_time, 0, 5) . '–' . substr((string) $this->end_time, 0, 5) . ')',
        };
    }

    public function customerDisplayName(): string
    {
        if ($this->guest) {
            return $this->guest->name;
        }

        if ($this->affiliatedMember) {
            $clubCode = $this->affiliatedMember->club?->short_code ?: $this->affiliatedMember->club?->name;
            $suffix = $clubCode ? " ({$clubCode})" : ' (Affiliated)';

            return $this->affiliatedMember->name . $suffix;
        }

        if ($this->member) {
            return $this->member->name;
        }

        if ($this->sponsorMember) {
            return $this->sponsorMember->name;
        }

        return 'Host #' . $this->id;
    }

    public function tariffTierLabel(): string
    {
        return Facility::tariffTierLabel($this->tariff_tier);
    }
}
