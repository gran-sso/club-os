<?php

namespace App\Filament\Pages;

use App\Domain\Access\Models\Guest;
use App\Domain\Billing\Models\Bill;
use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Models\PaymentReceipt;
use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Billing\Services\ShiftService;
use App\Domain\Facility\Exceptions\FacilityNotReadyException;
use App\Domain\Facility\Exceptions\PaymentRequiredException;
use App\Domain\Facility\Exceptions\RoomUnavailableException;
use App\Domain\Facility\Models\FacilityMaintenanceBlock;
use App\Domain\Facility\Models\RoomReservation;
use App\Domain\Facility\Services\RoomReservationService;
use App\Domain\Membership\Models\AffiliatedMember;
use App\Domain\Membership\Models\Member;
use App\Domain\Shared\Enums\ShiftStatus;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Tariff\Models\Facility;
use App\Models\User;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RoomRackPage extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|\UnitEnum|null $navigationGroup = 'Operations & Front Desk';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Guest Rooms';

    protected static ?string $title = 'Guest Rooms';

    protected static ?string $slug = 'room-rack';

    protected string $view = 'filament.pages.room-rack';

    public static function getNavigationLabel(): string
    {
        return Facility::roomRackLabel();
    }

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return Facility::roomRackLabel();
    }

    public static function canAccess(): bool
    {
        if (! \App\Domain\Shared\Services\LicenseManager::isActive('lodging')) {
            return false;
        }

        $user = auth()->user();

        return (bool) ($user && $user->hasClubPermission('rooms.view_rack'));
    }

    public string $selectedDate = '';
    public array $roomsData = [];
    public array $forecastDates = [];

    // Modals state
    public bool $showCheckInModal = false;
    public bool $showCheckOutModal = false;
    public bool $showHousekeepingModal = false;
    public bool $showNewBookingModal = false;
    public bool $showPaymentModal = false;

    public ?int $activeReservationId = null;
    public ?array $activeReservationData = null;

    public ?int $selectedRoomId = null;
    public string $selectedRoomName = '';
    public string $housekeepingStatus = 'clean';
    public string $maintenanceReason = 'Scheduled maintenance / repair';
    public string $maintenanceEndDate = '';

    // Payment modal state
    public int $paymentAmountRupees = 0;
    public string $paymentMode = 'cash';
    public float $depositAmountRupees = 0;
    public string $depositMode = 'cash';

    // Checkout settlement & folio receipt state
    public string $checkoutPaymentMode = 'cash';
    public float $checkoutAmountRupees = 0;
    public bool $showCheckoutFolioModal = false;
    public ?array $checkoutFolioPrintData = null;

    // New Booking form state
    public array $newBooking = [
        'facility_id' => null,
        'guest_type' => 'guest', // 'guest', 'member', or 'affiliated_member'
        'guest_id' => null,
        'member_id' => null,
        'affiliated_member_id' => null,
        'sponsor_member_id' => null,
        'check_in_date' => '',
        'check_out_date' => '',
        'rate_per_night_rupees' => 1500,
        'paid_amount_rupees' => 1500,
        'security_deposit_rupees' => 0,
        'payment_mode' => 'cash', // 'cash', 'upi', 'wallet'
        'notes' => '',
    ];

    public function mount(): void
    {
        $this->selectedDate = now()->toDateString();
        $this->refreshRooms();
    }

    public function updatedSelectedDate(): void
    {
        $this->refreshRooms();
    }

    public function previousDay(): void
    {
        $this->selectedDate = Carbon::parse($this->selectedDate)->subDay()->toDateString();
        $this->refreshRooms();
    }

    public function nextDay(): void
    {
        $this->selectedDate = Carbon::parse($this->selectedDate)->addDay()->toDateString();
        $this->refreshRooms();
    }

    public function goToToday(): void
    {
        $this->selectedDate = now()->toDateString();
        $this->refreshRooms();
    }

    public function refreshRooms(): void
    {
        $date = Carbon::parse($this->selectedDate)->startOfDay();
        $dateStr = $date->toDateString();
        $todayStr = now()->toDateString();
        $isViewingPastOrToday = $dateStr <= $todayStr;

        // 7-day forecast header
        $this->forecastDates = [];
        for ($i = 0; $i < 7; $i++) {
            $day = (clone $date)->addDays($i);
            $this->forecastDates[] = [
                'date' => $day->toDateString(),
                'day' => $day->format('D'),
                'label' => $day->format('d M'),
                'is_today' => $day->isToday(),
            ];
        }

        $rooms = Facility::where('type', 'room')->orderBy('code')->get();
        $roomsData = [];

        foreach ($rooms as $room) {
            // Check active maintenance block for selected date
            $maintenance = FacilityMaintenanceBlock::where('facility_id', $room->id)
                ->where('status', 'active')
                ->where('start_date', '<=', $dateStr)
                ->where('end_date', '>', $dateStr)
                ->first();

            // Any guest still checked in on or before the selected date physically occupies
            // the room until Reception completes Check-Out (including checkout due today & overstays).
            $occupiedReservation = null;
            if ($isViewingPastOrToday) {
                $occupiedReservation = RoomReservation::where('facility_id', $room->id)
                    ->where('status', 'checked_in')
                    ->where('check_in_date', '<=', $dateStr)
                    ->orderByDesc('check_in_date')
                    ->orderByDesc('id')
                    ->with(['guest.person', 'affiliatedMember.person', 'affiliatedMember.club', 'sponsorMember.person', 'payer'])
                    ->first();
            }

            $activeReservation = $occupiedReservation ?? RoomReservation::where('facility_id', $room->id)
                ->whereIn('status', ['reserved', 'checked_in'])
                ->where('check_in_date', '<=', $dateStr)
                ->where('check_out_date', '>', $dateStr)
                ->orderByRaw("CASE WHEN status = 'checked_in' THEN 0 ELSE 1 END")
                ->orderBy('check_in_date')
                ->with(['guest.person', 'affiliatedMember.person', 'affiliatedMember.club', 'sponsorMember.person', 'payer'])
                ->first();

            // Next arriving/upcoming reserved booking (including back-to-back check-ins on check-out day)
            $upcomingReservation = null;
            if (!$activeReservation || $activeReservation->status === 'checked_in') {
                $upcomingQuery = RoomReservation::where('facility_id', $room->id)
                    ->where('status', 'reserved')
                    ->where('check_out_date', '>', $dateStr)
                    ->orderBy('check_in_date')
                    ->with(['guest.person', 'affiliatedMember.person', 'affiliatedMember.club', 'sponsorMember.person', 'payer']);

                if ($activeReservation) {
                    $upcomingQuery->where('id', '!=', $activeReservation->id);
                }

                $upcomingReservation = $upcomingQuery->first();
            }

            // 7-day occupancy strip
            $forecastStrip = [];
            foreach ($this->forecastDates as $fDate) {
                $fDateStr = $fDate['date'];

                $isMaint = FacilityMaintenanceBlock::where('facility_id', $room->id)
                    ->where('status', 'active')
                    ->where('start_date', '<=', $fDateStr)
                    ->where('end_date', '>', $fDateStr)
                    ->exists();

                $res = null;
                if ($fDate['is_today']) {
                    $res = RoomReservation::where('facility_id', $room->id)
                        ->where('status', 'checked_in')
                        ->where('check_in_date', '<=', $fDateStr)
                        ->orderByDesc('check_in_date')
                        ->orderByDesc('id')
                        ->first();
                }

                if (!$res) {
                    $res = RoomReservation::where('facility_id', $room->id)
                        ->whereIn('status', ['reserved', 'checked_in'])
                        ->where('check_in_date', '<=', $fDateStr)
                        ->where('check_out_date', '>', $fDateStr)
                        ->orderByRaw("CASE WHEN status = 'checked_in' THEN 0 ELSE 1 END")
                        ->first();
                }

                $status = 'free';
                if ($isMaint) {
                    $status = 'maintenance';
                } elseif ($res) {
                    $status = $res->status === 'checked_in' ? 'occupied' : 'reserved';
                }

                $forecastStrip[] = [
                    'date' => $fDateStr,
                    'status' => $status,
                ];
            }

            $latestCheckedOut = RoomReservation::where('facility_id', $room->id)
                ->where('status', 'checked_out')
                ->orderByDesc('checked_out_at')
                ->orderByDesc('id')
                ->first();

            // Determine primary display status & physical housekeeping state
            $displayStatus = 'vacant_ready';
            $currentHousekeeping = 'clean';

            if ($activeReservation && $activeReservation->status === 'checked_in') {
                $currentHousekeeping = $activeReservation->housekeeping_status ?? $room->housekeeping_status ?? 'clean';
            } elseif ($date->isToday()) {
                if (($room->housekeeping_status ?? 'clean') === 'dirty'
                    || $activeReservation?->housekeeping_status === 'dirty'
                    || $latestCheckedOut?->housekeeping_status === 'dirty') {
                    $currentHousekeeping = 'dirty';
                }
            } elseif ($activeReservation) {
                $currentHousekeeping = $activeReservation->housekeeping_status ?? 'clean';
            }

            if (!$room->is_active || $maintenance) {
                $displayStatus = 'maintenance';
            } elseif ($activeReservation) {
                if ($activeReservation->status === 'checked_in') {
                    $displayStatus = 'occupied';
                } else {
                    $displayStatus = 'reserved';
                }
            } elseif ($currentHousekeeping === 'dirty') {
                $displayStatus = 'vacant_dirty';
            }

            $checkOutDateStr = $activeReservation?->check_out_date?->toDateString();
            $isCheckedIn = $activeReservation?->status === 'checked_in';
            $isCheckoutDueToday = $isCheckedIn && $checkOutDateStr === $todayStr;
            $isOverstay = $isCheckedIn && $checkOutDateStr !== null && $checkOutDateStr < $todayStr;

            $roomsData[] = [
                'id' => $room->id,
                'code' => $room->code,
                'name' => $room->name,
                'capacity' => $room->capacity,
                'status' => $displayStatus,
                'housekeeping_status' => $currentHousekeeping,
                'is_inactive' => !$room->is_active,
                'has_maintenance_block' => $maintenance !== null,
                'active_reservation' => $activeReservation ? [
                    'id' => $activeReservation->id,
                    'reservation_number' => $activeReservation->reservation_number,
                    'occupant_type' => $activeReservation->occupant_type,
                    'occupant_badge' => $activeReservation->occupant_badge,
                    'guest_name' => $activeReservation->occupant_name,
                    'guest_phone' => $activeReservation->occupant_phone ?? '—',
                    'sponsor_name' => $activeReservation->guest ? $activeReservation->sponsorMember?->name : null,
                    'check_in_date' => $activeReservation->check_in_date->format('d M Y'),
                    'check_out_date' => $activeReservation->check_out_date->format('d M Y'),
                    'rate_per_night_rupees' => $activeReservation->rate_per_night_paise / 100,
                    'total_charge_rupees' => $activeReservation->total_charge_paise / 100,
                    'paid_amount_rupees' => $activeReservation->paid_amount_paise / 100,
                    'balance_rupees' => max(0, ($activeReservation->total_charge_paise - $activeReservation->paid_amount_paise) / 100),
                    'is_fully_paid' => $activeReservation->isFullyPaid(),
                    'is_checkout_due_today' => $isCheckoutDueToday,
                    'is_overstay' => $isOverstay,
                    'status' => $activeReservation->status,
                    'housekeeping_status' => $activeReservation->housekeeping_status,
                ] : null,
                'upcoming_reservation' => $upcomingReservation ? [
                    'id' => $upcomingReservation->id,
                    'reservation_number' => $upcomingReservation->reservation_number,
                    'occupant_type' => $upcomingReservation->occupant_type,
                    'occupant_badge' => $upcomingReservation->occupant_badge,
                    'guest_name' => $upcomingReservation->occupant_name,
                    'guest_phone' => $upcomingReservation->occupant_phone ?? '—',
                    'sponsor_name' => $upcomingReservation->guest ? $upcomingReservation->sponsorMember?->name : null,
                    'check_in_date' => $upcomingReservation->check_in_date->format('d M Y'),
                    'is_arriving_on_selected_date' => $upcomingReservation->check_in_date->toDateString() <= $dateStr,
                ] : null,
                'maintenance_reason' => !$room->is_active
                    ? 'Room deactivated in Master Setup (Rooms & Facilities).'
                    : $maintenance?->reason,
                'maintenance_until' => $maintenance?->end_date?->format('d M Y'),
                'forecast' => $forecastStrip,
            ];
        }

        $this->roomsData = $roomsData;
    }

    public function openCheckIn(int $reservationId): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('rooms.manage_reservations'), 403);
        $res = RoomReservation::with(['facility', 'guest.person', 'affiliatedMember.person', 'affiliatedMember.club', 'sponsorMember.person', 'payer'])->findOrFail($reservationId);
        $this->activeReservationId = $res->id;
        $unpaidPaise = max(0, $res->total_charge_paise - $res->paid_amount_paise);
        $this->paymentAmountRupees = (int) ($unpaidPaise / 100);
        $this->paymentMode = 'cash';
        $this->depositAmountRupees = 0;
        $this->depositMode = 'cash';

        $this->activeReservationData = [
            'id' => $res->id,
            'reservation_number' => $res->reservation_number,
            'room_name' => $res->facility->name,
            'guest_name' => $res->occupant_name,
            'occupant_type' => $res->occupant_type,
            'occupant_badge' => $res->occupant_badge,
            'check_in_date' => $res->check_in_date->format('d M Y'),
            'check_out_date' => $res->check_out_date->format('d M Y'),
            'total_rupees' => $res->total_charge_paise / 100,
            'paid_rupees' => $res->paid_amount_paise / 100,
            'security_deposit_rupees' => ((int) ($res->security_deposit_paise ?? 0)) / 100,
            'unpaid_rupees' => $unpaidPaise / 100,
            'is_fully_paid' => $res->isFullyPaid(),
            'housekeeping_status' => $res->housekeeping_status,
        ];

        $this->showCheckInModal = true;
    }

    public function confirmCheckIn(): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('rooms.manage_reservations'), 403);
        if (!$this->activeReservationId) {
            return;
        }

        try {
            $service = app(RoomReservationService::class);
            $res = RoomReservation::findOrFail($this->activeReservationId);
            $depositPaise = max(0, (int) round(((float) $this->depositAmountRupees) * 100));
            if ($depositPaise > 0) {
                $res = $service->collectSecurityDeposit($res, $depositPaise, $this->depositMode, auth()->user());
            }
            $service->checkIn($res, auth()->user());

            Notification::make()
                ->title("Check-In Successful")
                ->body("Guest checked in to {$res->facility->name}. Key handed over. Room is now occupied.")
                ->success()
                ->send();

            $this->showCheckInModal = false;
            $this->refreshRooms();
        } catch (PaymentRequiredException $e) {
            Notification::make()
                ->title("Check-In Blocked: Payment Required")
                ->body($e->getMessage())
                ->danger()
                ->send();
        } catch (FacilityNotReadyException|\Throwable $e) {
            Notification::make()
                ->title("Check-In Blocked")
                ->body($e->getMessage())
                ->warning()
                ->send();
        }
    }

    /**
     * Atomically settle outstanding balance and check in the guest with key issue.
     */
    public function confirmCheckInWithPayment(): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('rooms.manage_reservations'), 403);
        if (!$this->activeReservationId) {
            return;
        }

        try {
            $service = app(RoomReservationService::class);
            $res = RoomReservation::findOrFail($this->activeReservationId);

            $unpaidPaise = max(0, $res->total_charge_paise - $res->paid_amount_paise);
            $amountPaise = (int) round($this->paymentAmountRupees * 100);
            $depositPaise = max(0, (int) round(((float) $this->depositAmountRupees) * 100));

            if ($amountPaise <= 0 && $depositPaise <= 0) {
                Notification::make()
                    ->title("Invalid Payment Amount")
                    ->body("Enter accommodation payment or upfront security deposit.")
                    ->danger()
                    ->send();
                return;
            }

            if ($depositPaise <= 0 && $amountPaise < $unpaidPaise) {
                Notification::make()
                    ->title("Check-In Blocked: Full Payment or Deposit Required")
                    ->body("Club policy prohibits credit check-ins. Collect full room charge ₹" . number_format($unpaidPaise / 100, 2) . " or an upfront Security Deposit.")
                    ->danger()
                    ->send();
                return;
            }

            $receipt = null;
            if ($amountPaise > 0) {
                $amountPaise = min($amountPaise, $unpaidPaise);
                $receipt = $this->processAccommodationBilling(
                    $res,
                    $amountPaise,
                    $this->paymentMode,
                    'Stay balance settlement on check-in for ' . $res->reservation_number
                );
                $service->recordPayment($res, $amountPaise, auth()->user());
                $res->refresh();
            }

            if ($depositPaise > 0) {
                $res = $service->collectSecurityDeposit($res, $depositPaise, $this->depositMode ?: $this->paymentMode, auth()->user());
            }

            // 3. Complete check-in and issue key
            $service->checkIn($res, auth()->user());

            $receiptNote = $receipt ? " • Receipt #{$receipt->receipt_number} issued to ledger" : "";

            Notification::make()
                ->title("Check-In Successful & Key Issued")
                ->body("Checked in to {$res->facility->name}{$receiptNote}" . ($depositPaise > 0 ? ' • Security deposit ₹' . number_format($depositPaise / 100, 2) . ' held.' : '.'))
                ->success()
                ->send();

            $this->showCheckInModal = false;
            $this->refreshRooms();
        } catch (FacilityNotReadyException $e) {
            Notification::make()
                ->title("Check-In Blocked: Room Not Ready")
                ->body($e->getMessage())
                ->warning()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title("Check-In Processing Error")
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function openCheckOut(int $reservationId): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('rooms.manage_reservations'), 403);
        $res = RoomReservation::with(['facility', 'folioCharges.bill', 'guest.person', 'affiliatedMember.person', 'affiliatedMember.club', 'sponsorMember.person', 'payer'])->findOrFail($reservationId);
        $summary = $res->getFolioSummary();

        $this->activeReservationId = $res->id;
        $this->checkoutPaymentMode = 'cash';
        $this->checkoutAmountRupees = round($summary['balance_due_paise'] / 100, 2);

        $this->activeReservationData = [
            'id' => $res->id,
            'reservation_number' => $res->reservation_number,
            'room_name' => $res->facility->name,
            'guest_name' => $res->occupant_name,
            'occupant_type' => $res->occupant_type,
            'occupant_badge' => $res->occupant_badge,
            'check_in_date' => $res->check_in_date->format('d M Y'),
            'check_out_date' => $res->check_out_date->format('d M Y'),
            'total_rupees' => $summary['room_charge_paise'] / 100,
            'paid_rupees' => $summary['room_paid_paise'] / 100,
            'security_deposit_rupees' => $summary['security_deposit_paise'] / 100,
            'folio_charges_rupees' => $summary['folio_charges_paise'] / 100,
            'total_bill_rupees' => $summary['total_bill_paise'] / 100,
            'total_advance_rupees' => $summary['total_advance_paise'] / 100,
            'balance_due_rupees' => $summary['balance_due_paise'] / 100,
            'refundable_deposit_rupees' => $summary['refundable_deposit_paise'] / 100,
            'folio_items' => $res->folioCharges->where('status', '!=', 'voided')->map(fn ($c) => [
                'bill_number' => $c->bill?->bill_number ?? ('CHG-' . $c->id),
                'department' => strtoupper((string) ($c->department_code ?? 'POS')),
                'description' => $c->description,
                'date_time' => $c->created_at?->format('d M, h:i A') ?? '',
                'status' => $c->status,
                'amount_rupees' => $c->amount_paise / 100,
            ])->values()->all(),
        ];

        $this->showCheckOutModal = true;
    }

    public function confirmCheckOut(): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('rooms.manage_reservations'), 403);
        if (!$this->activeReservationId) {
            return;
        }

        try {
            $service = app(RoomReservationService::class);
            $res = RoomReservation::with(['facility', 'folioCharges.bill', 'guest.person', 'sponsorMember.person'])->findOrFail($this->activeReservationId);
            $preSummary = $res->getFolioSummary();
            $collectedPaise = (int) round(((float) $this->checkoutAmountRupees) * 100);

            $checkedOut = $service->collectCheckoutSettlement(
                reservation: $res,
                paymentMode: $this->checkoutPaymentMode,
                collectedPaise: $collectedPaise,
                user: auth()->user(),
            );

            $checkedOut->load(['facility', 'folioCharges.bill', 'guest.person', 'sponsorMember.person']);
            $this->checkoutFolioPrintData = [
                'reservation_number' => $checkedOut->reservation_number,
                'room_name' => $checkedOut->facility->name,
                'guest_name' => $checkedOut->occupant_name,
                'check_in_date' => $checkedOut->check_in_date->format('d M Y'),
                'check_out_date' => $checkedOut->check_out_date->format('d M Y'),
                'checked_out_at' => now()->format('d M Y, h:i A'),
                'room_charge_rupees' => $preSummary['room_charge_paise'] / 100,
                'room_paid_rupees' => $preSummary['room_paid_paise'] / 100,
                'security_deposit_rupees' => $preSummary['security_deposit_paise'] / 100,
                'folio_charges_rupees' => $preSummary['folio_charges_paise'] / 100,
                'total_bill_rupees' => $preSummary['total_bill_paise'] / 100,
                'balance_paid_rupees' => $preSummary['balance_due_paise'] / 100,
                'refundable_deposit_rupees' => $preSummary['refundable_deposit_paise'] / 100,
                'payment_mode' => strtoupper($this->checkoutPaymentMode),
                'items' => $checkedOut->folioCharges->where('status', 'settled')->map(fn ($c) => [
                    'bill_number' => $c->bill?->bill_number ?? ('CHG-' . $c->id),
                    'description' => $c->description,
                    'date_time' => $c->created_at?->format('d M, h:i A') ?? '',
                    'amount_rupees' => $c->amount_paise / 100,
                ])->values()->all(),
            ];

            Notification::make()
                ->title("Check-Out Completed & Folio Settled")
                ->body("Settled {$res->facility->name} ({$checkedOut->reservation_number}). Room marked Dirty for housekeeping.")
                ->success()
                ->send();

            $this->showCheckOutModal = false;
            $this->showCheckoutFolioModal = true;
            $this->refreshRooms();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Check-Out Blocked')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function openHousekeeping(int $roomId, string $currentStatus): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('rooms.manage_reservations'), 403);
        $room = Facility::findOrFail($roomId);

        if (! $room->is_active) {
            Notification::make()
                ->title('Room Disabled in Facility Master')
                ->body("Re-enable {$room->name} under Club Master Setup -> Rooms & Facilities to resume operations.")
                ->warning()
                ->send();

            return;
        }

        $dateStr = Carbon::parse($this->selectedDate)->toDateString();
        $activeBlock = FacilityMaintenanceBlock::where('facility_id', $room->id)
            ->where('status', 'active')
            ->where('start_date', '<=', $dateStr)
            ->where('end_date', '>', $dateStr)
            ->first();

        $this->resetValidation();
        $this->selectedRoomId = $room->id;
        $this->selectedRoomName = $room->name;
        $this->housekeepingStatus = in_array($currentStatus, ['clean', 'dirty', 'maintenance'], true)
            ? $currentStatus
            : 'clean';
        $this->maintenanceReason = $activeBlock?->reason ?? 'Scheduled maintenance / repair';
        $this->maintenanceEndDate = $activeBlock?->end_date?->toDateString()
            ?? Carbon::parse($dateStr)->addDay()->toDateString();
        $this->showHousekeepingModal = true;
    }

    public function confirmHousekeeping(): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('rooms.manage_reservations'), 403);
        if (!$this->selectedRoomId) {
            return;
        }

        $rules = [
            'housekeepingStatus' => 'required|in:clean,dirty,maintenance',
        ];
        if ($this->housekeepingStatus === 'maintenance') {
            $rules['maintenanceReason'] = 'nullable|string|max:200';
            $rules['maintenanceEndDate'] = 'required|date|after:' . $this->selectedDate;
        }

        $this->validate($rules);

        try {
            $service = app(RoomReservationService::class);
            if ($this->housekeepingStatus === 'clean') {
                $service->markCleanedWithChecklist(
                    facilityId: $this->selectedRoomId,
                    checklist: ['Sanitized & Inspected via Room Rack'],
                    notes: 'Marked clean from Room Rack',
                    user: auth()->user(),
                );
            } else {
                $service->updateRoomOperationalStatus(
                    facilityId: $this->selectedRoomId,
                    targetStatus: $this->housekeepingStatus,
                    dateStr: $this->selectedDate,
                    maintenanceReason: $this->maintenanceReason,
                    maintenanceEndDate: $this->maintenanceEndDate,
                    user: auth()->user(),
                );
            }

            $statusLabel = match ($this->housekeepingStatus) {
                'clean' => 'Clean & Ready',
                'dirty' => 'Needs Cleaning (Dirty)',
                'maintenance' => 'Under Maintenance (until ' . Carbon::parse($this->maintenanceEndDate)->format('d M Y') . ')',
                default => ucfirst($this->housekeepingStatus),
            };

            Notification::make()
                ->title('Room Status Updated')
                ->body("Room {$this->selectedRoomName} is now {$statusLabel}.")
                ->success()
                ->send();

            $this->showHousekeepingModal = false;
            $this->refreshRooms();
        } catch (FacilityNotReadyException|RoomUnavailableException|\InvalidArgumentException $e) {
            Notification::make()
                ->title('Cannot Change Room Status')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function openPaymentModal(int $reservationId): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('rooms.manage_reservations'), 403);
        $res = RoomReservation::findOrFail($reservationId);
        $this->activeReservationId = $res->id;
        $unpaidPaise = max(0, $res->total_charge_paise - $res->paid_amount_paise);
        $this->paymentAmountRupees = (int) ($unpaidPaise / 100);
        $this->paymentMode = 'cash';
        $this->showCheckInModal = false;
        $this->showPaymentModal = true;
    }

    public function confirmAdvancePayment(): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('rooms.manage_reservations'), 403);
        if (!$this->activeReservationId || $this->paymentAmountRupees <= 0) {
            return;
        }

        try {
            $service = app(RoomReservationService::class);
            $res = RoomReservation::findOrFail($this->activeReservationId);
            $amountPaise = (int) round($this->paymentAmountRupees * 100);

            // 1. Process accommodation billing & receipt
            $receipt = $this->processAccommodationBilling(
                $res,
                $amountPaise,
                $this->paymentMode,
                'Accommodation advance/balance payment for ' . $res->reservation_number
            );

            // 2. Record payment on reservation
            $service->recordPayment($res, $amountPaise, auth()->user());
            $res->refresh();

            $receiptNote = $receipt ? " • Receipt #{$receipt->receipt_number} issued to ledger" : "";

            Notification::make()
                ->title("Payment Recorded")
                ->body("Payment of ₹" . number_format($this->paymentAmountRupees, 2) . " credited to reservation {$res->reservation_number}{$receiptNote}.")
                ->success()
                ->send();

            $this->showPaymentModal = false;

            // If check-in modal is open, refresh activeReservationData in real time
            if ($this->showCheckInModal && $this->activeReservationData) {
                $unpaidPaise = max(0, $res->total_charge_paise - $res->paid_amount_paise);
                $this->paymentAmountRupees = (int) ($unpaidPaise / 100);
                $this->activeReservationData['paid_rupees'] = $res->paid_amount_paise / 100;
                $this->activeReservationData['unpaid_rupees'] = $unpaidPaise / 100;
                $this->activeReservationData['is_fully_paid'] = $res->isFullyPaid();
            }

            $this->refreshRooms();
        } catch (\Throwable $e) {
            Notification::make()
                ->title("Payment Processing Error")
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function updatedNewBookingFacilityId($facilityId): void
    {
        $this->syncNewBookingTierTariff();
    }

    public function updatedNewBookingGuestType($guestType): void
    {
        if ($guestType !== 'member' && ($this->newBooking['payment_mode'] ?? '') === 'wallet') {
            $this->newBooking['payment_mode'] = 'cash';
        }
        $this->syncNewBookingTierTariff();
    }

    protected function syncNewBookingTierTariff(): void
    {
        $facilityId = $this->newBooking['facility_id'] ?? null;
        $facility = $facilityId
            ? Facility::with(['defaultTariff', 'affiliatedTariff', 'guestTariff'])->find($facilityId)
            : null;

        if (! $facility) {
            return;
        }

        $tier = $this->resolveRoomBookingTier();
        $tariff = $facility->resolveTariffForTier($tier);
        $rate = $tariff ? (int) round($tariff->rate_paise / 100) : 2500;

        $this->newBooking['rate_per_night_rupees'] = $rate;
        $this->newBooking['paid_amount_rupees'] = $rate;
    }

    protected function resolveRoomBookingTier(): string
    {
        return match ($this->newBooking['guest_type'] ?? 'guest') {
            'member' => Facility::TIER_MEMBER,
            'affiliated_member' => Facility::TIER_AFFILIATED_MEMBER,
            default => Facility::TIER_GUEST,
        };
    }

    public function openNewBookingModal(?int $facilityId = null): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('rooms.manage_reservations'), 403);
        $selectedFacility = $facilityId
            ? Facility::with(['defaultTariff', 'affiliatedTariff', 'guestTariff'])->find($facilityId)
            : Facility::with(['defaultTariff', 'affiliatedTariff', 'guestTariff'])->where('type', 'room')->where('is_active', true)->first();

        $tariff = $selectedFacility?->resolveTariffForTier(Facility::TIER_GUEST);
        $rateRupees = $tariff ? (int) round($tariff->rate_paise / 100) : 2500;

        $this->newBooking = [
            'facility_id' => $selectedFacility?->id,
            'guest_type' => 'guest',
            'guest_id' => null,
            'member_id' => null,
            'affiliated_member_id' => null,
            'sponsor_member_id' => null,
            'check_in_date' => $this->selectedDate,
            'check_out_date' => Carbon::parse($this->selectedDate)->addDay()->toDateString(),
            'rate_per_night_rupees' => $rateRupees,
            'paid_amount_rupees' => $rateRupees,
            'security_deposit_rupees' => 0,
            'payment_mode' => 'cash',
            'notes' => '',
        ];

        $this->showNewBookingModal = true;
    }

    public function confirmNewBooking(): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('rooms.manage_reservations'), 403);
        $rules = [
            'newBooking.facility_id' => 'required|exists:facilities,id',
            'newBooking.guest_type' => 'required|in:guest,member,affiliated_member',
            'newBooking.check_in_date' => 'required|date',
            'newBooking.check_out_date' => 'required|date|after:newBooking.check_in_date',
            'newBooking.rate_per_night_rupees' => 'required|numeric|min:0',
            'newBooking.paid_amount_rupees' => 'required|numeric|min:0',
        ];

        $guestType = $this->newBooking['guest_type'] ?? 'guest';
        if ($guestType === 'guest') {
            $rules['newBooking.guest_id'] = 'required|exists:guests,id';
        } elseif ($guestType === 'affiliated_member') {
            $rules['newBooking.affiliated_member_id'] = 'required|exists:affiliated_members,id';
        } else {
            $rules['newBooking.member_id'] = 'required|exists:members,id';
        }

        $this->validate($rules);

        try {
            $service = app(RoomReservationService::class);
            $facility = Facility::with(['defaultTariff', 'affiliatedTariff', 'guestTariff'])->findOrFail($this->newBooking['facility_id']);
            $tier = $this->resolveRoomBookingTier();
            $resolvedTariff = $facility->resolveTariffForTier($tier);
            $submittedRatePaise = (int) round(((float) $this->newBooking['rate_per_night_rupees']) * 100);

            if ($resolvedTariff && $submittedRatePaise !== (int) $resolvedTariff->rate_paise && ! Facility::canUserOverrideTariff(auth()->user())) {
                throw new \App\Domain\Shared\Exceptions\UnauthorizedActionException(
                    'Manual room rate override requires Manager or Tariff Management permission.'
                );
            }

            $isMemberBooking = $guestType === 'member';
            $isAffiliatedBooking = $guestType === 'affiliated_member';
            $guestId = $guestType === 'guest' ? ($this->newBooking['guest_id'] ?? null) : null;
            $affiliatedMemberId = $isAffiliatedBooking ? ($this->newBooking['affiliated_member_id'] ?? null) : null;
            $sponsorMemberId = $isMemberBooking
                ? ($this->newBooking['member_id'] ?? null)
                : ($this->newBooking['sponsor_member_id'] ?? null);

            if ($isAffiliatedBooking && in_array($this->newBooking['payment_mode'] ?? 'cash', ['wallet', 'prepaid'], true) && ! $sponsorMemberId) {
                throw new \InvalidArgumentException('Affiliated member room bookings require Cash/UPI unless sponsored by a Club Member.');
            }

            $payerType = match (true) {
                $isMemberBooking => Member::class,
                $isAffiliatedBooking => AffiliatedMember::class,
                default => Guest::class,
            };
            $payerId = match (true) {
                $isMemberBooking => $this->newBooking['member_id'],
                $isAffiliatedBooking => $affiliatedMemberId,
                default => $guestId,
            };

            $paidAmountPaise = (int) round(((float) $this->newBooking['paid_amount_rupees']) * 100);
            $depositAmountPaise = max(0, (int) round(((float) ($this->newBooking['security_deposit_rupees'] ?? 0)) * 100));

            $reservation = $service->createReservation([
                'facility_id' => $this->newBooking['facility_id'],
                'guest_id' => $guestId,
                'affiliated_member_id' => $affiliatedMemberId,
                'sponsor_member_id' => $sponsorMemberId,
                'payer_type' => $payerType,
                'payer_id' => $payerId,
                'tariff_tier' => $tier,
                'check_in_date' => $this->newBooking['check_in_date'],
                'check_out_date' => $this->newBooking['check_out_date'],
                'rate_per_night_paise' => $submittedRatePaise,
                'paid_amount_paise' => $paidAmountPaise,
                'security_deposit_paise' => 0,
                'housekeeping_status' => 'clean',
                'notes' => $this->newBooking['notes'],
            ], auth()->user());

            $receipt = null;
            if ($paidAmountPaise > 0) {
                $receipt = $this->processAccommodationBilling(
                    $reservation,
                    $paidAmountPaise,
                    $this->newBooking['payment_mode'] ?? 'cash',
                    'Stay advance on reservation ' . $reservation->reservation_number
                );
            }

            if ($depositAmountPaise > 0) {
                $reservation = $service->collectSecurityDeposit(
                    $reservation,
                    $depositAmountPaise,
                    $this->newBooking['payment_mode'] ?? 'cash',
                    auth()->user(),
                );
            }

            $receiptNote = $receipt ? " • Receipt #{$receipt->receipt_number} posted to ledger" : "";

            Notification::make()
                ->title("Reservation Created")
                ->body("Reservation {$reservation->reservation_number} confirmed for Room {$reservation->facility->name}{$receiptNote}.")
                ->success()
                ->send();

            $this->showNewBookingModal = false;
            $this->refreshRooms();
        } catch (RoomUnavailableException $e) {
            Notification::make()
                ->title("Room Unavailable")
                ->body($e->getMessage())
                ->danger()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title("Reservation Creation Error")
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Process financial billing for accommodation stay/advance.
     * Generates an official Bill, PaymentReceipt, and double-entry journal (1010/1020 -> 4030).
     */
    protected function processAccommodationBilling(
        RoomReservation $reservation,
        int $amountPaise,
        string $paymentMode = 'cash',
        string $notes = ''
    ): ?PaymentReceipt {
        if ($amountPaise <= 0) {
            return null;
        }

        $user = auth()->user() ?? User::first();

        // 1. Locate active shift for user, or Counter-1 (Reception), or any active shift
        $shift = Shift::where('user_id', $user->id)->where('status', ShiftStatus::OPEN)->first()
            ?? Shift::where('status', ShiftStatus::OPEN)->whereHas('counter', fn($q) => $q->where('code', 'COUNTER-1'))->first()
            ?? Shift::where('status', ShiftStatus::OPEN)->first();

        // 2. Auto-open a front-desk shift on Counter-1 if no shift is currently open
        if (!$shift) {
            $receptionCounter = Counter::where('code', 'COUNTER-1')->first() ?? Counter::first();
            if ($receptionCounter) {
                $shift = app(ShiftService::class)->openShift(
                    counterId: $receptionCounter->id,
                    userId: $user->id,
                    openingFloatPaise: 0,
                    notes: 'Front Desk Accommodation Deck auto-shift'
                );
            }
        }

        if (!$shift) {
            throw new \RuntimeException("No active shift available at the front desk to process the accommodation receipt.");
        }

        // 3. Determine payer/customer
        $customer = null;
        if ($reservation->payer_type && $reservation->payer_id) {
            $customer = app($reservation->payer_type)->find($reservation->payer_id);
        }
        if (!$customer) {
            $customer = $reservation->guest ?? $reservation->affiliatedMember ?? $reservation->sponsorMember;
        }
        if (!$customer) {
            $customer = Member::first() ?? Guest::first();
        }

        // If paying via wallet, payer must be a member
        if (in_array($paymentMode, ['wallet', 'prepaid'])) {
            if (!($customer instanceof Member)) {
                $customer = $reservation->sponsorMember;
            }
            if (!$customer || !($customer instanceof Member)) {
                throw new \InvalidArgumentException("Prepaid wallet payments require an active sponsoring Club Member.");
            }
        }

        $billingService = app(BillingService::class);
        $facility = $reservation->facility;

        $bill = $billingService->createDraftBill(
            shift: $shift,
            customer: $customer,
            departmentCode: 'accommodation',
            items: [
                [
                    'item_name' => "Room Stay - {$facility->name} ({$reservation->reservation_number})",
                    'quantity' => 1,
                    'unit_price_paise' => $amountPaise,
                    'tax_percent' => 0,
                ]
            ],
            idempotencyKey: 'res_bill_' . $reservation->id . '_' . time() . '_' . Str::random(6),
            notes: $notes ?: "Accommodation charge for {$reservation->reservation_number}",
            userId: $user->id
        );

        $tenderType = match ($paymentMode) {
            'upi', 'digital' => TenderType::DIGITAL,
            'wallet', 'prepaid' => TenderType::PREPAID,
            default => TenderType::CASH,
        };

        $result = $billingService->checkout(
            bill: $bill,
            tenders: [
                [
                    'tender_type' => $tenderType,
                    'amount_paise' => $amountPaise,
                ]
            ],
            userId: $user->id
        );

        return $result['receipts'][0] ?? null;
    }
}

