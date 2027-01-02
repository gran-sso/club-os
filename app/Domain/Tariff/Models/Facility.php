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

    /**
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        return [
            'room' => 'Accommodation Room (Nightly Stays)',
            'hall' => 'Hall / Event Venue (Birthdays, Weddings, Functions)',
            'court' => 'Badminton Court (Hourly Slots)',
            'swimming_pool' => 'Swimming Pool (Main / Kids / Heated Pool)',
            'gym' => 'Gymnasium (Plans & Daily / Wallet Access)',
            'bar' => 'Bar & Lounge (Counter & Seating)',
            'card_room' => 'Card Room (Table Usage)',
            'general' => 'General Clubhouse Infrastructure',
        ];
    }

    /**
     * Compute a club-accurate room rack title such as "Guest Rooms (101–105)"
     * or "Guest Rooms (201–212)" from active room facilities, unless overridden.
     */
    public static function roomRackLabel(): string
    {
        try {
            $override = trim((string) \App\Domain\Shared\Models\SystemSetting::get('room_rack_label', ''));
            if ($override !== '') {
                return $override;
            }

            if (! \Illuminate\Support\Facades\Schema::hasTable('facilities')) {
                return 'Guest Rooms (101–105)';
            }

            $codes = static::query()
                ->where('type', 'room')
                ->where('is_active', true)
                ->orderBy('code')
                ->pluck('code')
                ->all();

            if (empty($codes)) {
                return 'Guest Rooms';
            }

            $numbers = [];
            foreach ($codes as $code) {
                if (preg_match('/(\d+)$/', (string) $code, $m)) {
                    $numbers[] = $m[1];
                }
            }

            if (count($numbers) === count($codes) && count($numbers) >= 2) {
                return sprintf('Guest Rooms (%s–%s)', $numbers[0], $numbers[count($numbers) - 1]);
            }

            if (count($codes) === 1) {
                return 'Guest Room (' . ($numbers[0] ?? $codes[0]) . ')';
            }

            return sprintf('Guest Rooms (%d Rooms)', count($codes));
        } catch (\Throwable) {
            return 'Guest Rooms';
        }
    }

    /**
     * Build 60-minute court booking slot pairs from System Settings
     * (`court_opening_time` .. `court_closing_time`), defaulting to 06:00–21:00.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function courtHourlySlots(): array
    {
        $openStr = (string) \App\Domain\Shared\Models\SystemSetting::get('court_opening_time', '06:00');
        $closeStr = (string) \App\Domain\Shared\Models\SystemSetting::get('court_closing_time', '21:00');

        try {
            $cursor = \Carbon\Carbon::createFromFormat('H:i', substr($openStr, 0, 5));
            $close = \Carbon\Carbon::createFromFormat('H:i', substr($closeStr, 0, 5));
        } catch (\Throwable) {
            $cursor = \Carbon\Carbon::createFromFormat('H:i', '06:00');
            $close = \Carbon\Carbon::createFromFormat('H:i', '21:00');
        }

        if ($close->lte($cursor)) {
            $cursor = \Carbon\Carbon::createFromFormat('H:i', '06:00');
            $close = \Carbon\Carbon::createFromFormat('H:i', '21:00');
        }

        $slots = [];
        while ($cursor->copy()->addHour()->lte($close) && count($slots) < 24) {
            $next = $cursor->copy()->addHour();
            $slots[] = [$cursor->format('H:i'), $next->format('H:i')];
            $cursor = $next;
        }

        return $slots;
    }

    /**
     * Subscribable sports / recreation facility codes derived dynamically from
     * active facilities plus baseline sports keys.
     *
     * @return array<string, string>
     */
    public static function subscribableFacilityOptions(?string $includeCode = null): array
    {
        $options = [
            'badminton' => 'Badminton Court',
            'swimming_pool' => 'Swimming Pool',
            'gym' => 'Gymnasium & Health Club',
        ];

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('facilities')) {
                $facilities = static::query()
                    ->where('is_active', true)
                    ->whereIn('billing_mode', [self::BILLING_SUBSCRIPTION_ONLY, self::BILLING_HYBRID])
                    ->whereNotIn('type', ['room', 'hall'])
                    ->orderBy('id')
                    ->get();

                foreach ($facilities as $fac) {
                    $code = match ($fac->type) {
                        'court' => 'badminton',
                        'swimming_pool' => 'swimming_pool',
                        'gym' => 'gym',
                        default => strtolower((string) $fac->code),
                    };

                    if (! isset($options[$code])) {
                        $options[$code] = $fac->name;
                    }
                }
            }
        } catch (\Throwable) {
            // Keep baseline options if DB unavailable during bootstrap
        }

        if ($includeCode !== null && $includeCode !== '' && ! isset($options[$includeCode])) {
            $options[$includeCode] = ucwords(str_replace('_', ' ', $includeCode));
        }

        return $options;
    }

    /**
     * Resolve authoritative guest-pass pricing (Tariff first, then SystemSetting fallback).
     *
     * @return array{tariff: ?Tariff, rate_paise: int, tax_percent: float, net_paise: int, department_code: string, label: string}
     */
    public static function resolveGuestPassPricing(string $facilityCode): array
    {
        $meta = match ($facilityCode) {
            'badminton' => ['tariff_code' => 'GUEST-BADMINTON-ENTRY', 'fallback_tariff' => 'GUEST-SPORTS-DAY', 'setting_key' => 'guest_badminton_entry_fee', 'default_rupees' => 100.0, 'dept' => 'sports', 'title' => 'Badminton Court Daily Access'],
            'swimming_pool' => ['tariff_code' => 'GUEST-POOL-ENTRY', 'fallback_tariff' => null, 'setting_key' => 'guest_pool_entry_fee', 'default_rupees' => 200.0, 'dept' => 'sports', 'title' => 'Swimming Pool Daily Access'],
            'gym' => ['tariff_code' => 'GUEST-GYM-ENTRY', 'fallback_tariff' => null, 'setting_key' => 'guest_gym_entry_fee', 'default_rupees' => 150.0, 'dept' => 'sports', 'title' => 'Gym Daily Access'],
            default => ['tariff_code' => 'GUEST-BAR-ENTRY', 'fallback_tariff' => null, 'setting_key' => 'guest_bar_entry_fee', 'default_rupees' => 200.0, 'dept' => 'card_room', 'title' => 'Bar & Card Room Entry'],
        };

        $tariff = null;
        $settingRupees = (float) \App\Domain\Shared\Models\SystemSetting::get($meta['setting_key'], $meta['default_rupees']);
        $ratePaise = (int) round($settingRupees * 100);
        $taxPercent = 18.0;
        $dept = $meta['dept'];

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('tariffs')) {
                $tariff = Tariff::where('code', $meta['tariff_code'])->where('is_active', true)->first()
                    ?? ($meta['fallback_tariff'] ? Tariff::where('code', $meta['fallback_tariff'])->where('is_active', true)->first() : null);

                if ($tariff) {
                    $ratePaise = (int) $tariff->rate_paise;
                    $taxPercent = (float) ($tariff->tax_percent ?? 0);
                    $dept = $tariff->department_code ?: $dept;
                }
            }
        } catch (\Throwable) {
            // Use SystemSetting fallback during bootstrap
        }

        $taxPaise = (int) round(($ratePaise * $taxPercent) / 100);
        $netPaise = $ratePaise + $taxPaise;

        $label = $taxPercent > 0
            ? sprintf('%s (₹%s + %s%% GST = ₹%s)', $meta['title'], number_format($ratePaise / 100, 0), rtrim(rtrim(number_format($taxPercent, 2, '.', ''), '0'), '.'), number_format($netPaise / 100, 0))
            : sprintf('%s (₹%s)', $meta['title'], number_format($netPaise / 100, 0));

        return [
            'tariff' => $tariff,
            'rate_paise' => $ratePaise,
            'tax_percent' => $taxPercent,
            'net_paise' => $netPaise,
            'department_code' => $dept,
            'label' => $label,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function guestPassOptions(): array
    {
        $codes = ['bar_card_room', 'badminton', 'swimming_pool', 'gym'];
        $options = [];

        foreach ($codes as $code) {
            $options[$code] = static::resolveGuestPassPricing($code)['label'];
        }

        return $options;
    }
}
