<?php

namespace App\Filament\Pages;

use App\Domain\Facility\Models\HousekeepingLog;
use App\Domain\Facility\Services\RoomReservationService;
use App\Domain\Inventory\Models\InventoryItem;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\Services\InventoryService;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Shared\Services\LicenseManager;
use App\Domain\Tariff\Models\Department;
use App\Domain\Tariff\Models\Facility;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class HousekeepingPage extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|\UnitEnum|null $navigationGroup = 'Operations & Front Desk';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Housekeeping & Consumables';

    protected static ?string $title = 'Housekeeping Division & Facility Consumables';

    protected static ?string $slug = 'housekeeping';

    protected string $view = 'filament.pages.housekeeping';

    public static function canAccess(): bool
    {
        if (! LicenseManager::isActive('lodging')) {
            return false;
        }

        $user = auth()->user();

        return (bool) ($user && $user->hasClubPermission('rooms.housekeeping'));
    }

    public array $selectedChecklist = [];

    public ?string $cleaningNotes = null;

    // Internal consumable stock issue form state
    public ?int $consumableItemId = null;
    public string $consumableDepartment = 'accommodation';
    public ?int $consumableFacilityId = null;
    public float $consumableQty = 1;
    public string $consumableReason = 'Room turnaround / amenities restock';

    public function mount(): void
    {
        $this->selectedChecklist = SystemSetting::housekeepingChecklist();
    }

    public function getChecklistItemsProperty(): array
    {
        return SystemSetting::housekeepingChecklist();
    }

    public function getDepartmentOptionsProperty(): array
    {
        return Department::optionsMap($this->consumableDepartment);
    }

    public function getRoomsProperty()
    {
        return Facility::with('lastCleanedBy')
            ->where('type', 'room')
            ->orderBy('code')
            ->get();
    }

    public function getAllFacilitiesProperty()
    {
        return Facility::where('is_active', true)->orderBy('type')->orderBy('name')->get();
    }

    public function getConsumableItemsProperty()
    {
        return InventoryItem::where('is_active', true)
            ->orderByRaw("CASE WHEN department_code IN ('accommodation', 'sports', 'hall', 'food') THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();
    }

    public function getRecentLogsProperty()
    {
        return HousekeepingLog::with(['facility', 'performedBy'])
            ->orderByDesc('performed_at')
            ->take(15)
            ->get();
    }

    public function getRecentConsumableIssuesProperty()
    {
        return InventoryMovement::with(['item', 'facility', 'user'])
            ->where('type', 'internal_issue')
            ->orderByDesc('created_at')
            ->take(15)
            ->get();
    }

    public function markRoomClean(int $facilityId): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('rooms.housekeeping'), 403);

        try {
            app(RoomReservationService::class)->markCleanedWithChecklist(
                facilityId: $facilityId,
                checklist: array_values($this->selectedChecklist),
                notes: $this->cleaningNotes,
                user: auth()->user(),
            );

            $facility = Facility::find($facilityId);
            $this->cleaningNotes = null;

            Notification::make()
                ->title('Room Marked Clean & Ready')
                ->body(($facility?->name ?? 'Room') . ' passed housekeeping inspection.')
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Unable to Mark Clean')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function markRoomDirty(int $facilityId): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('rooms.housekeeping'), 403);

        try {
            app(RoomReservationService::class)->updateRoomOperationalStatus(
                facilityId: $facilityId,
                targetStatus: 'dirty',
                dateStr: now()->toDateString(),
                user: auth()->user(),
            );

            HousekeepingLog::create([
                'facility_id' => $facilityId,
                'action' => 'marked_dirty',
                'status_before' => 'clean',
                'status_after' => 'dirty',
                'notes' => 'Flagged for housekeeping attention',
                'performed_by_user_id' => auth()->id(),
                'performed_at' => now(),
            ]);

            Notification::make()
                ->title('Room Flagged Dirty')
                ->body('Room added to housekeeping turnaround queue.')
                ->warning()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Action Blocked')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function issueConsumable(): void
    {
        abort_unless((bool) auth()->user()?->hasAnyClubPermission(['stock.issue_internal', 'rooms.housekeeping']), 403);

        $this->validate([
            'consumableItemId' => 'required|exists:inventory_items,id',
            'consumableDepartment' => 'required|in:accommodation,sports,hall,food,bar,card_room,admin',
            'consumableQty' => 'required|numeric|min:0.001',
            'consumableReason' => 'required|string|max:240',
        ]);

        try {
            $item = InventoryItem::findOrFail($this->consumableItemId);
            app(InventoryService::class)->issueInternalConsumable(
                item: $item,
                qty: (float) $this->consumableQty,
                departmentCode: $this->consumableDepartment,
                reason: $this->consumableReason,
                facilityId: $this->consumableFacilityId,
                actor: auth()->user(),
            );

            if ($this->consumableFacilityId) {
                $fac = Facility::find($this->consumableFacilityId);
                HousekeepingLog::create([
                    'facility_id' => $this->consumableFacilityId,
                    'action' => 'consumable_issued',
                    'status_before' => $fac?->housekeeping_status,
                    'status_after' => $fac?->housekeeping_status,
                    'notes' => "Issued {$this->consumableQty} {$item->base_unit} of {$item->name}: {$this->consumableReason}",
                    'performed_by_user_id' => auth()->id(),
                    'performed_at' => now(),
                ]);
            }

            Notification::make()
                ->title('Consumable Issued & Stock Updated')
                ->body("Issued {$this->consumableQty} {$item->base_unit} of {$item->name} to {$this->consumableDepartment} (COGS 5025 posted).")
                ->success()
                ->send();

            $this->consumableQty = 1;
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Stock Issue Failed')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }
}
