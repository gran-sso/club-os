<?php

namespace App\Domain\Tariff\Models;

use App\Domain\Billing\Models\Counter;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class Department extends Model
{
    use HasFactory;

    public const DEFAULT_OPTIONS = [
        'bar' => 'Bar & Lounge',
        'food' => 'Food & Restaurant',
        'accommodation' => 'Accommodation (Rooms)',
        'sports' => 'Sports & Fitness',
        'hall' => 'Halls & Events',
        'card_room' => 'Card Room',
        'membership' => 'Membership & Front Desk',
        'admin' => 'Administration',
        'general' => 'General Clubhouse Services',
        'consumables' => 'Clubhouse Amenities & Consumables',
    ];

    protected $fillable = [
        'code',
        'name',
        'is_active',
        'sort_order',
        'is_pos_menu',
        'is_system',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'is_pos_menu' => 'boolean',
        'is_system' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => static::clearCache());
        static::deleted(fn () => static::clearCache());
    }

    public static function clearCache(): void
    {
        Cache::forget('club_taxonomy.departments.all');
    }

    public function counters(): HasMany
    {
        return $this->hasMany(Counter::class);
    }

    /**
     * @param  list<string>|null  $onlyCodes
     * @return array<string, string>
     */
    public static function optionsMap(?string $includeCode = null, ?array $onlyCodes = null, bool $includeInactive = false): array
    {
        try {
            if (! Schema::hasTable('departments')) {
                return static::filterDefaultOptions($onlyCodes);
            }

            $rows = Cache::remember('club_taxonomy.departments.all', 300, function () {
                $cols = Schema::hasColumn('departments', 'sort_order')
                    ? ['code', 'name', 'is_active', 'sort_order', 'is_pos_menu', 'is_system']
                    : ['code', 'name', 'is_active'];

                $query = static::query();
                if (in_array('sort_order', $cols, true)) {
                    $query->orderBy('sort_order');
                }

                return $query->orderBy('name')->get($cols)->map(fn ($d) => [
                    'code' => (string) $d->code,
                    'name' => (string) $d->name,
                    'is_active' => (bool) $d->is_active,
                    'is_pos_menu' => (bool) ($d->is_pos_menu ?? in_array($d->code, ['bar', 'food'], true)),
                ])->all();
            });

            $map = [];
            foreach ($rows as $row) {
                $code = $row['code'];
                if ($onlyCodes !== null && ! in_array($code, $onlyCodes, true)) {
                    continue;
                }
                if ($includeInactive || $row['is_active'] || ($includeCode !== null && $code === $includeCode)) {
                    $map[$code] = $row['name'];
                }
            }

            if ($includeCode !== null && $includeCode !== '' && ! isset($map[$includeCode])) {
                $map[$includeCode] = static::DEFAULT_OPTIONS[$includeCode] ?? ucwords(str_replace('_', ' ', $includeCode));
            }

            return ! empty($map) ? $map : static::filterDefaultOptions($onlyCodes);
        } catch (\Throwable) {
            return static::filterDefaultOptions($onlyCodes);
        }
    }

    /**
     * Departments that appear on waiter mobile ordering and food/bar KOT routing.
     *
     * @return list<string>
     */
    public static function posMenuCodes(): array
    {
        try {
            if (! Schema::hasTable('departments') || ! Schema::hasColumn('departments', 'is_pos_menu')) {
                return ['food', 'bar'];
            }

            $codes = static::query()
                ->where('is_active', true)
                ->where('is_pos_menu', true)
                ->orderBy('sort_order')
                ->pluck('code')
                ->map(fn ($c) => (string) $c)
                ->all();

            return ! empty($codes) ? $codes : ['food', 'bar'];
        } catch (\Throwable) {
            return ['food', 'bar'];
        }
    }

    /**
     * @param  list<string>|null  $onlyCodes
     * @return array<string, string>
     */
    private static function filterDefaultOptions(?array $onlyCodes): array
    {
        if ($onlyCodes === null) {
            return static::DEFAULT_OPTIONS;
        }

        return array_intersect_key(static::DEFAULT_OPTIONS, array_flip($onlyCodes));
    }
}
