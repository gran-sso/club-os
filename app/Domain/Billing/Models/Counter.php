<?php

namespace App\Domain\Billing\Models;

use App\Domain\Tariff\Models\Department;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Counter extends Model
{
    use HasFactory;

    public const MODE_STANDARD = 'standard_pos';
    public const MODE_BAR_TABLE_GRID = 'bar_table_grid';

    protected $fillable = [
        'code',
        'name',
        'department_id',
        'pos_mode',
        'table_labels',
        'is_active',
    ];

    protected $casts = [
        'table_labels' => 'array',
        'is_active' => 'boolean',
    ];

    public function isBarTableGrid(): bool
    {
        return ($this->pos_mode ?? self::MODE_STANDARD) === self::MODE_BAR_TABLE_GRID;
    }

    /**
     * Configured bar table names/numbers for Bar Table Grid mode.
     *
     * @return array<int, string>
     */
    public function getConfiguredTables(): array
    {
        $raw = is_array($this->table_labels) ? $this->table_labels : [];

        $cleaned = collect($raw)
            ->map(fn ($label) => trim((string) $label))
            ->filter(fn (string $label) => $label !== '')
            ->unique()
            ->values()
            ->all();

        if (! empty($cleaned)) {
            return $cleaned;
        }

        return collect(range(1, 12))
            ->map(fn (int $n): string => "Table {$n}")
            ->all();
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    public function currentOpenShift(): ?Shift
    {
        return $this->shifts()->where('status', 'open')->first();
    }
}
