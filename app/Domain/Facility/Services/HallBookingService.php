<?php

namespace App\Domain\Facility\Services;

use App\Domain\Access\Models\Guest;
use App\Domain\Billing\Models\Bill;
use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Facility\Exceptions\FacilityNotReadyException;
use App\Domain\Facility\Exceptions\PaymentRequiredException;
use App\Domain\Facility\Exceptions\SlotUnavailableException;
use App\Domain\Facility\Models\FacilityMaintenanceBlock;
use App\Domain\Facility\Models\HallBooking;
use App\Domain\Finance\Services\PeriodClosingService;
use App\Domain\Membership\Models\AffiliatedMember;
use App\Domain\Membership\Models\Member;
use App\Domain\Prepaid\Models\WalletAccount;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Exceptions\InsufficientFundsException;
use App\Domain\Shared\Exceptions\ShiftNotOpenException;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Shared\Services\AuditLogService;
use App\Domain\Shared\Services\BusinessDateService;
use App\Domain\Tariff\Models\Facility;
use App\Domain\Tariff\Models\Tariff;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class HallBookingService
{
    public function __construct(
        protected BillingService $billingService,
        protected AuditLogService $auditLogService
    ) {}

    /**
     * Resolve standard session preset start/end times or validate a custom window.
     *
     * @return array{session_type: string, start_time: string, end_time: string}
     */
    public function resolveSessionWindow(string $sessionType, ?string $customStart = null, ?string $customEnd = null): array
    {
        $presets = SystemSetting::hallSessionPresets();
        $fmt = static fn (string $hhmm): string => strlen($hhmm) === 5 ? "{$hhmm}:00" : $hhmm;

        return match ($sessionType) {
            HallBooking::SESSION_MORNING => [
                'session_type' => HallBooking::SESSION_MORNING,
                'start_time' => $fmt($presets['morning']['start_time']),
                'end_time' => $fmt($presets['morning']['end_time']),
            ],
            HallBooking::SESSION_EVENING => [
                'session_type' => HallBooking::SESSION_EVENING,
                'start_time' => $fmt($presets['evening']['start_time']),
                'end_time' => $fmt($presets['evening']['end_time']),
            ],
            HallBooking::SESSION_FULL_DAY => [
                'session_type' => HallBooking::SESSION_FULL_DAY,
                'start_time' => $fmt($presets['full_day']['start_time']),
                'end_time' => $fmt($presets['full_day']['end_time']),
            ],
            HallBooking::SESSION_CUSTOM => $this->normalizeCustomWindow($customStart, $customEnd),
            default => throw new InvalidArgumentException("Unsupported hall session type '{$sessionType}'."),
        };
    }

    /**
     * Reserve an event hall with atomic overlap protection, maintenance check,
     * and mandatory Zero-Credit upfront advance deposit (or full upfront payment).
     *
     * @param  array<int, array{label: string, amount_paise: int}>  $extrasItems
     */
    public function bookHall(
        Facility $hall,
        string $eventDate,
        string $sessionType,
        string $eventTitle,
        ?Member $member = null,
        ?Guest $guest = null,
        ?Member $sponsorMember = null,
        ?string $customStart = null,
        ?string $customEnd = null,
        int $expectedGuests = 50,
        ?int $overrideBaseTariffPaise = null,
        array $extrasItems = [],
        ?float $overrideTaxPercent = null,
        ?int $depositPaise = null,
        TenderType $tenderType = TenderType::PREPAID,
        ?Shift $shift = null,
        ?User $user = null,
        ?string $idempotencyKey = null,
        bool $allowPast = false,
        ?string $notes = null,
        ?AffiliatedMember $affiliatedMember = null,
        ?string $tariffTier = null
    ): HallBooking {
        if ($hall->type !== 'hall') {
            throw new InvalidArgumentException("Facility {$hall->code} is not a hall / event venue.");
        }

        $window = $this->resolveSessionWindow($sessionType, $customStart, $customEnd);
        $date = Carbon::parse($eventDate)->startOfDay();
        $dateStr = $date->toDateString();
        $eventStart = Carbon::parse("{$dateStr} {$window['start_time']}");

        if (! $allowPast && $eventStart->isPast()) {
            throw new InvalidArgumentException("Cannot book a hall event for a past date/time ({$eventStart->format('d M Y, g:i A')}).");
        }

        $cleanTitle = trim($eventTitle);
        if ($cleanTitle === '') {
            throw new InvalidArgumentException('Event title (e.g., Wedding Reception, Birthday Function) is required.');
        }

        if ($expectedGuests <= 0) {
            throw new InvalidArgumentException('Expected guest count must be greater than zero.');
        }

        if (! $member && ! $guest && ! $affiliatedMember) {
            throw new InvalidArgumentException('A club member, affiliated club member, or sponsored guest must be attached to the hall booking.');
        }

        $key = $idempotencyKey ?: ('hb_' . $hall->id . '_' . $dateStr . '_' . $window['session_type'] . '_' . Str::uuid());

        return DB::transaction(function () use (
            $hall,
            $date,
            $dateStr,
            $window,
            $cleanTitle,
            $member,
            $guest,
            $affiliatedMember,
            $sponsorMember,
            $expectedGuests,
            $overrideBaseTariffPaise,
            $extrasItems,
            $overrideTaxPercent,
            $depositPaise,
            $tenderType,
            $shift,
            $user,
            $key,
            $notes,
            $tariffTier
        ) {
            $existing = HallBooking::where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing) {
                return $existing->fresh(['facility', 'member.person', 'guest.person', 'affiliatedMember.person', 'affiliatedMember.club', 'sponsorMember.person', 'bill', 'balanceBill']);
            }

            /** @var Facility $lockedHall */
            $lockedHall = Facility::with(['defaultTariff', 'affiliatedTariff', 'guestTariff'])->whereKey($hall->id)->lockForUpdate()->firstOrFail();
            if (! $lockedHall->is_active) {
                throw new FacilityNotReadyException("Hall {$lockedHall->name} is currently inactive.");
            }

            if ($expectedGuests > (int) $lockedHall->capacity) {
                throw new InvalidArgumentException("Expected guests ({$expectedGuests}) exceeds {$lockedHall->name} capacity ({$lockedHall->capacity}).");
            }

            // Validate member / affiliated member / sponsor standing
            $lockedMember = $member ? Member::with('wallet')->whereKey($member->id)->lockForUpdate()->firstOrFail() : null;
            if ($lockedMember && ! $lockedMember->isActive($date)) {
                throw new UnauthorizedActionException("Member #{$lockedMember->membership_number} club membership is inactive or expired for {$dateStr}.");
            }

            $lockedAffiliated = $affiliatedMember ? AffiliatedMember::with(['person', 'club'])->whereKey($affiliatedMember->id)->lockForUpdate()->firstOrFail() : null;
            if ($lockedAffiliated && (! $lockedAffiliated->is_verified || ($lockedAffiliated->valid_until !== null && $lockedAffiliated->valid_until->lt($date)))) {
                throw new UnauthorizedActionException("Affiliated member #{$lockedAffiliated->home_membership_number} verification has expired or is pending for {$dateStr}.");
            }

            $lockedSponsor = $sponsorMember
                ? Member::with('wallet')->whereKey($sponsorMember->id)->lockForUpdate()->firstOrFail()
                : ($guest?->sponsor instanceof Member ? Member::with('wallet')->whereKey($guest->sponsor->id)->lockForUpdate()->first() : null);

            if ($guest && ! $lockedSponsor && ! ($guest->sponsor)) {
                throw new UnauthorizedActionException('Guest hall bookings require an eligible sponsoring member.');
            }
            if ($lockedSponsor && ! $lockedSponsor->isActive($date)) {
                throw new UnauthorizedActionException("Sponsoring member #{$lockedSponsor->membership_number} is inactive or expired for {$dateStr}.");
            }

            // Check maintenance block
            $inMaintenance = FacilityMaintenanceBlock::where('facility_id', $lockedHall->id)
                ->where('status', 'active')
                ->where('start_date', '<=', $dateStr)
                ->where('end_date', '>', $dateStr)
                ->lockForUpdate()
                ->exists();

            if ($inMaintenance) {
                throw new SlotUnavailableException("Hall {$lockedHall->name} is blocked for maintenance on {$dateStr}.");
            }

            // Check atomic interval overlap [start_time, end_time) on event_date
            $overlap = HallBooking::where('facility_id', $lockedHall->id)
                ->where('event_date', $dateStr)
                ->whereIn('status', ['confirmed', 'completed', 'no_show'])
                ->where('start_time', '<', $window['end_time'])
                ->where('end_time', '>', $window['start_time'])
                ->lockForUpdate()
                ->exists();

            if ($overlap) {
                throw new SlotUnavailableException("Hall {$lockedHall->name} already has a conflicting booking on {$dateStr} during {$window['start_time']}–{$window['end_time']}.");
            }

            // Compute authoritative tier pricing (Member / Affiliated Member / Sponsored Guest)
            $resolvedTier = in_array($tariffTier ?? '', [
                Facility::TIER_MEMBER,
                Facility::TIER_AFFILIATED_MEMBER,
                Facility::TIER_GUEST,
            ], true)
                ? (string) $tariffTier
                : ($lockedAffiliated
                    ? Facility::TIER_AFFILIATED_MEMBER
                    : ($lockedMember ? Facility::TIER_MEMBER : Facility::TIER_GUEST));

            $tariff = $lockedHall->resolveTariffForTier($resolvedTier);
            $basePaise = $lockedHall->billing_mode === Facility::BILLING_FREE_WITH_MEMBERSHIP
                ? 0
                : max(0, $overrideBaseTariffPaise ?? (int) ($tariff?->rate_paise ?? 1500000));

            $cleanExtras = [];
            $extrasPaise = 0;
            foreach ($extrasItems as $extra) {
                $amt = max(0, (int) ($extra['amount_paise'] ?? 0));
                $lbl = trim((string) ($extra['label'] ?? 'Add-on'));
                if ($amt > 0 && $lbl !== '') {
                    $cleanExtras[] = ['label' => $lbl, 'amount_paise' => $amt];
                    $extrasPaise += $amt;
                }
            }

            $taxablePaise = $basePaise + $extrasPaise;
            $taxPercent = $taxablePaise > 0
                ? ($overrideTaxPercent ?? (float) ($tariff?->tax_percent ?? SystemSetting::get('hall_default_tax_percent', 18.0)))
                : 0.0;
            $taxPaise = (int) round(($taxablePaise * $taxPercent) / 100);
            $totalChargePaise = $taxablePaise + $taxPaise;

            $minPct = max(1, min(100, (int) SystemSetting::get('hall_min_advance_percent', 25)));
            $minRequiredDepositPaise = $totalChargePaise > 0
                ? max(1, (int) ceil(($totalChargePaise * $minPct) / 100))
                : 0;

            $effectiveDepositPaise = $depositPaise ?? $totalChargePaise;

            if ($totalChargePaise > 0 && $effectiveDepositPaise < $minRequiredDepositPaise) {
                throw new PaymentRequiredException(sprintf(
                    'Minimum %d%% confirmed advance deposit of ₹%.2f is required to confirm hall booking (Total: ₹%.2f).',
                    $minPct,
                    $minRequiredDepositPaise / 100,
                    $totalChargePaise / 100
                ));
            }

            if ($effectiveDepositPaise > $totalChargePaise) {
                throw new InvalidArgumentException('Advance deposit cannot exceed total hall booking charge.');
            }

            $billId = null;
            if ($effectiveDepositPaise > 0) {
                $payer = $lockedMember ?? $lockedAffiliated ?? $lockedSponsor ?? $guest;
                $bill = $this->settleHallPayment(
                    hall: $lockedHall,
                    customer: $payer,
                    amountPaise: $effectiveDepositPaise,
                    taxableFullPaise: $effectiveDepositPaise === $totalChargePaise ? $taxablePaise : null,
                    taxPercent: $effectiveDepositPaise === $totalChargePaise ? $taxPercent : 0.0,
                    tenderType: $tenderType,
                    shift: $shift,
                    user: $user,
                    idempotencyKey: "hb_adv_{$key}",
                    label: $effectiveDepositPaise === $totalChargePaise
                        ? "Hall Booking Full Settlement — {$lockedHall->name} ({$dateStr})"
                        : "Hall Booking Advance Deposit — {$lockedHall->name} ({$dateStr})",
                    tariffId: $tariff?->id,
                );
                $billId = $bill->id;
            }

            $booking = HallBooking::create([
                'booking_number' => 'HB-' . date('Ymd') . '-' . strtoupper(Str::random(6)),
                'facility_id' => $lockedHall->id,
                'member_id' => $lockedMember?->id,
                'guest_id' => $guest?->id,
                'affiliated_member_id' => $lockedAffiliated?->id,
                'sponsor_member_id' => $lockedSponsor?->id,
                'tariff_tier' => $resolvedTier,
                'applied_tariff_id' => $tariff?->id,
                'event_date' => $dateStr,
                'session_type' => $window['session_type'],
                'start_time' => $window['start_time'],
                'end_time' => $window['end_time'],
                'event_title' => $cleanTitle,
                'expected_guests' => $expectedGuests,
                'base_tariff_paise' => $basePaise,
                'extras_paise' => $extrasPaise,
                'tax_percent' => $taxPercent,
                'tax_paise' => $taxPaise,
                'total_charge_paise' => $totalChargePaise,
                'advance_paid_paise' => $effectiveDepositPaise,
                'paid_amount_paise' => $effectiveDepositPaise,
                'bill_id' => $billId,
                'status' => 'confirmed',
                'idempotency_key' => $key,
                'extras_breakdown' => $cleanExtras ?: null,
                'notes' => $notes,
                'created_by_user_id' => $user?->id ?? auth()->id(),
            ]);

            $this->auditLogService->log(
                category: 'facilities',
                action: 'hall.booked',
                description: "Booked {$lockedHall->name} ({$booking->booking_number}, {$booking->tariffTierLabel()}) on {$dateStr} ({$window['session_type']}) — Total ₹" . number_format($totalChargePaise / 100, 2) . ', Paid ₹' . number_format($effectiveDepositPaise / 100, 2),
                auditable: $booking
            );

            return $booking->fresh(['facility', 'member.person', 'guest.person', 'affiliatedMember.person', 'affiliatedMember.club', 'sponsorMember.person', 'bill']);
        });
    }

    /**
     * Collect remaining hall booking balance prior to event start/handover.
     */
    public function collectBalance(
        HallBooking $booking,
        int $amountPaise,
        TenderType $tenderType = TenderType::CASH,
        ?Shift $shift = null,
        ?User $user = null,
        ?string $idempotencyKey = null
    ): HallBooking {
        return DB::transaction(function () use ($booking, $amountPaise, $tenderType, $shift, $user, $idempotencyKey) {
            /** @var HallBooking $locked */
            $locked = HallBooking::with(['facility', 'member.wallet', 'affiliatedMember.club', 'guest.sponsor', 'sponsorMember.wallet'])
                ->whereKey($booking->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'confirmed') {
                throw new InvalidArgumentException("Cannot collect balance on {$locked->status} hall booking.");
            }

            $remaining = $locked->remainingBalancePaise();
            if ($remaining <= 0) {
                throw new InvalidArgumentException("Hall booking {$locked->booking_number} is already paid in full.");
            }

            if ($amountPaise <= 0 || $amountPaise > $remaining) {
                throw new InvalidArgumentException(sprintf(
                    'Payment amount must be between ₹0.01 and remaining balance ₹%.2f.',
                    $remaining / 100
                ));
            }

            $payer = $locked->member ?? $locked->affiliatedMember ?? $locked->sponsorMember ?? $locked->guest;
            $key = $idempotencyKey ?: ("hb_bal_{$locked->id}_" . Str::uuid());

            $bill = $this->settleHallPayment(
                hall: $locked->facility,
                customer: $payer,
                amountPaise: $amountPaise,
                taxableFullPaise: null,
                taxPercent: 0.0,
                tenderType: $tenderType,
                shift: $shift,
                user: $user,
                idempotencyKey: $key,
                label: "Hall Balance Settlement — {$locked->facility->name} ({$locked->booking_number})",
                tariffId: $locked->applied_tariff_id,
            );

            $locked->update([
                'paid_amount_paise' => $locked->paid_amount_paise + $amountPaise,
                'balance_bill_id' => $bill->id,
            ]);

            return $locked->fresh(['facility', 'member.person', 'guest.person', 'affiliatedMember.person', 'affiliatedMember.club', 'sponsorMember.person', 'bill', 'balanceBill']);
        });
    }

    /**
     * Hand over / start a confirmed hall event (strict Zero-Credit: requires 100% payment settled).
     */
    public function startEvent(HallBooking $booking, ?User $user = null): HallBooking
    {
        return DB::transaction(function () use ($booking) {
            /** @var HallBooking $locked */
            $locked = HallBooking::with('facility')->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'confirmed') {
                throw new InvalidArgumentException("Only confirmed hall bookings can be started (status: {$locked->status}).");
            }

            if (! $locked->facility->is_active) {
                throw new FacilityNotReadyException("Hall {$locked->facility->name} is currently inactive.");
            }

            $dateStr = $locked->event_date->toDateString();
            $inMaintenance = FacilityMaintenanceBlock::where('facility_id', $locked->facility_id)
                ->where('status', 'active')
                ->where('start_date', '<=', $dateStr)
                ->where('end_date', '>', $dateStr)
                ->lockForUpdate()
                ->exists();

            if ($inMaintenance) {
                throw new FacilityNotReadyException("Hall {$locked->facility->name} is under maintenance on {$dateStr}.");
            }

            if (! $locked->isFullyPaid()) {
                throw new PaymentRequiredException(sprintf(
                    'Cannot hand over hall keys until full balance of ₹%.2f is collected.',
                    $locked->remainingBalancePaise() / 100
                ));
            }

            $locked->update(['checked_in_at' => $locked->checked_in_at ?? now()]);

            $this->auditLogService->log(
                category: 'facilities',
                action: 'hall.started',
                description: "Hall handover completed for {$locked->facility->name} ({$locked->booking_number})",
                auditable: $locked
            );

            return $locked->fresh();
        });
    }

    /**
     * Complete a hall event once settled and finished.
     */
    public function completeEvent(HallBooking $booking, ?User $user = null): HallBooking
    {
        return DB::transaction(function () use ($booking) {
            /** @var HallBooking $locked */
            $locked = HallBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'confirmed') {
                throw new InvalidArgumentException("Only confirmed hall bookings can be marked completed.");
            }

            if (! $locked->isFullyPaid()) {
                throw new PaymentRequiredException('Cannot complete a hall booking with unpaid balance.');
            }

            $locked->update([
                'status' => 'completed',
                'checked_in_at' => $locked->checked_in_at ?? now(),
                'completed_at' => now(),
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Cancel a hall booking before handover; pre-event refunds require `refunds.approve`.
     */
    public function cancelBooking(
        HallBooking $booking,
        ?User $user = null,
        ?string $reason = null,
        bool $issueRefund = false
    ): HallBooking {
        return DB::transaction(function () use ($booking, $user, $reason, $issueRefund) {
            /** @var HallBooking $locked */
            $locked = HallBooking::with(['bill', 'balanceBill'])->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'cancelled') {
                return $locked;
            }

            if ($locked->checked_in_at !== null || $locked->status === 'completed') {
                throw new InvalidArgumentException('Cannot cancel a hall booking after the event has started or completed.');
            }

            $refundId = null;
            if ($issueRefund && (int) $locked->paid_amount_paise > 0) {
                $eventStart = Carbon::parse("{$locked->event_date->toDateString()} {$locked->start_time}");
                if ($eventStart->isPast()) {
                    throw new InvalidArgumentException('Paid hall booking fees are forfeited for cancellations after event start time.');
                }

                if (! $user || ! $user->hasClubPermission('refunds.approve')) {
                    throw new UnauthorizedActionException('Refunding a paid hall booking requires refunds.approve permission.');
                }

                if ($locked->bill && (int) $locked->bill->paid_amount_paise > 0) {
                    $refund = $this->billingService->refund(
                        bill: $locked->bill,
                        amountPaise: (int) $locked->bill->paid_amount_paise,
                        reason: $reason ?: "Hall booking {$locked->booking_number} cancelled prior to event",
                        approver: $user,
                        idempotencyKey: "hb_ref1_{$locked->id}",
                        returnStock: false,
                        refundToWallet: null,
                    );
                    $refundId = $refund->id;
                }

                if ($locked->balanceBill && (int) $locked->balanceBill->paid_amount_paise > 0) {
                    $balRefund = $this->billingService->refund(
                        bill: $locked->balanceBill,
                        amountPaise: (int) $locked->balanceBill->paid_amount_paise,
                        reason: $reason ?: "Hall balance {$locked->booking_number} refunded prior to event",
                        approver: $user,
                        idempotencyKey: "hb_ref2_{$locked->id}",
                        returnStock: false,
                        refundToWallet: null,
                    );
                    $refundId = $refundId ?: $balRefund->id;
                }
            }

            $locked->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancellation_reason' => $reason ?: 'Cancelled by front desk',
                'refund_id' => $refundId,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Mark an un-checked-in confirmed booking as No-Show (forfeits paid advance under provisional policy).
     */
    public function markNoShow(HallBooking $booking, User $actor, ?string $reason = null): HallBooking
    {
        return DB::transaction(function () use ($booking, $actor, $reason) {
            /** @var HallBooking $locked */
            $locked = HallBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'confirmed' || $locked->checked_in_at !== null) {
                throw new InvalidArgumentException('Only un-started confirmed hall bookings can be marked as No-Show.');
            }

            $locked->update([
                'status' => 'no_show',
                'cancellation_reason' => $reason ?: "Marked No-Show by {$actor->name}",
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Create or clear a maintenance block on an event hall, preventing conflicts with confirmed events.
     */
    public function setHallMaintenance(
        int $facilityId,
        bool $underMaintenance,
        string $startDate,
        ?string $endDate = null,
        ?string $reason = null,
        ?User $user = null
    ): void {
        DB::transaction(function () use ($facilityId, $underMaintenance, $startDate, $endDate, $reason, $user) {
            /** @var Facility $hall */
            $hall = Facility::whereKey($facilityId)->lockForUpdate()->firstOrFail();
            if ($hall->type !== 'hall') {
                throw new InvalidArgumentException("Facility {$hall->code} is not a hall.");
            }

            $startStr = Carbon::parse($startDate)->toDateString();

            if (! $underMaintenance) {
                FacilityMaintenanceBlock::where('facility_id', $hall->id)
                    ->where('status', 'active')
                    ->where('start_date', '<=', $startStr)
                    ->where('end_date', '>', $startStr)
                    ->update(['status' => 'cleared']);

                $hall->update(['housekeeping_status' => 'clean']);

                return;
            }

            $endStr = Carbon::parse($endDate ?: Carbon::parse($startStr)->addDay()->toDateString())->toDateString();
            if ($endStr <= $startStr) {
                throw new InvalidArgumentException('Maintenance end date must be after start date.');
            }

            $conflictingBooking = HallBooking::where('facility_id', $hall->id)
                ->where('status', 'confirmed')
                ->where('event_date', '>=', $startStr)
                ->where('event_date', '<', $endStr)
                ->lockForUpdate()
                ->exists();

            if ($conflictingBooking) {
                throw new SlotUnavailableException('Cannot block hall for maintenance while a confirmed booking exists in that date range.');
            }

            FacilityMaintenanceBlock::create([
                'facility_id' => $hall->id,
                'start_date' => $startStr,
                'end_date' => $endStr,
                'reason' => $reason ?: 'Hall maintenance / renovation',
                'status' => 'active',
                'created_by_user_id' => $user?->id ?? auth()->id(),
            ]);

            $hall->update(['housekeeping_status' => 'maintenance']);
        });
    }

    /**
     * @return array{session_type: string, start_time: string, end_time: string}
     */
    private function normalizeCustomWindow(?string $start, ?string $end): array
    {
        if (! $start || ! $end) {
            throw new InvalidArgumentException('Custom session requires both start time and end time.');
        }

        $startTime = Carbon::parse($start)->format('H:i:s');
        $endTime = Carbon::parse($end)->format('H:i:s');

        if ($endTime <= $startTime) {
            throw new InvalidArgumentException('Event end time must be strictly after start time.');
        }

        return [
            'session_type' => HallBooking::SESSION_CUSTOM,
            'start_time' => $startTime,
            'end_time' => $endTime,
        ];
    }

    private function settleHallPayment(
        Facility $hall,
        Member|Guest|AffiliatedMember $customer,
        int $amountPaise,
        ?int $taxableFullPaise,
        float $taxPercent,
        TenderType $tenderType,
        ?Shift $shift,
        ?User $user,
        string $idempotencyKey,
        string $label,
        ?int $tariffId = null
    ): Bill {
        $businessDateStr = app(BusinessDateService::class)->getBusinessDate(now());
        app(PeriodClosingService::class)->assertDateNotClosed($businessDateStr);

        if ($tenderType === TenderType::PREPAID) {
            if (! ($customer instanceof Member)) {
                throw new UnauthorizedActionException('Prepaid wallet payments require an active club member or sponsoring member.');
            }

            $wallet = $customer->wallet
                ? WalletAccount::whereKey($customer->wallet->id)->lockForUpdate()->first()
                : null;

            if (! $wallet || $wallet->getAvailablePaise() < $amountPaise) {
                $available = $wallet ? $wallet->getAvailablePaise() : 0;
                throw new InsufficientFundsException(sprintf(
                    'Insufficient wallet balance for hall payment. Available: ₹%.2f, Required: ₹%.2f.',
                    $available / 100,
                    $amountPaise / 100
                ));
            }
        } elseif (! $shift || ! $shift->isOpen()) {
            throw new ShiftNotOpenException("An open counter shift is required for {$tenderType->label()} hall booking payments.");
        }

        $actorId = $user?->id ?? auth()->id() ?? User::orderBy('id')->value('id');
        $unitPrice = $taxableFullPaise !== null ? $taxableFullPaise : $amountPaise;

        $bill = $this->billingService->createDraftBill(
            shift: $tenderType === TenderType::PREPAID ? null : $shift,
            customer: $customer,
            departmentCode: 'accommodation',
            items: [[
                'department_code' => 'accommodation',
                'item_type' => 'hall_booking',
                'item_id' => $tariffId ?? $hall->default_tariff_id,
                'item_name' => $label,
                'quantity' => 1,
                'unit_price_paise' => $unitPrice,
                'tax_percent' => $taxPercent,
            ]],
            idempotencyKey: $idempotencyKey,
            notes: $label,
            userId: $actorId,
        );

        $this->billingService->checkout(
            bill: $bill,
            tenders: [[
                'tender_type' => $tenderType,
                'amount_paise' => $bill->net_amount_paise,
                'reference' => "HALL-{$hall->code}",
            ]],
            userId: $actorId,
        );

        return $bill->fresh();
    }
}
