<?php

namespace App\Domain\Access\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccessBridge extends Model
{
    use HasFactory;

    protected $fillable = [
        'bridge_code',
        'name',
        'adapter_driver',
        'token_hash',
        'allowed_facility_ids',
        'offline_max_duration_minutes',
        'is_active',
        'last_seen_at',
        'last_snapshot_at',
        'notes',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'allowed_facility_ids' => 'array',
        'offline_max_duration_minutes' => 'integer',
        'is_active' => 'boolean',
        'last_seen_at' => 'datetime',
        'last_snapshot_at' => 'datetime',
    ];

    public function devices(): HasMany
    {
        return $this->hasMany(DeviceMapping::class);
    }

    public function allowsFacilityId(int $facilityId): bool
    {
        $allowed = $this->allowed_facility_ids ?? [];

        return in_array($facilityId, array_map('intval', $allowed), true);
    }
}
