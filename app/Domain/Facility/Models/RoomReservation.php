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
        'status',
        'housekeeping_status',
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

    public function isFullyPaid(): bool
    {
        return $this->paid_amount_paise >= $this->total_charge_paise;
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
