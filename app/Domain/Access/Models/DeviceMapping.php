<?php

namespace App\Domain\Access\Models;

use App\Domain\Tariff\Models\Facility;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceMapping extends Model
{
    use HasFactory;

    protected $fillable = [
        'access_bridge_id',
        'device_identifier',
        'device_type',
        'auth_method',
        'facility_code',
        'facility_id',
        'name',
        'vendor_brand',
        'vendor_model',
        'is_active',
        'supports_single_use_sync',
        'last_heartbeat_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'supports_single_use_sync' => 'boolean',
        'last_heartbeat_at' => 'datetime',
    ];

    public function bridge(): BelongsTo
    {
        return $this->belongsTo(AccessBridge::class, 'access_bridge_id');
    }

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }
}
