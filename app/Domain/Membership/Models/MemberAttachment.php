<?php

namespace App\Domain\Membership\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemberAttachment extends Model
{
    use HasFactory;

    protected $fillable = [
        'member_id',
        'title',
        'category',
        'file_path',
        'original_filename',
        'mime_type',
        'file_size_bytes',
        'notes',
        'uploaded_by_user_id',
    ];

    protected $casts = [
        'file_size_bytes' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (MemberAttachment $attachment) {
            if (empty($attachment->uploaded_by_user_id) && auth()->check()) {
                $attachment->uploaded_by_user_id = auth()->id();
            }
            if (empty($attachment->original_filename) && ! empty($attachment->file_path)) {
                $attachment->original_filename = basename($attachment->file_path);
            }
        });
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function getCategoryLabelAttribute(): string
    {
        return match ($this->category) {
            'kyc' => 'Identity / KYC',
            'application' => 'Application / Form',
            'legal' => 'Legal / Committee NOC',
            'family' => 'Family / Dependent Proof',
            'medical' => 'Medical / Fitness',
            'corporate' => 'Corporate Authorization',
            default => 'General Attachment',
        };
    }

    public function getFormattedSizeAttribute(): string
    {
        $bytes = (int) ($this->file_size_bytes ?? 0);
        if ($bytes <= 0) {
            return '—';
        }
        if ($bytes < 1024) {
            return "{$bytes} B";
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' KB';
        }

        return round($bytes / 1048576, 2) . ' MB';
    }
}
