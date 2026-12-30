<?php

namespace App\Domain\Facility\Services;

use App\Domain\Billing\Models\BillLine;
use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Facility\Exceptions\PaymentRequiredException;
use App\Domain\Facility\Exceptions\SlotUnavailableException;
use App\Domain\Facility\Models\CourtBooking;
use App\Domain\Finance\Services\PeriodClosingService;
use App\Domain\Membership\Models\Member;
use App\Domain\Prepaid\Models\WalletAccount;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Exceptions\InsufficientFundsException;
use App\Domain\Shared\Exceptions\ShiftNotOpenException;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Shared\Services\BusinessDateService;
use App\Domain\Tariff\Models\Facility;
use App\Domain\Tariff\Models\Tariff;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class CourtBookingService
{
    public function __construct(
        protected SubscriptionService $subscriptionService
    ) {}

    /**
     * Book a badminton court slot with atomic capacity protection.
     * Existing direct callers without payment arguments preserve legacy signature;
     * use bookAndSettleCourt() for upfront Zero-Credit settlement workflows.
     *
     * @throws SlotUnavailableException
     */
    public function bookCourt(
        Facility $court,
        Member $member,
        string $bookingDate,
        string $startTime,
        string $endTime,
        ?BillLine $billLine = null,
        ?User $user = null,
        bool $allowPast = false
    ): CourtBooking {
        if ($court->type !== 'court') {
            throw new InvalidArgumentException("Facility {$court->code} is not a sports court.");
        }

        $slotStart = Carbon::parse("{$bookingDate} {$startTime}");
        if (! $allowPast && $slotStart->isPast()) {
            throw new InvalidArgumentException("Cannot book a badminton court slot for a past time ({$slotStart->format('d M Y, g:i A')}).");
        }

        $date = Carbon::parse($bookingDate)->startOfDay();
        $normalizedStart = Carbon::parse($startTime)->format('H:i:s');
        $normalizedEnd = Carbon::parse($endTime)->format('H:i:s');
        $slotToken = $this->makeActiveSlotToken($court->id, $date->toDateString(), $normalizedStart);

        return DB::transaction(function () use ($court, $member, $date, $normalizedStart, $normalizedEnd, $slotToken, $billLine, $user) {
            /** @var Facility $lockedCourt */
            $lockedCourt = Facility::where('id', $court->id)->lockForUpdate()->firstOrFail();
            /** @var Member $lockedMember */
            $lockedMember = Member::where('id', $member->id)->lockForUpdate()->firstOrFail();

            if (! $lockedMember->isActive($date)) {
                throw new UnauthorizedActionException("Member #{$lockedMember->membership_number} club membership is inactive or expires before {$date->toDateString()}.");
            }

            $existing = CourtBooking::where('facility_id', $lockedCourt->id)
                ->where('booking_date', $date->toDateString())
                ->where('start_time', $normalizedStart)
                ->whereIn('status', ['confirmed', 'completed', 'no_show'])
                ->lockForUpdate()
                ->exists();

            if ($existing) {
                throw new SlotUnavailableException("Court {$lockedCourt->name} is already booked on {$date->toDateString()} at {$normalizedStart}.");
            }

            $entitlement = in_array($lockedCourt->billing_mode, [Facility::BILLING_SUBSCRIPTION_ONLY, Facility::BILLING_HYBRID], true)
                ? $this->subscriptionService->checkEntitlement($lockedMember, 'badminton', $date)
                : ['is_plan_covered' => false];
            $isPlanCovered = (bool) ($entitlement['is_plan_covered'] ?? false);

            if ($lockedCourt->billing_mode === Facility::BILLING_SUBSCRIPTION_ONLY && ! $isPlanCovered && $billLine === null) {
                throw new UnauthorizedActionException("Court {$lockedCourt->name} requires an active badminton subscription.");
            }

            if (! $isPlanCovered && $billLine === null && $lockedCourt->billing_mode !== Facility::BILLING_FREE_WITH_MEMBERSHIP) {
                $pricing = app(FacilityUsageService::class)->resolveFacilityTariffPricing($lockedCourt);
                if ($pricing['net_paise'] > 0) {
                    throw new PaymentRequiredException(sprintf(
                        'Upfront payment of ₹%.2f (or an active badminton subscription) is required to confirm a court booking.',
                        $pricing['net_paise'] / 100
                    ));
                }
            }

            try {
                return CourtBooking::create([
                    'booking_number' => 'CB-' . date('Ymd') . '-' . strtoupper(Str::random(6)),
                    'facility_id' => $lockedCourt->id,
                    'booking_date' => $date->toDateString(),
                    'start_time' => $normalizedStart,
                    'active_slot_token' => $slotToken,
                    'end_time' => $normalizedEnd,
                    'member_id' => $lockedMember->id,
                    'is_plan_covered' => $isPlanCovered,
                    'fee_paise' => $billLine ? (int) $billLine->line_total_paise : 0,
                    'bill_line_id' => $billLine?->id,
                    'bill_id' => $billLine?->bill_id,
                    'status' => 'confirmed',
                    'created_by_user_id' => $user?->id,
                ]);
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'uq_cb_slot') || str_contains($e->getMessage(), 'uq_cb_active_slot') || str_contains($e->getMessage(), 'Duplicate entry')) {
                    throw new SlotUnavailableException("Court slot was just claimed by another booking.");
                }
                throw $e;
            }
        });
    }

    /**
     * Reserve a badminton court slot with mandatory upfront Zero-Credit settlement
     * whenever the slot is not covered by an active subscription.
     */
    public function bookAndSettleCourt(
        Facility $court,
        Member $member,
        string $bookingDate,
        string $startTime,
        string $endTime,
        TenderType $tenderType = TenderType::PREPAID,
        ?Shift $shift = null,
        ?Tariff $overrideTariff = null,
        ?User $user = null,
        ?string $idempotencyKey = null,
        bool $allowPast = false,
        ?string $notes = null,
    ): CourtBooking {
        if ($court->type !== 'court') {
            throw new InvalidArgumentException("Facility {$court->code} is not a sports court.");
        }

        $slotStart = Carbon::parse("{$bookingDate} {$startTime}");
        if (! $allowPast && $slotStart->isPast()) {
            throw new InvalidArgumentException("Cannot book a badminton court slot for a past time ({$slotStart->format('d M Y, g:i A')}).");
        }

        $date = Carbon::parse($bookingDate)->startOfDay();
        $normalizedStart = Carbon::parse($startTime)->format('H:i:s');
        $normalizedEnd = Carbon::parse($endTime)->format('H:i:s');
        $slotToken = $this->makeActiveSlotToken($court->id, $date->toDateString(), $normalizedStart);
        $key = $idempotencyKey ?: ('cb_' . $court->id . '_' . $date->toDateString() . '_' . $normalizedStart . '_' . Str::uuid());

        return DB::transaction(function () use (
            $court,
            $member,
            $date,
            $normalizedStart,
            $normalizedEnd,
            $slotToken,
            $tenderType,
            $shift,
            $overrideTariff,
            $user,
            $key,
            $notes
        ) {
            /** @var Facility $lockedCourt */
            $lockedCourt = Facility::whereKey($court->id)->lockForUpdate()->firstOrFail();
            /** @var Member $lockedMember */
            $lockedMember = Member::with('wallet')->whereKey($member->id)->lockForUpdate()->firstOrFail();

            if (! $lockedMember->isActive($date)) {
                throw new UnauthorizedActionException("Member #{$lockedMember->membership_number} club membership is inactive or expires before {$date->toDateString()}.");
            }

            $existing = CourtBooking::where('facility_id', $lockedCourt->id)
                ->where('booking_date', $date->toDateString())
                ->where('start_time', $normalizedStart)
                ->whereIn('status', ['confirmed', 'completed', 'no_show'])
                ->lockForUpdate()
                ->exists();

            if ($existing) {
                throw new SlotUnavailableException("Court {$lockedCourt->name} is already booked on {$date->toDateString()} at {$normalizedStart}.");
            }

            $entitlement = in_array($lockedCourt->billing_mode, [Facility::BILLING_SUBSCRIPTION_ONLY, Facility::BILLING_HYBRID], true)
                ? $this->subscriptionService->checkEntitlement($lockedMember, 'badminton', $date)
                : ['is_plan_covered' => false];

            $isPlanCovered = (bool) ($entitlement['is_plan_covered'] ?? false);

            if ($lockedCourt->billing_mode === Facility::BILLING_SUBSCRIPTION_ONLY && ! $isPlanCovered) {
                throw new UnauthorizedActionException("Court {$lockedCourt->name} requires an active badminton subscription.");
            }

            $billId = null;
            $billLineId = null;
            $receiptId = null;
            $feePaise = 0;

            if (! $isPlanCovered && $lockedCourt->billing_mode !== Facility::BILLING_FREE_WITH_MEMBERSHIP) {
                $usageService = app(FacilityUsageService::class);
                $pricing = $usageService->resolveFacilityTariffPricing($lockedCourt, $overrideTariff);
                $feePaise = $pricing['net_paise'];

                if ($feePaise > 0) {
                    $businessDateStr = app(BusinessDateService::class)->getBusinessDate(now());
                    app(PeriodClosingService::class)->assertDateNotClosed($businessDateStr);

                    if ($tenderType === TenderType::PREPAID) {
                        $wallet = $lockedMember->wallet
                            ? WalletAccount::whereKey($lockedMember->wallet->id)->lockForUpdate()->first()
                            : null;

                        if (! $wallet || $wallet->getAvailablePaise() < $feePaise) {
                            $available = $wallet ? $wallet->getAvailablePaise() : 0;
                            throw new InsufficientFundsException(
                                sprintf('Insufficient wallet balance for court slot. Available: ₹%.2f, Required: ₹%.2f.', $available / 100, $feePaise / 100)
                            );
                        }
                    } else {
                        if (! $shift || ! $shift->isOpen()) {
                            throw new ShiftNotOpenException("An open counter shift is required for {$tenderType->label()} court slot settlement.");
                        }
                    }

                    $actorId = $user?->id ?? auth()->id() ?? User::orderBy('id')->value('id');
                    $billingService = app(BillingService::class);
                    $tariffName = $pricing['tariff']?->name ?? 'Badminton Court Hourly Slot';
                    $bill = $billingService->createDraftBill(
                        shift: $tenderType === TenderType::PREPAID ? null : $shift,
                        customer: $lockedMember,
                        departmentCode: $pricing['department_code'],
                        items: [[
                            'department_code' => $pricing['department_code'],
                            'item_type' => 'court_booking',
                            'item_id' => $pricing['tariff']?->id,
                            'item_name' => "{$tariffName} ({$date->format('d M Y')} {$normalizedStart})",
                            'quantity' => 1,
                            'unit_price_paise' => $pricing['gross_paise'],
                            'tax_percent' => $pricing['tax_percent'],
                        ]],
                        idempotencyKey: "court_bill_{$key}",
                        notes: "Court booking {$lockedCourt->code} {$date->toDateString()} {$normalizedStart}-{$normalizedEnd}",
                        userId: $actorId,
                    );

                    $settled = $billingService->checkout(
                        bill: $bill,
                        tenders: [[
                            'tender_type' => $tenderType,
                            'amount_paise' => $bill->net_amount_paise,
                            'reference' => "COURT-{$lockedCourt->code}",
                        ]],
                        userId: $actorId,
                    );

                    $billId = $bill->id;
                    $billLineId = $bill->lines()->first()?->id;
                    $receiptId = $settled['receipts'][0]?->id;
                }
            }

            try {
                return CourtBooking::create([
                    'booking_number' => 'CB-' . date('Ymd') . '-' . strtoupper(Str::random(6)),
                    'facility_id' => $lockedCourt->id,
                    'booking_date' => $date->toDateString(),
                    'start_time' => $normalizedStart,
                    'active_slot_token' => $slotToken,
                    'end_time' => $normalizedEnd,
                    'member_id' => $lockedMember->id,
                    'is_plan_covered' => $isPlanCovered,
                    'fee_paise' => $feePaise,
                    'bill_line_id' => $billLineId,
                    'bill_id' => $billId,
                    'payment_receipt_id' => $receiptId,
                    'status' => 'confirmed',
                    'notes' => $notes,
                    'created_by_user_id' => $user?->id ?? auth()->id(),
                ]);
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'uq_cb_slot') || str_contains($e->getMessage(), 'uq_cb_active_slot') || str_contains($e->getMessage(), 'Duplicate entry')) {
                    throw new SlotUnavailableException("Court slot was just claimed by another booking.");
                }
                throw $e;
            }
        });
    }

    /**
     * Check a member into an existing confirmed CourtBooking without double-charging.
     *
     * @return array<string, mixed>
     */
    public function checkInBooking(CourtBooking $booking, ?User $staffUser = null): array
    {
        return DB::transaction(function () use ($booking, $staffUser) {
            /** @var CourtBooking $locked */
            $locked = CourtBooking::with(['facility', 'member'])->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'confirmed') {
                throw new InvalidArgumentException("Only confirmed court bookings can be checked in (current status: {$locked->status}).");
            }

            if ($locked->checked_in_at !== null) {
                throw new InvalidArgumentException("Court booking {$locked->booking_number} has already been checked in (single-use check-in).");
            }

            if ($locked->refund_id !== null || $locked->cancelled_at !== null) {
                throw new InvalidArgumentException("Cancelled or refunded court booking {$locked->booking_number} cannot grant check-in.");
            }

            return app(FacilityUsageService::class)->checkAndAuthorizeEntry(
                facilityIdentifier: $locked->facility_id,
                explicitMember: $locked->member,
                idempotencyKey: "court_checkin_{$locked->id}",
                isAttended: true,
                staffUser: $staffUser,
                courtBooking: $locked,
            );
        });
    }

    /**
     * Check if a specific court slot is available.
     */
    public function isSlotAvailable(Facility $court, string $bookingDate, string $startTime): bool
    {
        $date = Carbon::parse($bookingDate)->toDateString();
        $normalizedStart = Carbon::parse($startTime)->format('H:i:s');

        return ! CourtBooking::where('facility_id', $court->id)
            ->where('booking_date', $date)
            ->where('start_time', $normalizedStart)
            ->whereIn('status', ['confirmed', 'completed', 'no_show'])
            ->exists();
    }

    /**
     * Check if a specific court slot start time has already passed.
     */
    public function isPastSlot(string $bookingDate, string $startTime): bool
    {
        return Carbon::parse("{$bookingDate} {$startTime}")->isPast();
    }

    /**
     * Cancel an existing court booking and release the slot.
     * Paid slots cancelled BEFORE start time may be refunded via Manager/Admin ('refunds.approve');
     * paid slots cancelled after start time forfeit the slot fee under club no-show policy.
     */
    public function cancelBooking(
        CourtBooking $booking,
        ?User $user = null,
        ?string $reason = null,
        bool $issueRefund = false
    ): CourtBooking {
        return DB::transaction(function () use ($booking, $user, $reason, $issueRefund) {
            /** @var CourtBooking $locked */
            $locked = CourtBooking::with('bill')->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'cancelled') {
                return $locked;
            }

            if ($locked->checked_in_at !== null || $locked->status === 'completed') {
                throw new InvalidArgumentException('Cannot cancel a court booking after the player has already checked in.');
            }

            $refundId = null;
            if ($issueRefund && $locked->bill && (int) $locked->fee_paise > 0) {
                $slotStart = Carbon::parse("{$locked->booking_date->toDateString()} {$locked->start_time}");
                if ($slotStart->isPast()) {
                    throw new InvalidArgumentException('Slot fee is forfeited for cancellations after slot start time.');
                }
                if (! $user || ! $user->hasClubPermission('refunds.approve')) {
                    throw new UnauthorizedActionException('Refunding a paid court booking requires refunds.approve permission.');
                }

                $refund = app(BillingService::class)->refund(
                    bill: $locked->bill,
                    amountPaise: (int) $locked->fee_paise,
                    reason: $reason ?: "Court slot {$locked->booking_number} cancelled prior to play",
                    approver: $user,
                    idempotencyKey: "cb_refund_{$locked->id}",
                    returnStock: false,
                    refundToWallet: null,
                );
                $refundId = $refund->id;
            }

            $locked->update([
                'status' => 'cancelled',
                'active_slot_token' => null,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason ?: 'Cancelled at front desk',
                'refund_id' => $refundId,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Mark an un-checked-in confirmed booking as No-Show (forfeits paid slot fee under club policy).
     */
    public function markNoShow(CourtBooking $booking, User $actor, ?string $reason = null): CourtBooking
    {
        return DB::transaction(function () use ($booking, $actor, $reason) {
            /** @var CourtBooking $locked */
            $locked = CourtBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'confirmed') {
                throw new InvalidArgumentException("Only confirmed bookings can be marked as no-show.");
            }
            if ($locked->checked_in_at !== null) {
                throw new InvalidArgumentException("Cannot mark no-show after player has checked in.");
            }

            $locked->update([
                'status' => 'no_show',
                'notes' => trim(($locked->notes ? $locked->notes . "\n" : '') . "Marked no-show by {$actor->name}" . ($reason ? ": {$reason}" : '')),
            ]);

            return $locked->fresh();
        });
    }

    private function makeActiveSlotToken(int $facilityId, string $dateStr, string $startTime): string
    {
        return "{$facilityId}|{$dateStr}|{$startTime}";
    }
}
