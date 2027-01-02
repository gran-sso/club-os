<?php

namespace App\Domain\Inventory\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class InventoryCategory extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'department_code',
        'is_excise_applicable',
        'default_unit',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'is_excise_applicable' => 'boolean',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    public const DEFAULT_OPTIONS = [
        'liquor' => 'IMFL / Imported Spirits (Whisky, Brandy, Rum, Vodka)',
        'beer_wine' => 'Beer, Wine & Cider',
        'beverages' => 'Non-Alcoholic Beverages & Mixers',
        'tobacco' => 'Tobacco & Cigars',
        'food_raw' => 'Kitchen Raw Ingredients',
        'consumables' => 'General Club Supplies / Amenities',
        'rooms' => 'Rooms & Linen Consumables',
        'sports' => 'Sports & Court Consumables',
        'halls' => 'Hall & Banquet Supplies',
    ];

    public const DEFAULT_EXCISE_CODES = ['liquor', 'beer_wine'];

    protected static function booted(): void
    {
        static::saved(fn () => static::clearCache());
        static::deleted(fn () => static::clearCache());
    }

    public static function clearCache(): void
    {
        Cache::forget('club_taxonomy.inventory_categories.all');
    }

    /**
     * @return array<string, string>
     */
    public static function optionsMap(?string $includeCode = null, bool $includeInactive = false): array
    {
        try {
            if (! Schema::hasTable('inventory_categories')) {
                return static::DEFAULT_OPTIONS;
            }

            $rows = Cache::remember('club_taxonomy.inventory_categories.all', 300, function () {
                return static::query()
                    ->orderBy('sort_order')
                    ->orderBy('name')
                    ->get(['code', 'name', 'department_code', 'is_excise_applicable', 'default_unit', 'is_active'])
                    ->map(fn ($c) => [
                        'code' => (string) $c->code,
                        'name' => (string) $c->name,
                        'department_code' => $c->department_code,
                        'is_excise_applicable' => (bool) $c->is_excise_applicable,
                        'default_unit' => $c->default_unit,
                        'is_active' => (bool) $c->is_active,
                    ])
                    ->all();
            });

            $map = [];
            foreach ($rows as $row) {
                if ($includeInactive || $row['is_active'] || ($includeCode !== null && $row['code'] === $includeCode)) {
                    $map[$row['code']] = $row['name'];
                }
            }

            if ($includeCode !== null && $includeCode !== '' && ! isset($map[$includeCode])) {
                $map[$includeCode] = static::DEFAULT_OPTIONS[$includeCode] ?? ucwords(str_replace('_', ' ', $includeCode));
            }

            return ! empty($map) ? $map : static::DEFAULT_OPTIONS;
        } catch (\Throwable) {
            return static::DEFAULT_OPTIONS;
        }
    }

    /**
     * @return list<string>
     */
    public static function exciseApplicableCodes(): array
    {
        try {
            if (! Schema::hasTable('inventory_categories')) {
                return static::DEFAULT_EXCISE_CODES;
            }

            $codes = static::query()
                ->where('is_excise_applicable', true)
                ->pluck('code')
                ->map(fn ($c) => (string) $c)
                ->all();

            return ! empty($codes) ? $codes : static::DEFAULT_EXCISE_CODES;
        } catch (\Throwable) {
            return static::DEFAULT_EXCISE_CODES;
        }
    }

    public static function isExciseCode(?string $code): bool
    {
        if ($code === null || trim($code) === '') {
            return false;
        }

        return in_array(trim($code), static::exciseApplicableCodes(), true);
    }
}
