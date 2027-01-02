<?php

namespace App\Domain\Finance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalReversal extends Model
{
    use HasFactory;

    protected $table = 'journal_reversals';

    protected $fillable = [
        'original_journal_header_id',
        'reversal_journal_header_id',
        'reason',
        'reversed_by_user_id',
        'reversed_at',
    ];

    protected $casts = [
        'reversed_at' => 'datetime',
    ];

    public function originalJournal(): BelongsTo
    {
        return $this->belongsTo(JournalHeader::class, 'original_journal_header_id');
    }

    public function reversalJournal(): BelongsTo
    {
        return $this->belongsTo(JournalHeader::class, 'reversal_journal_header_id');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by_user_id');
    }
}
