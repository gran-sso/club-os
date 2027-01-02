<?php

namespace App\Domain\Facility\Models;

use App\Domain\Tariff\Models\Facility;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HousekeepingLog extends Model
{
    use HasFactory;

    protected $table = 'housekeeping_logs';

    protected $fillable = [
        'facility_id',
        'room_reservation_id',
        'action',
        'status_before',
        'status_after',
        'checklist',
        'notes',
        'performed_by_user_id',
        'performed_at',
    ];

    protected $casts = [
        'facility_id' => 'integer',
        'room_reservation_id' => 'integer',
        'checklist' => 'array',
        'performed_by_user_id' => 'integer',
        'performed_at' => 'datetime',
    ];

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class, 'facility_id');
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(RoomReservation::class, 'room_reservation_id');
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by_user_id');
    }
}
