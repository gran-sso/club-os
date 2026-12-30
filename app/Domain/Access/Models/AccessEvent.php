<?php

namespace App\Domain\Access\Models;

use App\Domain\Facility\Models\FacilityUsage;
use App\Domain\Membership\Models\Person;
use App\Domain\Tariff\Models\Facility;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccessEvent extends Model
{
    use HasFactory;

    protected $fillable = [
        'person_id',
        'guest_pass_id',
        'facility_id',
        'facility_usage_id',
        'access_authorization_id',
        'card_number',
        'facility_code',
        'event_type',
        'reason',
        'device_id',
        'sync_source',
        'external_event_id',
        'recorded_at',
    ];

    protected $casts = [
        'recorded_at' => 'datetime',
    ];

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function guestPass(): BelongsTo
    {
        return $this->belongsTo(GuestPass::class);
    }

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }

    public function facilityUsage(): BelongsTo
    {
        return $this->belongsTo(FacilityUsage::class);
    }

    public function authorization(): BelongsTo
    {
        return $this->belongsTo(AccessAuthorization::class, 'access_authorization_id');
    }
}
