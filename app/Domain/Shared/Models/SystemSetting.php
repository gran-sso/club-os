<?php

namespace App\Domain\Shared\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class SystemSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'key',
        'value',
        'group',
    ];

    public static function get(string $key, mixed $default = null): mixed
    {
        try {
            $cacheKey = "system_setting.{$key}";
            $cached = Cache::get($cacheKey);

            // Store strictly primitive arrays ['value' => scalar|null] so cache drivers with
            // `serializable_classes => false` (such as database/file in production) never
            // unserialize into __PHP_Incomplete_Class and silently fall back to defaults.
            if (! is_array($cached) || ! array_key_exists('value', $cached)) {
                $setting = static::where('key', $key)->first();
                $cached = ['value' => $setting?->value];
                Cache::put($cacheKey, $cached, 300);
            }

            return $cached['value'] !== null ? $cached['value'] : $default;
        } catch (\Throwable $e) {
            // Fallback during early bootstrapping or schema tests before migration
            return $default;
        }
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $raw = static::get($key, null);

        if ($raw === null) {
            return $default;
        }

        if (is_bool($raw)) {
            return $raw;
        }

        $parsed = filter_var((string) $raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? $default;
    }

    public static function set(string $key, mixed $value, string $group = 'general'): self
    {
        $normalized = match (true) {
            is_bool($value) => $value ? '1' : '0',
            $value === null => null,
            default => (string) $value,
        };

        $setting = static::updateOrCreate(
            ['key' => $key],
            [
                'value' => $normalized,
                'group' => $group,
            ]
        );

        Cache::forget("system_setting.{$key}");

        return $setting;
    }

    public static function has(string $key): bool
    {
        return static::where('key', $key)->exists();
    }

    public static function clubName(): string
    {
        $val = trim((string) static::get('club_name', ''));

        return $val !== '' ? $val : (string) config('club.name', config('app.name', 'Club OS'));
    }

    public static function clubShortName(): string
    {
        $val = trim((string) static::get('club_short_name', ''));
        if ($val !== '') {
            return strtoupper(substr($val, 0, 4));
        }

        $name = static::clubName();
        $words = preg_split('/\s+/', trim(preg_replace('/,.*$/', '', $name) ?? $name)) ?: [];
        $initials = '';
        foreach (array_slice($words, 0, 2) as $word) {
            if ($word !== '') {
                $initials .= strtoupper(mb_substr($word, 0, 1));
            }
        }

        return $initials !== '' ? $initials : (string) config('club.short_name', 'CL');
    }

    public static function clubTagline(): string
    {
        $val = trim((string) static::get('club_tagline', ''));

        return $val !== '' ? $val : 'Members Club & Social Recreation Center';
    }

    public static function clubLocation(): string
    {
        $val = trim((string) static::get('club_location', ''));
        if ($val !== '') {
            return $val;
        }

        return (string) config('club.location', 'Clubhouse Location');
    }

    public static function clubAddress(): string
    {
        $val = trim((string) static::get('club_address', ''));

        return $val !== '' ? $val : (string) config('club.address', static::clubLocation());
    }

    public static function clubPhone(): string
    {
        $val = trim((string) static::get('club_phone', ''));

        return $val !== '' ? $val : (string) config('club.phone', '');
    }

    public static function clubEmail(): string
    {
        $val = trim((string) static::get('club_email', ''));

        return $val !== '' ? $val : (string) config('club.email', '');
    }

    public static function clubGstin(): string
    {
        $val = trim((string) static::get('club_gstin', ''));

        return $val !== '' ? $val : (string) config('club.gstin', '');
    }

    public static function clubPan(): string
    {
        $val = trim((string) static::get('club_pan', ''));

        return $val !== '' ? $val : (string) config('club.pan', '');
    }

    public static function receiptFooterNote(): string
    {
        $val = trim((string) static::get('receipt_footer_note', ''));

        return $val !== '' ? $val : 'Thank you for visiting ' . static::clubName() . '.';
    }

    /**
     * @param  list<string>  $default
     * @return list<string>
     */
    public static function getJsonList(string $key, array $default): array
    {
        $raw = static::get($key);
        if (! is_string($raw) || trim($raw) === '') {
            return $default;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return $default;
        }

        $clean = array_values(array_unique(array_filter(
            array_map(fn ($v) => trim((string) $v), $decoded),
            fn ($v) => $v !== ''
        )));

        return ! empty($clean) ? $clean : $default;
    }

    /**
     * @param  list<string>  $items
     */
    public static function setJsonList(string $key, array $items, string $group = 'taxonomies'): self
    {
        $clean = array_values(array_unique(array_filter(
            array_map(fn ($v) => trim((string) $v), $items),
            fn ($v) => $v !== ''
        )));

        return static::set($key, json_encode($clean, JSON_UNESCAPED_UNICODE), $group);
    }

    /**
     * @return list<string>
     */
    public static function housekeepingChecklist(): array
    {
        return static::getJsonList('housekeeping_checklist_items', [
            'Bed Linen & Pillowcases Changed',
            'Bathroom Sanitized & Disinfected',
            'Towels, Soap & Toiletries Restocked',
            'AC, Lights & Amenities Inspected',
        ]);
    }

    /**
     * @return array<string, string>
     */
    public static function memberCommitteeRoles(): array
    {
        $list = static::getJsonList('member_committee_roles', [
            'President',
            'Vice President',
            'Hon. Secretary',
            'Treasurer',
            'Managing Committee Member',
            'Sports Committee Convenor',
            'Bar Committee Convenor',
            'Entertainment Committee Convenor',
            'Past President',
        ]);

        return array_combine($list, $list);
    }

    /**
     * @return array<string, string>
     */
    public static function memberTitles(): array
    {
        $list = static::getJsonList('member_titles', [
            'Dr.',
            'Adv.',
            'Justice',
            'Er.',
            'Col.',
            'Prof.',
            'Capt.',
            'Shri.',
            'Smt.',
            'Ms.',
            'Mr.',
        ]);

        return array_combine($list, $list);
    }

    /**
     * @return array<string, string>
     */
    public static function memberIdProofTypes(): array
    {
        $list = static::getJsonList('member_id_proof_types', [
            'Aadhaar Card',
            'Passport',
            'Driving Licence',
            'Voter ID Card',
            'PAN Card',
        ]);

        return array_combine($list, $list);
    }

    /**
     * @return array<string, string>
     */
    public static function dependentRelations(): array
    {
        $list = static::getJsonList('dependent_relation_types', [
            'Spouse',
            'Child',
            'Parent',
        ]);

        return array_combine($list, $list);
    }

    /**
     * @return array<string, array{label: string, start_time: string, end_time: string}>
     */
    public static function hallSessionPresets(): array
    {
        $defaults = [
            'morning' => ['label' => 'Morning Function', 'start_time' => '09:00', 'end_time' => '14:00'],
            'evening' => ['label' => 'Evening Reception', 'start_time' => '16:00', 'end_time' => '22:00'],
            'full_day' => ['label' => 'Full-Day Banquet', 'start_time' => '09:00', 'end_time' => '22:00'],
        ];

        $raw = static::get('hall_session_presets');
        if (! is_string($raw) || trim($raw) === '') {
            return $defaults;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return $defaults;
        }

        foreach ($defaults as $key => $fallback) {
            if (isset($decoded[$key]) && is_array($decoded[$key])) {
                $defaults[$key] = [
                    'label' => trim((string) ($decoded[$key]['label'] ?? $fallback['label'])) ?: $fallback['label'],
                    'start_time' => preg_match('/^\d{2}:\d{2}/', (string) ($decoded[$key]['start_time'] ?? '')) ? substr((string) $decoded[$key]['start_time'], 0, 5) : $fallback['start_time'],
                    'end_time' => preg_match('/^\d{2}:\d{2}/', (string) ($decoded[$key]['end_time'] ?? '')) ? substr((string) $decoded[$key]['end_time'], 0, 5) : $fallback['end_time'],
                ];
            }
        }

        return $defaults;
    }
}

