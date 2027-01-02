<?php

namespace App\Domain\Tariff\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Facility extends Model
{
    use HasFactory;

    public const BILLING_SUBSCRIPTION_ONLY = 'subscription_only';
    public const BILLING_WALLET_PAY_PER_USE = 'wallet_pay_per_use';
    public const BILLING_HYBRID = 'hybrid';
    public const BILLING_FREE_WITH_MEMBERSHIP = 'free_with_membership';

    public const TIER_MEMBER = 'member';
    public const TIER_AFFILIATED_MEMBER = 'affiliated_member';
    public const TIER_GUEST = 'guest';

    protected $fillable = [
        'code',
        'name',
        'type',
        'billing_mode',
        'default_tariff_id',
        'affiliated_tariff_id',
        'guest_tariff_id',
        'capacity',
        'is_active',
        'housekeeping_status',
        'last_cleaned_at',
        'last_cleaned_by_user_id',
    ];

    protected $attributes = [
        'billing_mode' => self::BILLING_HYBRID,
        'housekeeping_status' => 'clean',
    ];

    protected $casts = [
        'capacity' => 'integer',
        'default_tariff_id' => 'integer',
        'affiliated_tariff_id' => 'integer',
        'guest_tariff_id' => 'integer',
        'is_active' => 'boolean',
        'last_cleaned_at' => 'datetime',
        'last_cleaned_by_user_id' => 'integer',
    ];

    public function defaultTariff(): BelongsTo
    {
        return $this->belongsTo(Tariff::class, 'default_tariff_id');
    }

    public function affiliatedTariff(): BelongsTo
    {
        return $this->belongsTo(Tariff::class, 'affiliated_tariff_id');
    }

    public function lastCleanedBy(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'last_cleaned_by_user_id');
    }

    public function guestTariff(): BelongsTo
    {
        return $this->belongsTo(Tariff::class, 'guest_tariff_id');
    }

    /**
     * Resolve the authoritative Tariff record for Member, Affiliated Member, or Guest bookings.
     */
    public function resolveTariffForTier(string $tier = self::TIER_MEMBER): ?Tariff
    {
        $tariff = match ($tier) {
            self::TIER_GUEST => $this->guestTariff ?? $this->defaultTariff,
            self::TIER_AFFILIATED_MEMBER => $this->affiliatedTariff ?? $this->guestTariff ?? $this->defaultTariff,
            default => $this->defaultTariff,
        };

        if ($tariff) {
            return $tariff;
        }

        if ($this->type === 'room') {
            return Tariff::where('code', 'ROOM-' . strtoupper((string) $this->code))->where('is_active', true)->first()
                ?? Tariff::where('department_code', 'accommodation')
                    ->where('code', 'like', 'ROOM-%')
                    ->where('is_active', true)
                    ->orderBy('id')
                    ->first();
        }

        if ($this->type === 'hall') {
            return Tariff::where('code', 'HALL-FULL-DAY')->where('is_active', true)->first();
        }

        return null;
    }

    public static function tariffTierOptions(): array
    {
        return [
            self::TIER_MEMBER => 'Club Member',
            self::TIER_AFFILIATED_MEMBER => 'Affiliated Club Member',
            self::TIER_GUEST => 'Sponsored Guest',
        ];
    }

    public static function tariffTierLabel(?string $tier): string
    {
        return match ($tier) {
            self::TIER_AFFILIATED_MEMBER => 'Affiliated Member',
            self::TIER_GUEST => 'Sponsored Guest',
            default => 'Club Member',
        };
    }

    public static function canUserOverrideTariff(?\App\Models\User $user): bool
    {
        return (bool) ($user && ($user->isSuperAdmin() || $user->hasAnyClubPermission(['tariffs.manage', 'facilities.manage'])));
    }

    public static function billingModeOptions(): array
    {
        return [
            self::BILLING_HYBRID => 'Hybrid (Active Subscription Free, Otherwise Wallet / Cash)',
            self::BILLING_SUBSCRIPTION_ONLY => 'Subscription Only (Monthly / 6-Month / Annual / FY Plan)',
            self::BILLING_WALLET_PAY_PER_USE => 'Wallet Pay-Per-Use (Deduct Member Card / Cash per Visit)',
            self::BILLING_FREE_WITH_MEMBERSHIP => 'Free with Active Club Membership',
        ];
    }

    public function billingModeLabel(): string
    {
        return match ($this->billing_mode) {
            self::BILLING_SUBSCRIPTION_ONLY => 'Subscription Only',
            self::BILLING_WALLET_PAY_PER_USE => 'Wallet Pay-Per-Use',
            self::BILLING_FREE_WITH_MEMBERSHIP => 'Free (Members)',
            default => 'Hybrid (Plan or Wallet)',
        };
    }
}
