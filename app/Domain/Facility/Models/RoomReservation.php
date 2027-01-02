<?php

namespace App\Domain\Facility\Models;

use App\Domain\Access\Models\Guest;
use App\Domain\Membership\Models\AffiliatedMember;
use App\Domain\Membership\Models\Member;
use App\Domain\Tariff\Models\Facility;
use App\Domain\Tariff\Models\Tariff;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class RoomReservation extends Model
{
    use HasFactory;

    protected $fillable = [
        'reservation_number',
        'facility_id',
        'guest_id',
        'sponsor_member_id',
        'affiliated_member_id',
        'payer_type',
        'payer_id',
        'tariff_tier',
        'applied_tariff_id',
        'check_in_date',
        'check_out_date',
        'rate_per_night_paise',
        'total_charge_paise',
        'paid_amount_paise',
        'security_deposit_paise',
        'folio_charges_paise',
        'status',
        'housekeeping_status',
        'last_cleaned_at',
        'last_cleaned_by_user_id',
        'checked_in_at',
        'checked_out_at',
        'notes',
        'created_by_user_id',
    ];

    protected $casts = [
        'affiliated_member_id' => 'integer',
        'applied_tariff_id' => 'integer',
        'check_in_date' => 'date',
        'check_out_date' => 'date',
        'rate_per_night_paise' => 'integer',
        'total_charge_paise' => 'integer',
        'paid_amount_paise' => 'integer',
        'security_deposit_paise' => 'integer',
        'folio_charges_paise' => 'integer',
        'last_cleaned_at' => 'datetime',
        'last_cleaned_by_user_id' => 'integer',
        'checked_in_at' => 'datetime',
        'checked_out_at' => 'datetime',
    ];

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function sponsorMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'sponsor_member_id');
    }

    public function affiliatedMember(): BelongsTo
    {
        return $this->belongsTo(AffiliatedMember::class, 'affiliated_member_id');
    }

    public function appliedTariff(): BelongsTo
    {
        return $this->belongsTo(Tariff::class, 'applied_tariff_id');
    }

    public function payer(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function folioCharges(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RoomFolioCharge::class, 'room_reservation_id');
    }

    public function housekeepingLogs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(HousekeepingLog::class, 'room_reservation_id');
    }

    public function lastCleanedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_cleaned_by_user_id');
    }

    public function isFullyPaid(): bool
    {
        return $this->paid_amount_paise >= $this->total_charge_paise;
    }

    /**
     * Authoritative integer-paise stay + folio + security deposit summary.
     *
     * @return array<string, int>
     */
    public function getFolioSummary(): array
    {
        $charges = $this->relationLoaded('folioCharges')
            ? $this->folioCharges
            : $this->folioCharges()->get();

        $activeCharges = $charges->where('status', '!=', 'voided');
        $folioTotalPaise = (int) $activeCharges->sum('amount_paise');
        $unsettledFolioPaise = (int) $activeCharges->where('status', 'posted')->sum('amount_paise');

        $roomChargePaise = (int) $this->total_charge_paise;
        $roomPaidPaise = (int) $this->paid_amount_paise;
        $securityDepositPaise = (int) ($this->security_deposit_paise ?? 0);

        $totalBillPaise = $roomChargePaise + $folioTotalPaise;
        $totalAdvancePaise = $roomPaidPaise + $securityDepositPaise;

        return [
            'room_charge_paise' => $roomChargePaise,
            'room_paid_paise' => $roomPaidPaise,
            'security_deposit_paise' => $securityDepositPaise,
            'folio_charges_paise' => $folioTotalPaise,
            'unsettled_folio_paise' => $unsettledFolioPaise,
            'total_bill_paise' => $totalBillPaise,
            'total_advance_paise' => $totalAdvancePaise,
            'balance_due_paise' => max(0, $totalBillPaise - $totalAdvancePaise),
            'refundable_deposit_paise' => max(0, $totalAdvancePaise - $totalBillPaise),
        ];
    }

    public function getOccupantNameAttribute(): string
    {
        if ($this->guest) {
            return $this->guest->name;
        }

        if ($this->affiliatedMember) {
            return $this->affiliatedMember->name;
        }

        if ($this->sponsorMember) {
            return $this->sponsorMember->name;
        }

        if ($this->payer instanceof Member) {
            return $this->payer->name;
        }

        if ($this->payer instanceof AffiliatedMember) {
            return $this->payer->name;
        }

        return 'Guest #' . $this->id;
    }

    public function getOccupantPhoneAttribute(): ?string
    {
        return $this->guest?->phone
            ?? $this->affiliatedMember?->person?->phone
            ?? $this->sponsorMember?->phone
            ?? ($this->payer instanceof Member ? $this->payer->phone : null)
            ?? ($this->payer instanceof AffiliatedMember ? $this->payer->person?->phone : null);
    }

    public function getOccupantTypeAttribute(): string
    {
        if ($this->affiliated_member_id || $this->payer instanceof AffiliatedMember || $this->tariff_tier === Facility::TIER_AFFILIATED_MEMBER) {
            return Facility::TIER_AFFILIATED_MEMBER;
        }

        if ($this->guest) {
            return Facility::TIER_GUEST;
        }

        if ($this->sponsorMember || $this->payer instanceof Member) {
            return Facility::TIER_MEMBER;
        }

        return Facility::TIER_GUEST;
    }

    public function getOccupantBadgeAttribute(): string
    {
        $aff = $this->affiliatedMember ?? ($this->payer instanceof AffiliatedMember ? $this->payer : null);
        if ($aff) {
            $clubCode = $aff->club?->short_code ?: $aff->club?->name ?: 'Affiliated';
            return "Affiliated ({$clubCode}: {$aff->home_membership_number})";
        }

        if ($this->guest) {
            return 'Visiting Guest';
        }

        $member = $this->sponsorMember ?? ($this->payer instanceof Member ? $this->payer : null);
        if ($member) {
            return "Member ({$member->membership_number})";
        }

        return 'Guest';
    }
}
