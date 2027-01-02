<?php

namespace App\Filament\Pages;

use App\Domain\Billing\Models\Shift;
use App\Domain\Facility\Exceptions\SlotUnavailableException;
use App\Domain\Facility\Models\CourtBooking;
use App\Domain\Facility\Services\CourtBookingService;
use App\Domain\Facility\Services\FacilityUsageService;
use App\Domain\Membership\Models\Member;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Exceptions\InsufficientFundsException;
use App\Domain\Shared\Exceptions\ShiftNotOpenException;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Tariff\Models\Facility;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class CourtSchedulePage extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|\UnitEnum|null $navigationGroup = 'Operations & Front Desk';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Badminton Court Schedule';

    protected static ?string $title = 'Indoor Badminton Court Daily Schedule';

    protected static ?string $slug = 'court-schedule';

    protected string $view = 'filament.pages.court-schedule';

    public static function canAccess(): bool
    {
        if (! \App\Domain\Shared\Services\LicenseManager::isActive('sports')) {
            return false;
        }

        $user = auth()->user();

        return (bool) ($user && $user->hasClubPermission('courts.view_schedule'));
    }

    public string $selectedDate = '';
    public array $slotsData = [];
    public ?int $courtFacilityId = null;
    public string $courtName = 'Indoor Wooden Badminton Court';
    public string $courtBillingMode = 'hybrid';

    // Book Slot Modal
    public bool $showBookModal = false;
    public string $bookStartTime = '';
    public string $bookEndTime = '';
    public ?int $bookMemberId = null;
    public string $bookTenderType = 'prepaid';
    public ?int $bookShiftId = null;
    public array $entitlementPreview = [];

    // Cancel Modal
    public bool $showCancelModal = false;
    public ?int $cancelBookingId = null;
    public ?string $cancelBookingRef = null;
    public bool $cancelCanRefund = false;
    public bool $cancelIssueRefund = false;
    public int $cancelFeePaise = 0;

    public function mount(): void
    {
        $this->selectedDate = now()->toDateString();
        $this->courtFacilityId = Facility::where('type', 'court')->where('is_active', true)->orderBy('id')->value('id');
        $this->bookShiftId = Shift::where('status', 'open')->value('id');
        $this->refreshSchedule();
    }

    public function updatedSelectedDate(): void
    {
        $this->refreshSchedule();
    }

    public function updatedCourtFacilityId(): void
    {
        $this->refreshSchedule();
    }

    public function previousDay(): void
    {
        $this->selectedDate = Carbon::parse($this->selectedDate)->subDay()->toDateString();
        $this->refreshSchedule();
    }

    public function nextDay(): void
    {
        $this->selectedDate = Carbon::parse($this->selectedDate)->addDay()->toDateString();
        $this->refreshSchedule();
    }

    public function goToToday(): void
    {
        $this->selectedDate = now()->toDateString();
        $this->refreshSchedule();
    }

    public function updatedBookMemberId(): void
    {
        $this->checkEntitlement();
    }

    public function checkEntitlement(): void
    {
        if (! $this->bookMemberId || ! $this->courtFacilityId) {
            $this->entitlementPreview = [];

            return;
        }

        $member = Member::with('wallet')->find($this->bookMemberId);
        $court = Facility::find($this->courtFacilityId);
        if (! $member || ! $court) {
            $this->entitlementPreview = [];

            return;
        }

        $date = Carbon::parse($this->selectedDate);
        $preview = app(FacilityUsageService::class)->previewUsage($court, $member, $date);

        $isPlanCovered = ($preview['settlement_source'] ?? null) === 'subscription';
        $chargePaise = (int) ($preview['charge_paise'] ?? 0);
        $walletPaise = (int) ($preview['wallet_balance_paise'] ?? 0);

        $this->entitlementPreview = [
            'allowed' => (bool) ($preview['allowed'] ?? false),
            'reason' => (string) ($preview['reason'] ?? ''),
            'is_plan_covered' => $isPlanCovered,
            'plan_name' => $isPlanCovered ? 'Active Badminton Plan' : $court->billingModeLabel(),
            'fee_paise' => $chargePaise,
            'fee_rupees' => round($chargePaise / 100, 2),
            'wallet_balance_paise' => $walletPaise,
            'wallet_balance_rupees' => round($walletPaise / 100, 2),
            'has_sufficient_wallet' => $walletPaise >= $chargePaise,
            'settlement_source' => $preview['settlement_source'] ?? null,
        ];
    }

    public function refreshSchedule(): void
    {
        $court = $this->courtFacilityId
            ? Facility::find($this->courtFacilityId)
            : Facility::where('type', 'court')->where('is_active', true)->orderBy('id')->first();

        if (! $court) {
            $this->slotsData = [];

            return;
        }

        $this->courtFacilityId = $court->id;
        $this->courtName = $court->name;
        $this->courtBillingMode = (string) $court->billing_mode;

        $dateStr = Carbon::parse($this->selectedDate)->toDateString();

        $hours = Facility::courtHourlySlots();

        $slots = [];

        foreach ($hours as [$start, $end]) {
            $slotStart = Carbon::parse("{$dateStr} {$start}");
            $isPast = $slotStart->isPast();

            $booking = CourtBooking::where('facility_id', $court->id)
                ->where('booking_date', $dateStr)
                ->where('start_time', $start)
                ->whereIn('status', ['confirmed', 'completed', 'no_show'])
                ->with('member')
                ->first();

            $slots[] = [
                'start_time' => $start,
                'end_time' => $end,
                'display_time' => Carbon::createFromFormat('H:i', $start)->format('g:i A') . ' – ' . Carbon::createFromFormat('H:i', $end)->format('g:i A'),
                'is_booked' => (bool) $booking,
                'is_past' => $isPast,
                'booking' => $booking ? [
                    'id' => $booking->id,
                    'booking_number' => $booking->booking_number,
                    'member_name' => $booking->member?->name ?? 'Member',
                    'membership_number' => $booking->member?->membership_number ?? '—',
                    'member_phone' => $booking->member?->phone ?? '—',
                    'is_plan_covered' => (bool) $booking->is_plan_covered,
                    'fee_paise' => (int) ($booking->fee_paise ?? 0),
                    'is_paid' => $booking->isPaidOrPlanCovered(),
                    'checked_in' => $booking->checked_in_at !== null,
                    'checked_in_at' => $booking->checked_in_at?->format('g:i A'),
                    'status' => $booking->status,
                ] : null,
            ];
        }

        $this->slotsData = $slots;
    }

    public function openBookModal(string $startTime, string $endTime): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('courts.manage_bookings'), 403);
        $slotStart = Carbon::parse("{$this->selectedDate} {$startTime}");
        if ($slotStart->isPast()) {
            Notification::make()
                ->title('Time Slot Expired')
                ->body("Badminton court booking for a past time ({$slotStart->format('d M Y, g:i A')}) is not permitted.")
                ->danger()
                ->send();

            return;
        }

        $maxAdvanceDays = (int) SystemSetting::get('court_advance_booking_days', 0);
        if ($maxAdvanceDays > 0 && $slotStart->copy()->startOfDay()->gt(now()->startOfDay()->addDays($maxAdvanceDays))) {
            Notification::make()
                ->title('Outside Advance Booking Window')
                ->body("Court slots can only be reserved up to {$maxAdvanceDays} days in advance.")
                ->warning()
                ->send();

            return;
        }

        $this->bookStartTime = $startTime;
        $this->bookEndTime = $endTime;
        $this->bookMemberId = Member::where('status', 'active')->first()?->id;
        $this->bookTenderType = 'prepaid';
        $this->bookShiftId = Shift::where('status', 'open')->value('id');
        $this->checkEntitlement();
        $this->showBookModal = true;
    }

    public function confirmBooking(): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('courts.manage_bookings'), 403);
        if (! $this->courtFacilityId || ! $this->bookMemberId) {
            return;
        }

        $slotStart = Carbon::parse("{$this->selectedDate} {$this->bookStartTime}");
        if ($slotStart->isPast()) {
            Notification::make()
                ->title('Booking Blocked')
                ->body("Badminton court booking for a past time ({$slotStart->format('d M Y, g:i A')}) is not permitted.")
                ->danger()
                ->send();
            $this->showBookModal = false;

            return;
        }

        $court = Facility::findOrFail($this->courtFacilityId);
        $member = Member::findOrFail($this->bookMemberId);
        $service = app(CourtBookingService::class);
        $tender = TenderType::tryFrom($this->bookTenderType) ?? TenderType::PREPAID;
        $shift = $this->bookShiftId ? Shift::find($this->bookShiftId) : null;

        try {
            $booking = $service->bookAndSettleCourt(
                court: $court,
                member: $member,
                bookingDate: $this->selectedDate,
                startTime: $this->bookStartTime,
                endTime: $this->bookEndTime,
                tenderType: $tender,
                shift: $shift,
                user: auth()->user(),
            );

            $feeText = $booking->is_plan_covered
                ? 'Covered by Subscription (₹0.00)'
                : sprintf('Settled ₹%.2f via %s', ($booking->fee_paise ?? 0) / 100, $tender->label());

            Notification::make()
                ->title('Court Slot Confirmed & Settled')
                ->body("Booking {$booking->booking_number} confirmed for {$member->name} ({$this->bookStartTime} – {$this->bookEndTime}). {$feeText}.")
                ->success()
                ->send();

            $this->showBookModal = false;
            $this->refreshSchedule();
        } catch (
            SlotUnavailableException
            | InsufficientFundsException
            | ShiftNotOpenException
            | UnauthorizedActionException
            | \InvalidArgumentException $e
        ) {
            Notification::make()
                ->title('Booking / Settlement Failed')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function checkInSlot(int $bookingId): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('courts.manage_bookings'), 403);

        try {
            $booking = CourtBooking::findOrFail($bookingId);
            $result = app(CourtBookingService::class)->checkInBooking($booking, auth()->user());

            if ($result['authorized'] ?? false) {
                $authCode = $result['authorization_code'] ?? null;
                if ($authCode && (($result['usage_id'] ?? null) !== null)) {
                    try {
                        app(FacilityUsageService::class)->recordAuthorizationOutcome(
                            authorizationCode: $authCode,
                            outcome: \App\Domain\Access\Models\AccessAuthorization::OUTCOME_GRANTED,
                            deviceIdentifier: 'COURT-DESK',
                        );
                    } catch (\Throwable) {
                        // Already consumed on idempotent re-check
                    }
                }

                Notification::make()
                    ->title('Player Checked In')
                    ->body("Booking {$booking->booking_number} checked in ({$result['reason']}).")
                    ->success()
                    ->send();
            } else {
                Notification::make()
                    ->title('Check-In Denied')
                    ->body((string) ($result['reason'] ?? 'Unable to check in booking.'))
                    ->danger()
                    ->send();
            }

            $this->refreshSchedule();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Check-In Error')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function markSlotNoShow(int $bookingId): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('courts.manage_bookings'), 403);

        try {
            $booking = CourtBooking::findOrFail($bookingId);
            app(CourtBookingService::class)->markNoShow($booking, auth()->user());

            Notification::make()
                ->title('Marked No-Show')
                ->body("Booking {$booking->booking_number} marked as No-Show (slot fee forfeited per club policy).")
                ->warning()
                ->send();

            $this->refreshSchedule();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Cannot Mark No-Show')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function openCancelModal(int $bookingId, string $bookingRef): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('courts.manage_bookings'), 403);
        $booking = CourtBooking::findOrFail($bookingId);
        $slotStart = Carbon::parse("{$booking->booking_date->toDateString()} {$booking->start_time}");
        $canApproveRefund = (bool) auth()->user()?->hasClubPermission('refunds.approve');

        $this->cancelBookingId = $bookingId;
        $this->cancelBookingRef = $bookingRef;
        $this->cancelFeePaise = (int) ($booking->fee_paise ?? 0);
        $this->cancelCanRefund = $booking->bill_id !== null && $this->cancelFeePaise > 0 && ! $slotStart->isPast() && $canApproveRefund;
        $this->cancelIssueRefund = $this->cancelCanRefund;
        $this->showCancelModal = true;
    }

    public function confirmCancel(): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('courts.manage_bookings'), 403);
        if (! $this->cancelBookingId) {
            return;
        }

        try {
            $booking = CourtBooking::findOrFail($this->cancelBookingId);
            $cancelled = app(CourtBookingService::class)->cancelBooking(
                booking: $booking,
                user: auth()->user(),
                reason: 'Cancelled at Court Schedule desk',
                issueRefund: $this->cancelIssueRefund && $this->cancelCanRefund,
            );

            $refundNote = $cancelled->refund_id
                ? ' Paid fee refunded.'
                : ' Slot released.';

            Notification::make()
                ->title('Booking Cancelled')
                ->body("Court slot has been released and is now available for new bookings.{$refundNote}")
                ->success()
                ->send();

            $this->showCancelModal = false;
            $this->refreshSchedule();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Cancellation Blocked')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }
}

