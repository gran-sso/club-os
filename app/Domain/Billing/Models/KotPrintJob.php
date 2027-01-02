<?php

namespace App\Domain\Billing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KotPrintJob extends Model
{
    use HasFactory;

    protected $table = 'kot_print_jobs';

    protected $fillable = [
        'job_number',
        'ticket_type',
        'printer_station_id',
        'pos_held_tab_id',
        'shift_id',
        'waiter_id',
        'round_number',
        'table_identifier',
        'customer_name',
        'customer_identifier',
        'waiter_name',
        'counter_name',
        'notes',
        'items',
        'rendered_text',
        'escpos_base64',
        'prep_status',
        'print_status',
        'idempotency_key',
        'attempts',
        'last_error',
        'dispatched_at',
        'printed_at',
        'prepared_at',
        'created_by_user_id',
    ];

    protected $casts = [
        'items' => 'array',
        'round_number' => 'integer',
        'attempts' => 'integer',
        'dispatched_at' => 'datetime',
        'printed_at' => 'datetime',
        'prepared_at' => 'datetime',
    ];

    public function station(): BelongsTo
    {
        return $this->belongsTo(PrinterStation::class, 'printer_station_id');
    }

    public function tab(): BelongsTo
    {
        return $this->belongsTo(PosHeldTab::class, 'pos_held_tab_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'shift_id');
    }

    public function waiter(): BelongsTo
    {
        return $this->belongsTo(Waiter::class, 'waiter_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
