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

    protected $fillable = [
        'code',
        'name',
        'type',
        'billing_mode',
        'default_tariff_id',
        'capacity',
        'is_active',
        'housekeeping_status',
    ];

    protected $attributes = [
        'billing_mode' => self::BILLING_HYBRID,
        'housekeeping_status' => 'clean',
    ];

    protected $casts = [
        'capacity' => 'integer',
        'default_tariff_id' => 'integer',
        'is_active' => 'boolean',
    ];

    public function defaultTariff(): BelongsTo
    {
        return $this->belongsTo(Tariff::class, 'default_tariff_id');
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
