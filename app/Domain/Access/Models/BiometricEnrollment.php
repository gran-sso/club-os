<?php

namespace App\Domain\Access\Models;

use App\Domain\Membership\Models\Person;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BiometricEnrollment extends Model
{
    use HasFactory;

    protected $fillable = [
        'person_id',
        'device_user_id',
        'auth_method',
        'device_mapping_id',
        'is_active',
        'enrolled_at',
        'notes',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'enrolled_at' => 'datetime',
    ];

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function deviceMapping(): BelongsTo
    {
        return $this->belongsTo(DeviceMapping::class);
    }
}
