<?php

namespace App\Domain\Facility\Models;

use App\Domain\Billing\Models\Bill;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoomFolioCharge extends Model
{
    use HasFactory;

    protected $table = 'room_folio_charges';

    protected $fillable = [
        'room_reservation_id',
        'bill_id',
        'department_code',
        'description',
        'amount_paise',
        'status',
        'posted_by_user_id',
        'settled_at',
    ];

    protected $casts = [
        'room_reservation_id' => 'integer',
        'bill_id' => 'integer',
        'amount_paise' => 'integer',
        'posted_by_user_id' => 'integer',
        'settled_at' => 'datetime',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(RoomReservation::class, 'room_reservation_id');
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class, 'bill_id');
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by_user_id');
    }
}
