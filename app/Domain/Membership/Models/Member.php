<?php

namespace App\Domain\Membership\Models;

use App\Domain\Billing\Models\Bill;
use App\Domain\Facility\Models\CourtBooking;
use App\Domain\Facility\Models\FacilitySubscription;
use App\Domain\Facility\Models\RoomReservation;
use App\Domain\Prepaid\Models\WalletAccount;
use App\Domain\Shared\Enums\MemberStatus;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class Member extends Model implements AuthenticatableContract
{
    use HasFactory, Authenticatable;

    protected $fillable = [
        'membership_number',
        'person_id',
        'membership_category_id',
        'status',
        'fee_status',
        'last_fee_paid_at',
        'last_fee_receipt_number',
        'admission_fee_status',
        'admission_fee_paise',
        'admission_fee_paid_paise',
        'admission_fee_receipt_number',
        'admission_fee_paid_at',
        'admission_fee_due_date',
        'password',
        'last_login_at',
        'joined_at',
        'valid_until',
        'proposer_member_id',
        'seconder_member_id',
        'wedding_anniversary',
        'vehicle_numbers',
        'committee_role',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'status' => MemberStatus::class,
        'joined_at' => 'date',
        'valid_until' => 'date',
        'wedding_anniversary' => 'date',
        'last_login_at' => 'datetime',
        'last_fee_paid_at' => 'datetime',
        'admission_fee_paise' => 'integer',
        'admission_fee_paid_paise' => 'integer',
        'admission_fee_paid_at' => 'datetime',
        'admission_fee_due_date' => 'date',
    ];

    protected static function booted(): void
    {
        static::creating(function (Member $member) {
            if ($member->valid_until && empty($member->fee_status)) {
                $member->fee_status = 'paid';
            }
            if ($member->valid_until && empty($member->admission_fee_status)) {
                $member->admission_fee_status = 'paid';
            }
        });

        static::deleting(function (Member $member) {
            // 1. Guard against non-zero prepaid wallet balance
            if ($member->wallet && $member->wallet->balance_paise > 0) {
                $formatted = number_format($member->wallet->balance_paise / 100, 2);
                throw new \DomainException("Cannot delete Member #{$member->membership_number}: Account holds an unrefunded prepaid balance of ₹{$formatted}. Unused prepaid deposits must be refunded or liquidated before account removal.");
            }

            // 2. Guard against financial transaction history in wallet
            if ($member->wallet && $member->wallet->transactions()->exists()) {
                throw new \DomainException("Cannot delete Member #{$member->membership_number}: Member has an immutable financial transaction history on the prepaid ledger. Member master records with financial history cannot be deleted; transition status to 'Resigned' or 'Terminated'.");
            }

            // 3. Guard against historical bills and tax invoices
            if ($member->bills()->exists()) {
                throw new \DomainException("Cannot delete Member #{$member->membership_number}: Member is associated with historical club bills. Audited financial sales cannot be orphaned; transition status to 'Resigned' or 'Suspended'.");
            }

            // 4. Guard against court bookings, room reservations, or facility subscriptions
            if ($member->courtBookings()->exists()) {
                throw new \DomainException("Cannot delete Member #{$member->membership_number}: Active or historical badminton court bookings exist.");
            }
            if ($member->subscriptions()->exists()) {
                throw new \DomainException("Cannot delete Member #{$member->membership_number}: Active or historical facility subscriptions exist.");
            }
            if ($member->roomReservations()->exists()) {
                throw new \DomainException("Cannot delete Member #{$member->membership_number}: Accommodation room reservations exist.");
            }

            // 5. Clean up polymorphic entities if member is pristine (zero history)
            if ($member->wallet) {
                $member->wallet->delete();
            }
            $member->cards()->delete();
        });
    }

    /**
     * Transition member lifecycle status safely, blocking access cards when departing.
     */
    public function transitionStatus(MemberStatus|string $status, ?string $reason = null): void
    {
        $newStatus = $status instanceof MemberStatus ? $status : MemberStatus::from($status);
        $this->update(['status' => $newStatus]);

        if (!$newStatus->canAccess()) {
            $this->cards()->where('status', 'active')->update([
                'status' => 'blocked',
                'blocked_at' => now(),
                'notes' => $reason ?: "Blocked automatically due to member status transition to '{$newStatus->value}'",
            ]);
        }
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MembershipCategory::class, 'membership_category_id');
    }

    public function proposerMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'proposer_member_id');
    }

    public function seconderMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'seconder_member_id');
    }

    public function getDisplayNameWithTitleAttribute(): string
    {
        return $this->person?->full_name_with_title ?? $this->name;
    }

    public function getTitleAttribute(): ?string
    {
        return $this->person?->title;
    }

    public function getProfessionAttribute(): ?string
    {
        return $this->person?->profession;
    }

    public function getDesignationAttribute(): ?string
    {
        return $this->person?->designation;
    }

    public function getOrganizationAttribute(): ?string
    {
        return $this->person?->organization;
    }

    public function getBloodGroupAttribute(): ?string
    {
        return $this->person?->blood_group;
    }

    public function getFormattedAddressAttribute(): string
    {
        return $this->person?->formatted_address ?? '';
    }

    public function dependents(): HasMany
    {
        return $this->hasMany(Dependent::class);
    }

    public function committeeNotes(): HasMany
    {
        return $this->hasMany(MemberNote::class)->latest();
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(MemberAttachment::class)->latest();
    }

    public function admissionInstallments(): HasMany
    {
        return $this->hasMany(MemberAdmissionInstallment::class)->latest('paid_at');
    }

    public function lockers(): HasMany
    {
        return $this->hasMany(\App\Domain\Facility\Models\Locker::class, 'assigned_member_id');
    }

    public function cards(): MorphMany
    {
        return $this->morphMany(Card::class, 'cardable');
    }

    public function activeCard(): MorphOne
    {
        return $this->morphOne(Card::class, 'cardable')->where('status', 'active');
    }

    public function wallet(): MorphOne
    {
        return $this->morphOne(WalletAccount::class, 'walletable');
    }

    public function getWalletBalancePaiseAttribute(): int
    {
        return (int) ($this->wallet?->balance_paise ?? 0);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(FacilitySubscription::class);
    }

    public function courtBookings(): HasMany
    {
        return $this->hasMany(CourtBooking::class, 'member_id');
    }

    public function roomReservations(): HasMany
    {
        return $this->hasMany(RoomReservation::class, 'sponsor_member_id');
    }

    public function bills(): MorphMany
    {
        return $this->morphMany(Bill::class, 'customer');
    }

    public function sponsoredGuests(): MorphMany
    {
        return $this->morphMany(\App\Domain\Access\Models\Guest::class, 'sponsor');
    }

    public function canAccessPanel(\Filament\Panel $panel): bool
    {
        return false;
    }

    public function getNameAttribute(): string
    {
        return $this->person ? $this->person->full_name : $this->membership_number;
    }

    public function getPhoneAttribute(): ?string
    {
        return $this->person?->phone;
    }

    public function getEmailAttribute(): ?string
    {
        return $this->person?->email;
    }

    public function getPhotoPathAttribute(): ?string
    {
        return $this->person?->photo_path;
    }

    public function getPhotoUrlAttribute(): ?string
    {
        if (empty($this->photo_path)) {
            return null;
        }

        return route('members.documents.show', [
            'member' => $this->id,
            'filename' => 'photo',
            'v' => substr(md5((string) $this->photo_path), 0, 8),
        ]);
    }

    public function getPortalPhotoUrlAttribute(): ?string
    {
        if (empty($this->photo_path)) {
            return null;
        }

        return route('member.photo', [
            'v' => substr(md5((string) $this->photo_path), 0, 8),
        ]);
    }

    public function getIdProofPathAttribute(): ?string
    {
        return $this->person?->id_proof_path;
    }

    public function getApplicationFormPathAttribute(): ?string
    {
        return $this->person?->application_form_path;
    }

    public function getAdmissionFeeTargetPaiseAttribute(): int
    {
        if ($this->admission_fee_status === 'waived') {
            return 0;
        }

        $explicit = (int) ($this->admission_fee_paise ?? 0);

        return $explicit > 0 ? $explicit : (int) ($this->category?->admission_fee_paise ?? 0);
    }

    public function getAdmissionFeePaidAmountPaiseAttribute(): int
    {
        $paid = (int) ($this->admission_fee_paid_paise ?? 0);
        if ($paid > 0) {
            return $paid;
        }

        if ($this->admission_fee_status === 'paid') {
            return $this->admission_fee_target_paise;
        }

        return 0;
    }

    public function getAdmissionFeeBalancePaiseAttribute(): int
    {
        if ($this->admission_fee_status === 'waived') {
            return 0;
        }

        return max(0, $this->admission_fee_target_paise - $this->admission_fee_paid_amount_paise);
    }

    public function hasPaidAdmissionFee(): bool
    {
        if ($this->admission_fee_status === 'waived') {
            return true;
        }

        if ($this->admission_fee_status === 'partial') {
            return false;
        }

        if ($this->admission_fee_status === 'paid') {
            return $this->admission_fee_balance_paise === 0;
        }

        // Legacy onboarded members with valid_until established and fee_status paid
        if ($this->valid_until && $this->fee_status !== 'pending' && $this->admission_fee_status !== 'pending') {
            return $this->admission_fee_balance_paise === 0;
        }

        return false;
    }

    public function isAdmissionFeePending(): bool
    {
        if ($this->admission_fee_status === 'waived') {
            return false;
        }

        if ($this->admission_fee_target_paise === 0) {
            return false;
        }

        if ($this->admission_fee_balance_paise > 0) {
            return true;
        }

        return in_array($this->admission_fee_status, ['pending', 'partial'], true) && ! $this->hasPaidAdmissionFee();
    }

    public function isAdmissionFeeOverdue(): bool
    {
        if ($this->admission_fee_balance_paise <= 0) {
            return false;
        }

        if ($this->admission_fee_due_date !== null) {
            return $this->admission_fee_due_date->endOfDay()->lt(now());
        }

        return in_array($this->admission_fee_status, ['pending', 'partial'], true);
    }

    /**
     * Evaluate AGM voting eligibility considering standing, category rights, and dues/admission arrears.
     *
     * @return array{eligible: bool, reasons: array<int, string>}
     */
    public function isEligibleToVote(): array
    {
        $reasons = [];

        if ($this->status !== MemberStatus::ACTIVE) {
            $reasons[] = 'Membership status is ' . ucfirst((string) ($this->status?->value ?? $this->status));
        }

        if (! ($this->category?->has_voting_rights ?? false)) {
            $reasons[] = 'Category (' . ($this->category?->name ?? 'Standard') . ') does not carry voting rights';
        }

        if ($this->admission_fee_balance_paise > 0) {
            $reasons[] = 'Admission fee balance overdue (₹' . number_format($this->admission_fee_balance_paise / 100, 2) . ')';
        }

        if ($this->fee_status === 'pending' || ($this->valid_until !== null && $this->valid_until->endOfDay()->lt(now()))) {
            $reasons[] = 'Annual subscription dues pending/expired';
        }

        return [
            'eligible' => empty($reasons),
            'reasons' => $reasons,
        ];
    }

    public function hasPaidFee(): bool
    {
        return $this->fee_status === 'paid';
    }

    public function isFeePending(): bool
    {
        return $this->fee_status === 'pending';
    }

    public function isActive(?\Carbon\CarbonInterface $onDate = null): bool
    {
        if ($this->status !== MemberStatus::ACTIVE) {
            return false;
        }

        $date = $onDate ?? now();

        if ($this->valid_until !== null && $this->valid_until->endOfDay()->lt($date)) {
            return false;
        }

        return true;
    }
}
