<?php

namespace App\Domain\Access\Models;

use App\Domain\Facility\Models\FacilityUsage;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\Person;
use App\Domain\Tariff\Models\Facility;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccessAuthorization extends Model
{
    use HasFactory;

    public const OUTCOME_ISSUED = 'issued';
    public const OUTCOME_GRANTED = 'granted';
    public const OUTCOME_GATE_FAILED = 'gate_failed';
    public const OUTCOME_UNKNOWN = 'outcome_unknown';
    public const OUTCOME_EXPIRED = 'expired';
    public const OUTCOME_REVERSED = 'reversed';

    protected $fillable = [
        'authorization_code',
        'facility_usage_id',
        'facility_id',
        'facility_code',
        'person_id',
        'member_id',
        'guest_pass_id',
        'device_mapping_id',
        'card_number',
        'biometric_user_id',
        'outcome',
        'expires_at',
        'consumed_at',
        'retry_count',
        'failure_reason',
        'idempotency_key',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
        'retry_count' => 'integer',
    ];

    public function facilityUsage(): BelongsTo
    {
        return $this->belongsTo(FacilityUsage::class);
    }

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function guestPass(): BelongsTo
    {
        return $this->belongsTo(GuestPass::class);
    }

    public function deviceMapping(): BelongsTo
    {
        return $this->belongsTo(DeviceMapping::class);
    }

    public function isSingleUseAvailable(): bool
    {
        return in_array($this->outcome, [self::OUTCOME_ISSUED, self::OUTCOME_GATE_FAILED], true)
            && $this->consumed_at === null
            && $this->expires_at->isFuture();
    }
}
