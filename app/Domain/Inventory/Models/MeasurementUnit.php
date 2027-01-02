<?php

namespace App\Domain\Inventory\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class MeasurementUnit extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'symbol',
        'decimal_places',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'decimal_places' => 'integer',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    public const DEFAULT_OPTIONS = [
        'ml' => 'Milliliters (ml) — Spirits & Draft',
        'bottle' => 'Bottles (Units) — Wine, Spirits, Champagne',
        'can' => 'Cans (Units) — Beer, Soda, Tonics',
        'pcs' => 'Pieces / Packets',
        'kg' => 'Kilograms (kg)',
        'gram' => 'Grams (g)',
        'litre' => 'Litres (L)',
        'portion' => 'Standard Portions',
        'box' => 'Boxes / Cases',
        'pack' => 'Packs / Bundles',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => static::clearCache());
        static::deleted(fn () => static::clearCache());
    }

    public static function clearCache(): void
    {
        Cache::forget('club_taxonomy.measurement_units.all');
    }

    /**
     * @return array<string, string>
     */
    public static function optionsMap(?string $includeCode = null, bool $includeInactive = false): array
    {
        try {
            if (! Schema::hasTable('measurement_units')) {
                return static::DEFAULT_OPTIONS;
            }

            $rows = Cache::remember('club_taxonomy.measurement_units.all', 300, function () {
                return static::query()
                    ->orderBy('sort_order')
                    ->orderBy('name')
                    ->get(['code', 'name', 'symbol', 'is_active'])
                    ->map(fn ($u) => [
                        'code' => (string) $u->code,
                        'name' => (string) $u->name,
                        'symbol' => $u->symbol,
                        'is_active' => (bool) $u->is_active,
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
                $map[$includeCode] = static::DEFAULT_OPTIONS[$includeCode] ?? $includeCode;
            }

            return ! empty($map) ? $map : static::DEFAULT_OPTIONS;
        } catch (\Throwable) {
            return static::DEFAULT_OPTIONS;
        }
    }
}
