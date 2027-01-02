<?php

namespace App\Filament\Pages;

use App\Domain\Access\Models\Guest;
use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Services\ShiftService;
use App\Domain\Facility\Models\FacilityMaintenanceBlock;
use App\Domain\Facility\Models\HallBooking;
use App\Domain\Facility\Services\HallBookingService;
use App\Domain\Membership\Models\AffiliatedMember;
use App\Domain\Membership\Models\Member;
use App\Domain\Shared\Enums\ShiftStatus;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Shared\Services\LicenseManager;
use App\Domain\Tariff\Models\Facility;
use BackedEnum;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class HallSchedulePage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|\UnitEnum|null $navigationGroup = 'Operations & Front Desk';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Halls & Event Venues';

    protected static ?string $title = 'Banquet Halls & Event Venue Bookings';

    protected static ?string $slug = 'hall-schedule';

    protected string $view = 'filament.pages.hall-schedule';

    public ?int $selectedHallId = null;
    public string $selectedDate = '';
    public string $stripStartDate = '';

    // Booking modal
    public bool $showBookModal = false;
    public string $customerMode = 'member'; // member | affiliated_member | guest
    public ?int $bookMemberId = null;
    public ?int $bookAffiliatedMemberId = null;
    public ?int $bookGuestId = null;
    public ?int $bookSponsorMemberId = null;
    public string $bookSessionType = HallBooking::SESSION_FULL_DAY;
    public string $bookStartTime = '09:00';
    public string $bookEndTime = '22:00';
    public string $bookEventTitle = '';
    public int $bookExpectedGuests = 100;
    public int $bookBaseRupees = 15000;
    public string $bookExtraLabel = '';
    public int $bookExtraRupees = 0;
    public float $bookTaxPercent = 18.0;
    public int $bookDepositRupees = 17700;
    public string $bookTenderType = 'prepaid';
    public string $bookNotes = '';

    // Balance collection modal
    public bool $showBalanceModal = false;
    public ?int $balanceBookingId = null;
    public int $balancePayRupees = 0;
    public string $balanceTenderType = 'cash';

    // Cancel modal
    public bool $showCancelModal = false;
    public ?int $cancelBookingId = null;
    public string $cancelBookingNumber = '';
    public string $cancelReason = 'Cancelled at front desk';
    public bool $cancelIssueRefund = true;

    // Maintenance modal
    public bool $showMaintenanceModal = false;
    public string $maintenanceEndDate = '';
    public string $maintenanceReason = 'Hall maintenance & cleaning';

    public static function canAccess(): bool
    {
        if (! LicenseManager::isActive('lodging')) {
            return false;
        }

        $user = auth()->user();

        return (bool) ($user && $user->hasAnyClubPermission(['halls.view_schedule', 'rooms.view_rack']));
    }

    public function mount(): void
    {
        $this->selectedDate = now()->toDateString();
        $this->stripStartDate = $this->selectedDate;
        $firstHall = Facility::where('type', 'hall')->where('is_active', true)->orderBy('id')->first();
        $this->selectedHallId = $firstHall?->id;
        $this->syncHallTariffDefaults();
    }

    public function updatedSelectedDate(string $value): void
    {
        if (trim($value) === '') {
            return;
        }

        $picked = Carbon::parse($value)->startOfDay();
        $stripStart = Carbon::parse($this->stripStartDate ?: now()->toDateString())->startOfDay();
        $stripEnd = $stripStart->copy()->addDays(6);

        if ($picked->lt($stripStart) || $picked->gt($stripEnd)) {
            $this->stripStartDate = $picked->toDateString();
        }
    }

    public function selectStripDate(string $date): void
    {
        $this->selectedDate = Carbon::parse($date)->toDateString();
    }

    public function previousWeek(): void
    {
        $newStart = Carbon::parse($this->stripStartDate ?: now()->toDateString())->subDays(7);
        $this->stripStartDate = $newStart->toDateString();
        $this->selectedDate = $this->stripStartDate;
    }

    public function nextWeek(): void
    {
        $newStart = Carbon::parse($this->stripStartDate ?: now()->toDateString())->addDays(7);
        $this->stripStartDate = $newStart->toDateString();
        $this->selectedDate = $this->stripStartDate;
    }

    public function todayWindow(): void
    {
        $today = now()->toDateString();
        $this->stripStartDate = $today;
        $this->selectedDate = $today;
    }

    public function updatedSelectedHallId(): void
    {
        $this->syncHallTariffDefaults();
    }

    public function updatedCustomerMode(): void
    {
        if ($this->customerMode === 'member') {
            $this->bookTenderType = 'prepaid';
        } elseif ($this->bookTenderType === 'prepaid') {
            $this->bookTenderType = 'cash';
        }
        $this->syncHallTariffDefaults();
    }

    public function updatedBookSessionType(): void
    {
        $window = app(HallBookingService::class)->resolveSessionWindow($this->bookSessionType, '09:00', '14:00');
        $this->bookStartTime = substr($window['start_time'], 0, 5);
        $this->bookEndTime = substr($window['end_time'], 0, 5);
    }

    public function updatedBookBaseRupees(): void
    {
        $this->recalculateTotalAndSuggestedDeposit();
    }

    public function updatedBookExtraRupees(): void
    {
        $this->recalculateTotalAndSuggestedDeposit();
    }

    public function openBookModal(string $sessionType = HallBooking::SESSION_FULL_DAY): void
    {
        abort_unless((bool) auth()->user()?->hasAnyClubPermission(['halls.manage_bookings', 'rooms.manage_reservations']), 403);
        $this->bookSessionType = $sessionType;
        if ($sessionType !== HallBooking::SESSION_CUSTOM) {
            $window = app(HallBookingService::class)->resolveSessionWindow($sessionType);
            $this->bookStartTime = substr($window['start_time'], 0, 5);
            $this->bookEndTime = substr($window['end_time'], 0, 5);
        }
        $this->bookEventTitle = '';
        $this->bookExtraLabel = '';
        $this->bookExtraRupees = 0;
        $this->bookNotes = '';
        $this->customerMode = 'member';
        $this->bookMemberId = null;
        $this->bookAffiliatedMemberId = null;
        $this->bookGuestId = null;
        $this->bookSponsorMemberId = null;
        $this->bookTenderType = 'prepaid';
        $this->syncHallTariffDefaults();
        $this->showBookModal = true;
    }

    public function confirmBooking(): void
    {
        abort_unless((bool) auth()->user()?->hasAnyClubPermission(['halls.manage_bookings', 'rooms.manage_reservations']), 403);

        $hall = Facility::with(['defaultTariff', 'affiliatedTariff', 'guestTariff'])
            ->where('type', 'hall')
            ->findOrFail($this->selectedHallId);

        $tier = $this->resolvedHallTier();
        $resolvedTariff = $hall->resolveTariffForTier($tier);
        $expectedBaseRupees = $hall->billing_mode === Facility::BILLING_FREE_WITH_MEMBERSHIP
            ? 0
            : (int) round(($resolvedTariff?->rate_paise ?? 1500000) / 100);
        $submittedBaseRupees = max(0, (int) $this->bookBaseRupees);

        if ($submittedBaseRupees !== $expectedBaseRupees && ! Facility::canUserOverrideTariff(auth()->user())) {
            Notification::make()
                ->title('Hall Tariff Override Blocked')
                ->body('Manual hall tariff override requires Manager or Tariff Management permission.')
                ->danger()
                ->send();

            return;
        }

        $member = $this->customerMode === 'member' && $this->bookMemberId ? Member::find($this->bookMemberId) : null;
        $affiliated = $this->customerMode === 'affiliated_member' && $this->bookAffiliatedMemberId
            ? AffiliatedMember::find($this->bookAffiliatedMemberId)
            : null;
        $guest = $this->customerMode === 'guest' && $this->bookGuestId ? Guest::find($this->bookGuestId) : null;
        $sponsor = $this->customerMode === 'guest' && $this->bookSponsorMemberId ? Member::find($this->bookSponsorMemberId) : null;

        $tender = TenderType::tryFrom($this->bookTenderType) ?? TenderType::PREPAID;
        $shift = $tender === TenderType::PREPAID ? null : $this->resolveFrontDeskShift();

        $extras = [];
        if ($this->bookExtraRupees > 0) {
            $extras[] = [
                'label' => trim($this->bookExtraLabel) ?: 'Event Add-Ons (AC / AV / Setup)',
                'amount_paise' => $this->bookExtraRupees * 100,
            ];
        }

        try {
            $booking = app(HallBookingService::class)->bookHall(
                hall: $hall,
                eventDate: $this->selectedDate,
                sessionType: $this->bookSessionType,
                eventTitle: $this->bookEventTitle,
                member: $member,
                guest: $guest,
                sponsorMember: $sponsor,
                customStart: $this->bookStartTime,
                customEnd: $this->bookEndTime,
                expectedGuests: max(1, (int) $this->bookExpectedGuests),
                overrideBaseTariffPaise: $submittedBaseRupees * 100,
                extrasItems: $extras,
                overrideTaxPercent: max(0, (float) $this->bookTaxPercent),
                depositPaise: max(0, (int) $this->bookDepositRupees) * 100,
                tenderType: $tender,
                shift: $shift,
                user: auth()->user(),
                notes: $this->bookNotes ?: null,
                affiliatedMember: $affiliated,
                tariffTier: $tier,
            );

            Notification::make()
                ->title('Hall Event Confirmed')
                ->body("Booking {$booking->booking_number} reserved ({$booking->event_title}). Paid ₹" . number_format($booking->paid_amount_paise / 100, 2) . ' of ₹' . number_format($booking->total_charge_paise / 100, 2) . '.')
                ->success()
                ->send();

            $this->showBookModal = false;
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Hall Booking Blocked')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function openBalanceModal(int $bookingId): void
    {
        abort_unless((bool) auth()->user()?->hasAnyClubPermission(['halls.manage_bookings', 'rooms.manage_reservations']), 403);
        $booking = HallBooking::findOrFail($bookingId);
        $this->balanceBookingId = $booking->id;
        $this->balancePayRupees = (int) round($booking->remainingBalancePaise() / 100);
        $this->balanceTenderType = $booking->member_id ? 'prepaid' : 'cash';
        $this->showBalanceModal = true;
    }

    public function confirmCollectBalance(): void
    {
        abort_unless((bool) auth()->user()?->hasAnyClubPermission(['halls.manage_bookings', 'rooms.manage_reservations']), 403);
        if (! $this->balanceBookingId) {
            return;
        }

        try {
            $booking = HallBooking::findOrFail($this->balanceBookingId);
            $tender = TenderType::tryFrom($this->balanceTenderType) ?? TenderType::CASH;
            $shift = $tender === TenderType::PREPAID ? null : $this->resolveFrontDeskShift();

            $updated = app(HallBookingService::class)->collectBalance(
                booking: $booking,
                amountPaise: max(0, (int) $this->balancePayRupees) * 100,
                tenderType: $tender,
                shift: $shift,
                user: auth()->user(),
            );

            Notification::make()
                ->title('Balance Payment Settled')
                ->body("Collected for {$updated->booking_number}. Remaining due: ₹" . number_format($updated->remainingBalancePaise() / 100, 2))
                ->success()
                ->send();

            $this->showBalanceModal = false;
        } catch (\Throwable $e) {
            Notification::make()->title('Payment Blocked')->body($e->getMessage())->danger()->send();
        }
    }

    public function startHallEvent(int $bookingId): void
    {
        abort_unless((bool) auth()->user()?->hasAnyClubPermission(['halls.manage_bookings', 'rooms.manage_reservations']), 403);
        try {
            $booking = HallBooking::findOrFail($bookingId);
            app(HallBookingService::class)->startEvent($booking, auth()->user());
            Notification::make()->title('Hall Key Handover Confirmed')->body("Event {$booking->booking_number} started.")->success()->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Handover Blocked')->body($e->getMessage())->danger()->send();
        }
    }

    public function completeHallEvent(int $bookingId): void
    {
        abort_unless((bool) auth()->user()?->hasAnyClubPermission(['halls.manage_bookings', 'rooms.manage_reservations']), 403);
        try {
            $booking = HallBooking::findOrFail($bookingId);
            app(HallBookingService::class)->completeEvent($booking, auth()->user());
            Notification::make()->title('Event Marked Completed')->success()->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Action Blocked')->body($e->getMessage())->danger()->send();
        }
    }

    public function markHallNoShow(int $bookingId): void
    {
        abort_unless((bool) auth()->user()?->hasAnyClubPermission(['halls.manage_bookings', 'rooms.manage_reservations']), 403);
        try {
            $booking = HallBooking::findOrFail($bookingId);
            app(HallBookingService::class)->markNoShow($booking, auth()->user());
            Notification::make()->title('Marked No-Show')->body('Advance payment retained under no-show policy.')->warning()->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Action Blocked')->body($e->getMessage())->danger()->send();
        }
    }

    public function openCancelModal(int $bookingId): void
    {
        abort_unless((bool) auth()->user()?->hasAnyClubPermission(['halls.manage_bookings', 'rooms.manage_reservations']), 403);
        $booking = HallBooking::findOrFail($bookingId);
        $this->cancelBookingId = $booking->id;
        $this->cancelBookingNumber = $booking->booking_number;
        $this->cancelReason = 'Cancelled at front desk';
        $this->cancelIssueRefund = $booking->paid_amount_paise > 0 && (bool) auth()->user()?->hasClubPermission('refunds.approve');
        $this->showCancelModal = true;
    }

    public function confirmCancel(): void
    {
        abort_unless((bool) auth()->user()?->hasAnyClubPermission(['halls.manage_bookings', 'rooms.manage_reservations']), 403);
        if (! $this->cancelBookingId) {
            return;
        }

        try {
            $booking = HallBooking::findOrFail($this->cancelBookingId);
            app(HallBookingService::class)->cancelBooking(
                booking: $booking,
                user: auth()->user(),
                reason: $this->cancelReason,
                issueRefund: $this->cancelIssueRefund,
            );

            Notification::make()
                ->title('Hall Booking Cancelled')
                ->body($this->cancelIssueRefund ? 'Slot released and eligible advance refunded.' : 'Slot released.')
                ->success()
                ->send();

            $this->showCancelModal = false;
        } catch (\Throwable $e) {
            Notification::make()->title('Cancellation Blocked')->body($e->getMessage())->danger()->send();
        }
    }

    public function openMaintenanceModal(): void
    {
        abort_unless((bool) auth()->user()?->hasAnyClubPermission(['halls.manage_bookings', 'rooms.manage_reservations']), 403);
        $this->maintenanceEndDate = Carbon::parse($this->selectedDate)->addDay()->toDateString();
        $this->maintenanceReason = 'Hall maintenance & setup';
        $this->showMaintenanceModal = true;
    }

    public function saveMaintenanceBlock(bool $enable): void
    {
        abort_unless((bool) auth()->user()?->hasAnyClubPermission(['halls.manage_bookings', 'rooms.manage_reservations']), 403);
        if (! $this->selectedHallId) {
            return;
        }

        try {
            app(HallBookingService::class)->setHallMaintenance(
                facilityId: $this->selectedHallId,
                underMaintenance: $enable,
                startDate: $this->selectedDate,
                endDate: $enable ? $this->maintenanceEndDate : null,
                reason: $this->maintenanceReason,
                user: auth()->user(),
            );

            Notification::make()
                ->title($enable ? 'Hall Maintenance Block Active' : 'Maintenance Block Cleared')
                ->success()
                ->send();
            $this->showMaintenanceModal = false;
        } catch (\Throwable $e) {
            Notification::make()->title('Maintenance Update Blocked')->body($e->getMessage())->danger()->send();
        }
    }

    public function getViewData(): array
    {
        $halls = Facility::with(['defaultTariff', 'affiliatedTariff', 'guestTariff'])
            ->where('type', 'hall')
            ->where('is_active', true)
            ->orderBy('id')
            ->get();
        $selectedHall = $halls->firstWhere('id', $this->selectedHallId) ?? $halls->first();
        $dateStr = Carbon::parse($this->selectedDate ?: now()->toDateString())->toDateString();

        $dayBookings = $selectedHall
            ? HallBooking::with(['member.person', 'guest.person', 'affiliatedMember.person', 'affiliatedMember.club', 'sponsorMember.person'])
                ->where('facility_id', $selectedHall->id)
                ->where('event_date', $dateStr)
                ->whereIn('status', ['confirmed', 'completed', 'no_show'])
                ->orderBy('start_time')
                ->get()
            : collect();

        $upcomingBookings = $selectedHall
            ? HallBooking::with(['member.person', 'guest.person', 'affiliatedMember.person', 'affiliatedMember.club'])
                ->where('facility_id', $selectedHall->id)
                ->where('event_date', '>=', now()->toDateString())
                ->where('status', 'confirmed')
                ->orderBy('event_date')
                ->orderBy('start_time')
                ->limit(10)
                ->get()
            : collect();

        $hasMaintenanceOnDate = $selectedHall
            ? FacilityMaintenanceBlock::where('facility_id', $selectedHall->id)
                ->where('status', 'active')
                ->where('start_date', '<=', $dateStr)
                ->where('end_date', '>', $dateStr)
                ->first()
            : null;

        $weekForecast = [];
        if ($selectedHall) {
            $startDay = Carbon::parse($this->stripStartDate ?: now()->toDateString())->startOfDay();
            for ($i = 0; $i < 7; $i++) {
                $d = $startDay->copy()->addDays($i)->toDateString();
                $dayCount = HallBooking::where('facility_id', $selectedHall->id)
                    ->where('event_date', $d)
                    ->whereIn('status', ['confirmed', 'completed'])
                    ->count();
                $maint = FacilityMaintenanceBlock::where('facility_id', $selectedHall->id)
                    ->where('status', 'active')
                    ->where('start_date', '<=', $d)
                    ->where('end_date', '>', $d)
                    ->exists();
                $weekForecast[] = [
                    'date' => $d,
                    'label' => Carbon::parse($d)->format('D d M'),
                    'status' => $maint ? 'maintenance' : ($dayCount > 0 ? 'booked' : 'open'),
                    'count' => $dayCount,
                ];
            }
        }

        $service = app(HallBookingService::class);
        $presets = SystemSetting::hallSessionPresets();
        $sessions = [];
        foreach ([HallBooking::SESSION_MORNING, HallBooking::SESSION_EVENING, HallBooking::SESSION_FULL_DAY] as $type) {
            $win = $service->resolveSessionWindow($type);
            $conflicting = $dayBookings->first(function (HallBooking $b) use ($win) {
                return $b->start_time < $win['end_time'] && $b->end_time > $win['start_time'];
            });
            $presetMeta = $presets[$type] ?? ['label' => ucfirst($type), 'start_time' => substr($win['start_time'], 0, 5), 'end_time' => substr($win['end_time'], 0, 5)];
            $sessions[] = [
                'type' => $type,
                'label' => "{$presetMeta['label']} ({$presetMeta['start_time']} – {$presetMeta['end_time']})",
                'booking' => $conflicting,
                'is_past' => Carbon::parse("{$dateStr} {$win['start_time']}")->isPast(),
            ];
        }

        $taxable = max(0, $this->bookBaseRupees) + max(0, $this->bookExtraRupees);
        $totalInclTax = (int) round($taxable * (1 + (max(0, $this->bookTaxPercent) / 100)));
        $minAdvancePct = max(1, min(100, (int) SystemSetting::get('hall_min_advance_percent', 25)));
        $minAdvanceRupees = $totalInclTax > 0 ? (int) ceil(($totalInclTax * $minAdvancePct) / 100) : 0;

        $resolvedTier = $this->resolvedHallTier();
        $resolvedTariff = $selectedHall?->resolveTariffForTier($resolvedTier);
        $canOverrideTariff = Facility::canUserOverrideTariff(auth()->user());

        return [
            'halls' => $halls,
            'selectedHall' => $selectedHall,
            'sessions' => $sessions,
            'dayBookings' => $dayBookings,
            'upcomingBookings' => $upcomingBookings,
            'weekForecast' => $weekForecast,
            'maintenanceBlock' => $hasMaintenanceOnDate,
            'members' => Member::with(['person', 'wallet'])->where('status', 'active')->orderBy('membership_number')->get(),
            'affiliatedMembers' => AffiliatedMember::with(['person', 'club'])->where('is_verified', true)->orderBy('home_membership_number')->get(),
            'guests' => Guest::with(['person', 'sponsor'])->orderByDesc('id')->limit(50)->get(),
            'totalInclTaxRupees' => $totalInclTax,
            'minAdvancePct' => $minAdvancePct,
            'minAdvanceRupees' => $minAdvanceRupees,
            'resolvedTierLabel' => Facility::tariffTierLabel($resolvedTier),
            'resolvedTariffName' => $resolvedTariff?->name,
            'canOverrideTariff' => $canOverrideTariff,
        ];
    }

    private function resolvedHallTier(): string
    {
        return match ($this->customerMode) {
            Facility::TIER_AFFILIATED_MEMBER => Facility::TIER_AFFILIATED_MEMBER,
            Facility::TIER_GUEST => Facility::TIER_GUEST,
            default => Facility::TIER_MEMBER,
        };
    }

    private function syncHallTariffDefaults(): void
    {
        $hall = $this->selectedHallId
            ? Facility::with(['defaultTariff', 'affiliatedTariff', 'guestTariff'])->find($this->selectedHallId)
            : null;
        if ($hall) {
            $tariff = $hall->resolveTariffForTier($this->resolvedHallTier());
            $this->bookBaseRupees = $hall->billing_mode === Facility::BILLING_FREE_WITH_MEMBERSHIP
                ? 0
                : (int) round(($tariff?->rate_paise ?? 1500000) / 100);
            $this->bookTaxPercent = (float) ($tariff?->tax_percent ?? SystemSetting::get('hall_default_tax_percent', 18.0));
            $this->bookExpectedGuests = min(100, max(1, (int) $hall->capacity));
        }
        $this->recalculateTotalAndSuggestedDeposit();
    }

    private function recalculateTotalAndSuggestedDeposit(): void
    {
        $taxable = max(0, $this->bookBaseRupees) + max(0, $this->bookExtraRupees);
        $totalInclTax = (int) round($taxable * (1 + (max(0, $this->bookTaxPercent) / 100)));
        $this->bookDepositRupees = $totalInclTax;
    }

    private function resolveFrontDeskShift(): Shift
    {
        $user = auth()->user();
        $shift = ($user ? Shift::where('user_id', $user->id)->where('status', ShiftStatus::OPEN)->first() : null)
            ?? Shift::where('status', ShiftStatus::OPEN)->whereHas('counter', fn ($q) => $q->where('code', 'COUNTER-1'))->first()
            ?? Shift::where('status', ShiftStatus::OPEN)->first();

        if (! $shift && $user) {
            $counter = Counter::where('code', 'COUNTER-1')->first() ?? Counter::first();
            if ($counter) {
                $shift = app(ShiftService::class)->openShift($counter->id, $user->id, 0, 'Front Desk Hall Booking auto-shift');
            }
        }

        if (! $shift) {
            throw new \RuntimeException('No open shift found to collect Cash or Digital hall booking payment.');
        }

        return $shift;
    }
}
