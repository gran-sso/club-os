<?php

namespace App\Domain\Tariff\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class TaxSlab extends Model
{
    use HasFactory;

    protected $fillable = [
        'rate_percent',
        'label',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'rate_percent' => 'float',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    public const DEFAULT_OPTIONS = [
        '0.00' => '0% (Nil / Exempted / Member Subscriptions)',
        '5.00' => '5% (Restaurant Food Services)',
        '12.00' => '12% (Accommodation / Standard Services)',
        '18.00' => '18% (Standard Club Services / Bar Pegs / Guest Passes)',
        '28.00' => '28% (Luxury / Specific Goods)',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => static::clearCache());
        static::deleted(fn () => static::clearCache());
    }

    public static function clearCache(): void
    {
        Cache::forget('club_taxonomy.tax_slabs.all');
    }

    /**
     * @return array<string, string>
     */
    public static function optionsMap(mixed $includeRate = null, bool $compactKeys = false): array
    {
        try {
            if (! Schema::hasTable('tax_slabs')) {
                return static::formatMap(static::DEFAULT_OPTIONS, $compactKeys);
            }

            $rows = Cache::remember('club_taxonomy.tax_slabs.all', 300, function () {
                return static::query()
                    ->orderBy('sort_order')
                    ->orderBy('rate_percent')
                    ->get(['rate_percent', 'label', 'is_active'])
                    ->map(fn ($s) => [
                        'rate_percent' => number_format((float) $s->rate_percent, 2, '.', ''),
                        'label' => (string) $s->label,
                        'is_active' => (bool) $s->is_active,
                    ])
                    ->all();
            });

            $includeFormatted = $includeRate !== null && $includeRate !== ''
                ? number_format((float) $includeRate, 2, '.', '')
                : null;

            $map = [];
            foreach ($rows as $row) {
                if ($row['is_active'] || ($includeFormatted !== null && $row['rate_percent'] === $includeFormatted)) {
                    $key = $compactKeys
                        ? (fmod((float) $row['rate_percent'], 1.0) === 0.0 ? (string) ((int) ((float) $row['rate_percent'])) : (string) ((float) $row['rate_percent']))
                        : $row['rate_percent'];
                    $map[$key] = $row['label'];
                }
            }

            if ($includeFormatted !== null) {
                $key = $compactKeys
                    ? (fmod((float) $includeFormatted, 1.0) === 0.0 ? (string) ((int) ((float) $includeFormatted)) : (string) ((float) $includeFormatted))
                    : $includeFormatted;
                if (! isset($map[$key])) {
                    $map[$key] = ((float) $includeFormatted) . '% Tax';
                }
            }

            return ! empty($map) ? $map : static::formatMap(static::DEFAULT_OPTIONS, $compactKeys);
        } catch (\Throwable) {
            return static::formatMap(static::DEFAULT_OPTIONS, $compactKeys);
        }
    }

    /**
     * @param  array<string, string>  $options
     * @return array<string, string>
     */
    private static function formatMap(array $options, bool $compactKeys): array
    {
        if (! $compactKeys) {
            return $options;
        }

        $out = [];
        foreach ($options as $rate => $label) {
            $k = fmod((float) $rate, 1.0) === 0.0 ? (string) ((int) ((float) $rate)) : (string) ((float) $rate);
            $out[$k] = $label;
        }

        return $out;
    }
}
