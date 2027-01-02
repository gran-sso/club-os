<?php

namespace App\Livewire\Waiter;

use App\Domain\Access\Models\Guest;
use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Models\PosHeldTab;
use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Models\Waiter;
use App\Domain\Billing\Services\KotPrintService;
use App\Domain\Facility\Models\RoomReservation;
use App\Domain\Integrations\Contracts\ReceiptPrinterInterface;
use App\Domain\Inventory\Models\InventoryItem;
use App\Domain\Inventory\Models\ServingMapping;
use App\Domain\Membership\Models\Member;
use App\Domain\Shared\Enums\ShiftStatus;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Tariff\Models\Department;
use App\Domain\Tariff\Models\Tariff;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class WaiterOrderApp extends Component
{
    public ?int $selectedShiftId = null;
    public ?string $selectedTable = null;
    public ?int $activeHeldTabId = null;

    // Customer state (Member-First Policy)
    public string $customerType = 'member'; // member | room_guest | guest
    public ?int $selectedMemberId = null;
    public ?int $selectedRoomReservationId = null;
    public ?int $selectedGuestId = null;
    public string $selectedCustomerName = '';
    public string $selectedCustomerIdentifier = '';
    public string $customerSearch = '';

    // Bearer & Order state
    public ?int $selectedWaiterId = null;
    public ?string $notes = null;

    // Menu & Cart state
    public string $viewStep = 'tables'; // tables | order | ticket
    public string $menuFilter = 'all'; // all | food | bar
    public string $menuSearch = '';
    public array $cart = [];
    public array $otPrintedMap = [];

    // Multi-serving picker
    public bool $showServingPicker = false;
    public string $servingItemTitle = '';
    public string $servingStockHint = '';
    public array $servingOptions = [];

    // Last sent OT confirmation
    public ?string $lastOrderTicketText = null;
    public ?int $lastOtRound = null;
    public ?string $lastTabNumber = null;

    public ?string $successMessage = null;
    public ?string $errorMessage = null;

    public function mount(): void
    {
        $user = auth('web')->user();
        abort_unless((bool) $user?->hasClubPermission('pos.take_orders'), 403, 'Access denied. Waiter order taking requires pos.take_orders permission.');

        $shifts = $this->openShifts;
        if ($shifts->isNotEmpty()) {
            $preferred = $shifts->first(fn (Shift $s) => (bool) $s->counter?->isBarTableGrid()) ?? $shifts->first();
            $this->selectedShiftId = $preferred?->id;
        }

        // Auto-select matching active waiter for logged-in user when possible
        $waiters = Waiter::active()->orderBy('code')->get();
        if ($waiters->isNotEmpty()) {
            $matched = $waiters->first(fn (Waiter $w) => strcasecmp(trim((string) $w->name), trim((string) $user->name)) === 0);
            $this->selectedWaiterId = $matched?->id ?? $waiters->first()->id;
        }
    }

    public function getOpenShiftsProperty(): Collection
    {
        return Shift::with('counter')
            ->where('status', ShiftStatus::OPEN)
            ->orderByDesc('opened_at')
            ->get();
    }

    public function getActiveShiftProperty(): ?Shift
    {
        if (! $this->selectedShiftId) {
            return null;
        }

        return Shift::with('counter')
            ->where('id', $this->selectedShiftId)
            ->where('status', ShiftStatus::OPEN)
            ->first();
    }

    public function getWaitersProperty(): Collection
    {
        return Waiter::active()->orderBy('code')->get();
    }

    public function getConfiguredTablesProperty(): array
    {
        $counter = $this->activeShift?->counter;
        if ($counter) {
            return $counter->getConfiguredTables();
        }

        $barCounter = Counter::where('is_active', true)->orderBy('id')->first();

        return $barCounter ? $barCounter->getConfiguredTables() : collect(range(1, 12))->map(fn (int $n) => "Table {$n}")->all();
    }

    public function getOpenTabsProperty(): Collection
    {
        if (! $this->activeShift) {
            return collect();
        }

        return PosHeldTab::with(['member.person', 'roomReservation.facility', 'guest.person', 'waiter'])
            ->forShift($this->activeShift->id)
            ->open()
            ->orderByDesc('updated_at')
            ->get();
    }

    public function getCheckedInRoomsProperty(): Collection
    {
        return RoomReservation::with(['facility', 'guest.person', 'sponsorMember.person'])
            ->where('status', 'checked_in')
            ->orderBy('facility_id')
            ->get();
    }

    public function getCustomerSearchResultsProperty(): array
    {
        $q = trim($this->customerSearch);
        if (mb_strlen($q) < 1) {
            return [];
        }

        $results = [];

        $members = Member::with(['person', 'category'])
            ->where(function ($query) use ($q) {
                $query->where('membership_number', 'LIKE', "%{$q}%")
                    ->orWhereHas('person', function ($p) use ($q) {
                        $p->where('first_name', 'LIKE', "%{$q}%")
                            ->orWhere('last_name', 'LIKE', "%{$q}%")
                            ->orWhere('phone', 'LIKE', "%{$q}%");
                    });
            })
            ->take(6)
            ->get();

        foreach ($members as $m) {
            $results[] = [
                'type' => 'member',
                'id' => $m->id,
                'label' => trim(($m->person?->first_name ?? '') . ' ' . ($m->person?->last_name ?? '')),
                'sub' => $m->membership_number . ' • ' . ($m->category?->name ?? 'Member'),
                'status' => $m->status?->value ?? (string) $m->status,
            ];
        }

        $guests = Guest::with(['person', 'sponsor.person'])
            ->whereNotIn('status', ['barred', 'banned', 'revoked'])
            ->whereHas('person', function ($p) use ($q) {
                $p->where('first_name', 'LIKE', "%{$q}%")
                    ->orWhere('last_name', 'LIKE', "%{$q}%")
                    ->orWhere('phone', 'LIKE', "%{$q}%");
            })
            ->orderByDesc('id')
            ->take(4)
            ->get();

        foreach ($guests as $g) {
            $results[] = [
                'type' => 'guest',
                'id' => $g->id,
                'label' => $g->name,
                'sub' => 'Guest • Sponsor: ' . ($g->sponsor?->membership_number ?? 'Club'),
                'status' => 'active',
            ];
        }

        return $results;
    }

    public function getMenuCatalogProperty(): array
    {
        $menuDepts = Department::posMenuCodes();
        $query = Tariff::with(['servingMapping.inventoryItem'])
            ->where('is_active', true)
            ->whereIn('department_code', $menuDepts);

        if ($this->menuFilter !== 'all' && in_array($this->menuFilter, $menuDepts, true)) {
            $query->where('department_code', $this->menuFilter);
        }

        $search = trim($this->menuSearch);
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('code', 'LIKE', "%{$search}%")
                    ->orWhereHas('servingMapping.inventoryItem', fn ($inv) => $inv->where('name', 'LIKE', "%{$search}%"));
            });
        }

        $tariffs = $query->orderBy('department_code')->orderBy('name')->take(60)->get();

        $groupedInventory = [];
        $cards = [];

        foreach ($tariffs as $tariff) {
            $invItem = $tariff->servingMapping?->inventoryItem;
            if ($invItem) {
                if (isset($groupedInventory[$invItem->id])) {
                    continue;
                }
                $allMappings = ServingMapping::with('tariff')
                    ->where('inventory_item_id', $invItem->id)
                    ->whereHas('tariff', fn ($t) => $t->where('is_active', true))
                    ->get();

                if ($allMappings->count() > 1) {
                    $groupedInventory[$invItem->id] = true;
                    $cards[] = [
                        'key' => 'inv-' . $invItem->id,
                        'tariff_id' => $tariff->id,
                        'inventory_item_id' => $invItem->id,
                        'name' => $invItem->name,
                        'department_code' => $tariff->department_code,
                        'multi_serving' => true,
                        'serving_count' => $allMappings->count(),
                        'rate_display' => 'From ₹' . number_format($allMappings->min(fn ($m) => ($m->tariff->rate_paise ?? 0) / 100), 0),
                        'stock_qty' => (float) $invItem->current_stock_qty,
                        'base_unit' => $invItem->base_unit,
                    ];
                    continue;
                }
            }

            $taxPaise = (int) round(($tariff->rate_paise * (float) $tariff->tax_percent) / 100);
            $cards[] = [
                'key' => 'tar-' . $tariff->id,
                'tariff_id' => $tariff->id,
                'inventory_item_id' => $invItem?->id,
                'name' => $tariff->name,
                'code' => $tariff->code,
                'department_code' => $tariff->department_code,
                'multi_serving' => false,
                'serving_name' => $tariff->servingMapping?->serving_name ?? 'Unit',
                'rate_display' => '₹' . number_format(($tariff->rate_paise + $taxPaise) / 100, 0),
                'stock_qty' => $invItem ? (float) $invItem->current_stock_qty : null,
                'base_unit' => $invItem?->base_unit,
            ];
        }

        return $cards;
    }

    public function selectTable(string $tableName): void
    {
        $this->authorizeWaiter();
        $this->clearMessages();

        if (! $this->activeShift) {
            $this->errorMessage = 'No open counter shift available. Ask cashier to open a shift first.';
            return;
        }

        $normalized = mb_strtolower(trim($tableName));
        $existing = PosHeldTab::forShift($this->activeShift->id)
            ->open()
            ->get()
            ->first(fn (PosHeldTab $tab) => mb_strtolower(trim((string) $tab->table_identifier)) === $normalized);

        if ($existing) {
            $this->loadTab($existing->id);
            return;
        }

        $this->resetOrderState();
        $this->selectedTable = trim($tableName);
        $this->viewStep = 'order';
    }

    public function startCustomOrder(): void
    {
        $this->authorizeWaiter();
        $this->clearMessages();

        if (! $this->activeShift) {
            $this->errorMessage = 'No open counter shift available. Ask cashier to open a shift first.';
            return;
        }

        $this->resetOrderState();
        $this->selectedTable = null;
        $this->viewStep = 'order';
    }

    public function loadTab(int $tabId): void
    {
        $this->authorizeWaiter();
        $this->clearMessages();

        $tab = PosHeldTab::with(['member.person', 'roomReservation.facility', 'guest.person'])->find($tabId);
        if (! $tab || $tab->status !== 'open') {
            $this->errorMessage = 'Tab is already settled or unavailable.';
            return;
        }

        $this->activeHeldTabId = $tab->id;
        $this->selectedTable = $tab->table_identifier;
        $this->customerType = $tab->customer_type ?: 'member';
        $this->selectedMemberId = $tab->member_id;
        $this->selectedRoomReservationId = $tab->room_reservation_id;
        $this->selectedGuestId = $tab->guest_id;
        $this->selectedCustomerName = $tab->customer_name;
        $this->selectedCustomerIdentifier = $tab->customer_identifier;
        $this->selectedWaiterId = $tab->waiter_id ?? $this->selectedWaiterId;
        $this->notes = $tab->notes;
        $this->cart = is_array($tab->cart_items) ? $tab->cart_items : [];
        $this->otPrintedMap = is_array($tab->ot_printed_quantities) ? $tab->ot_printed_quantities : [];
        $this->viewStep = 'order';
    }

    public function selectMember(int $memberId): void
    {
        $this->authorizeWaiter();
        $this->clearMessages();

        $member = Member::with('person')->find($memberId);
        if (! $member) {
            return;
        }

        $statusVal = $member->status?->value ?? (string) $member->status;
        if (in_array($statusVal, ['suspended', 'terminated', 'expired'], true)) {
            $this->errorMessage = "Member {$member->name} ({$member->membership_number}) is {$statusVal}. Refer to Counter Desk.";
            return;
        }

        $this->customerType = 'member';
        $this->selectedMemberId = $member->id;
        $this->selectedRoomReservationId = null;
        $this->selectedGuestId = null;
        $this->selectedCustomerName = $member->name;
        $this->selectedCustomerIdentifier = $member->membership_number;
        $this->customerSearch = '';
    }

    public function selectRoomGuest(int $reservationId): void
    {
        $this->authorizeWaiter();
        $this->clearMessages();

        $res = RoomReservation::with(['facility', 'guest.person', 'sponsorMember.person'])->find($reservationId);
        if (! $res || $res->status !== 'checked_in') {
            $this->errorMessage = 'Room guest reservation is not currently checked in.';
            return;
        }

        $occupantName = $res->guest?->name ?? $res->sponsorMember?->name ?? 'Room Occupant';
        $this->customerType = 'room_guest';
        $this->selectedRoomReservationId = $res->id;
        $this->selectedGuestId = $res->guest_id;
        $this->selectedMemberId = $res->sponsor_member_id;
        $this->selectedCustomerName = "{$occupantName} ({$res->facility->name})";
        $this->selectedCustomerIdentifier = $res->facility->code;
        $this->customerSearch = '';

        if (! $this->selectedTable) {
            $this->selectedTable = $res->facility->name;
        }
    }

    public function selectGuest(int $guestId): void
    {
        $this->authorizeWaiter();
        $this->clearMessages();

        $guest = Guest::with(['person', 'sponsor.person'])->find($guestId);
        if (! $guest || in_array($guest->status, ['barred', 'banned', 'revoked'], true)) {
            $this->errorMessage = 'Guest is not permitted for service.';
            return;
        }

        $this->customerType = 'guest';
        $this->selectedGuestId = $guest->id;
        $this->selectedMemberId = null;
        $this->selectedRoomReservationId = null;
        $this->selectedCustomerName = $guest->name;
        $this->selectedCustomerIdentifier = 'GUEST-' . $guest->id;
        $this->customerSearch = '';
    }

    public function clearCustomer(): void
    {
        if ($this->activeHeldTabId) {
            return;
        }

        $this->selectedMemberId = null;
        $this->selectedRoomReservationId = null;
        $this->selectedGuestId = null;
        $this->selectedCustomerName = '';
        $this->selectedCustomerIdentifier = '';
    }

    public function openServingOptions(int $inventoryItemId): void
    {
        $this->authorizeWaiter();
        $inv = InventoryItem::find($inventoryItemId);
        if (! $inv) {
            return;
        }

        $mappings = ServingMapping::with('tariff')
            ->where('inventory_item_id', $inv->id)
            ->whereHas('tariff', fn ($q) => $q->where('is_active', true))
            ->get();

        $this->servingItemTitle = $inv->name;
        $this->servingStockHint = number_format((float) $inv->current_stock_qty, 2) . ' ' . $inv->base_unit . ' in stock';
        $this->servingOptions = $mappings->map(function (ServingMapping $m) {
            $tax = (int) round(($m->tariff->rate_paise * (float) $m->tariff->tax_percent) / 100);
            return [
                'tariff_id' => $m->tariff->id,
                'serving_name' => $m->serving_name,
                'serving_qty' => (float) $m->serving_qty,
                'net_rupees' => number_format(($m->tariff->rate_paise + $tax) / 100, 2),
            ];
        })->values()->all();
        $this->showServingPicker = true;
    }

    public function closeServingOptions(): void
    {
        $this->showServingPicker = false;
        $this->servingOptions = [];
    }

    public function addItemToCart(int $tariffId, bool $fromServingPicker = false): void
    {
        $this->authorizeWaiter();
        $this->clearMessages();

        $tariff = Tariff::with('servingMapping.inventoryItem')->find($tariffId);
        if (! $tariff || ! $tariff->is_active) {
            $this->errorMessage = 'Selected menu item is inactive or unavailable.';
            return;
        }

        $allowZeroStock = (bool) SystemSetting::get('pos_allow_zero_stock_sales', false);
        $mapping = $tariff->servingMapping;
        if (! $allowZeroStock && $mapping?->inventoryItem) {
            $available = (float) $mapping->inventoryItem->current_stock_qty;
            $requiredPerUnit = (float) $mapping->serving_qty;
            $existingQty = collect($this->cart)->where('tariff_id', $tariff->id)->sum('quantity');
            if ($available < ($existingQty + 1) * $requiredPerUnit) {
                $this->errorMessage = "Insufficient stock for {$tariff->name} (Available: {$available} {$mapping->inventoryItem->base_unit}).";
                return;
            }
        }

        if ($fromServingPicker) {
            $this->closeServingOptions();
        }

        foreach ($this->cart as &$line) {
            if ((int) ($line['tariff_id'] ?? 0) === $tariff->id) {
                $line['quantity'] = (int) $line['quantity'] + 1;
                return;
            }
        }

        $this->cart[] = [
            'tariff_id' => $tariff->id,
            'code' => $tariff->code,
            'name' => $tariff->name,
            'serving_name' => $mapping?->serving_name ?? 'Unit',
            'department_code' => $tariff->department_code,
            'quantity' => 1,
            'unit_price_paise' => (int) $tariff->rate_paise,
            'tax_percent' => (float) $tariff->tax_percent,
        ];
    }

    public function updateQuantity(int $index, int $delta): void
    {
        $this->authorizeWaiter();
        $this->clearMessages();

        if (! isset($this->cart[$index])) {
            return;
        }

        $key = ($this->cart[$index]['tariff_id'] ?? $this->cart[$index]['code'] ?? 'item') . '|' . ($this->cart[$index]['serving_name'] ?? '');
        $alreadySentQty = (float) ($this->otPrintedMap[$key] ?? 0);
        $newQty = (int) $this->cart[$index]['quantity'] + $delta;

        if ($newQty < $alreadySentQty) {
            $this->errorMessage = "Cannot reduce below already-sent OT quantity ({$alreadySentQty}). Ask Counter POS cashier to adjust/void.";
            return;
        }

        if ($newQty <= 0) {
            unset($this->cart[$index]);
            $this->cart = array_values($this->cart);
            return;
        }

        $this->cart[$index]['quantity'] = $newQty;
    }

    public function removeFromCart(int $index): void
    {
        $this->authorizeWaiter();
        $this->clearMessages();

        if (! isset($this->cart[$index])) {
            return;
        }

        $key = ($this->cart[$index]['tariff_id'] ?? $this->cart[$index]['code'] ?? 'item') . '|' . ($this->cart[$index]['serving_name'] ?? '');
        $alreadySentQty = (float) ($this->otPrintedMap[$key] ?? 0);
        if ($alreadySentQty > 0) {
            $this->errorMessage = "Item already fired to Kitchen/Bar OT ({$alreadySentQty}). Cashier handles voids at Counter POS.";
            return;
        }

        unset($this->cart[$index]);
        $this->cart = array_values($this->cart);
    }

    public function getCartTotalsProperty(): array
    {
        $gross = 0;
        $tax = 0;
        $totalQty = 0;

        foreach ($this->cart as $line) {
            $qty = (int) ($line['quantity'] ?? 0);
            $unit = (int) ($line['unit_price_paise'] ?? 0);
            $taxPct = (float) ($line['tax_percent'] ?? 0);
            $lineGross = $unit * $qty;
            $lineTax = (int) round(($lineGross * $taxPct) / 100);
            $gross += $lineGross;
            $tax += $lineTax;
            $totalQty += $qty;
        }

        return [
            'gross_paise' => $gross,
            'tax_paise' => $tax,
            'net_paise' => $gross + $tax,
            'total_qty' => $totalQty,
        ];
    }

    public function sendOrderTicket(ReceiptPrinterInterface $printer): void
    {
        $this->authorizeWaiter();
        $this->clearMessages();

        $shift = $this->activeShift;
        if (! $shift) {
            $this->errorMessage = 'No open counter shift available. Ask the counter cashier to open a shift.';
            return;
        }

        if (empty($this->cart)) {
            $this->errorMessage = 'Add at least one item before sending an Order Ticket.';
            return;
        }

        if (! $this->selectedMemberId && ! $this->selectedRoomReservationId && ! $this->selectedGuestId) {
            $this->errorMessage = 'Select a Member, Checked-In Room Guest, or Registered Guest first.';
            return;
        }

        $totals = $this->cartTotals;
        $printedMap = $this->otPrintedMap;
        $newPrintedMap = $printedMap;
        $deltaItems = [];

        foreach ($this->cart as $item) {
            $key = ($item['tariff_id'] ?? $item['code'] ?? 'item') . '|' . ($item['serving_name'] ?? '');
            $currQty = (float) ($item['quantity'] ?? 1);
            $prevQty = (float) ($printedMap[$key] ?? 0);
            $diffQty = round($currQty - $prevQty, 2);

            if ($diffQty > 0) {
                $deltaItems[] = [
                    'name' => $item['name'] ?? 'Item',
                    'serving_name' => $item['serving_name'] ?? null,
                    'quantity' => $diffQty,
                    'department_code' => $item['department_code'] ?? 'bar',
                ];
                $newPrintedMap[$key] = $currQty;
            }
        }

        if (empty($deltaItems)) {
            $this->errorMessage = 'No newly added items to send since the previous Order Ticket round.';
            return;
        }

        if ($this->activeHeldTabId) {
            $tab = PosHeldTab::find($this->activeHeldTabId);
            if (! $tab || $tab->status !== 'open') {
                $this->errorMessage = 'Existing tab was already settled at Counter POS. Start a fresh table order.';
                return;
            }
            $round = (int) ($tab->ot_round_count ?? 0) + 1;
            $tab->update([
                'table_identifier' => $this->selectedTable,
                'waiter_id' => $this->selectedWaiterId,
                'notes' => $this->notes,
                'cart_items' => $this->cart,
                'gross_amount_paise' => $totals['gross_paise'],
                'discount_amount_paise' => 0,
                'tax_amount_paise' => $totals['tax_paise'],
                'net_amount_paise' => $totals['net_paise'],
                'ot_round_count' => $round,
                'ot_printed_quantities' => $newPrintedMap,
            ]);
        } else {
            $nextSeq = PosHeldTab::where('shift_id', $shift->id)->count() + 1;
            $tab = PosHeldTab::create([
                'shift_id' => $shift->id,
                'counter_id' => $shift->counter_id,
                'tab_number' => sprintf('TAB-%02d', $nextSeq),
                'customer_type' => $this->customerType,
                'member_id' => $this->selectedMemberId,
                'room_reservation_id' => $this->selectedRoomReservationId,
                'guest_id' => $this->selectedGuestId,
                'customer_name' => $this->selectedCustomerName,
                'customer_identifier' => $this->selectedCustomerIdentifier ?: 'MEMBER',
                'table_identifier' => $this->selectedTable,
                'waiter_id' => $this->selectedWaiterId,
                'notes' => $this->notes,
                'cart_items' => $this->cart,
                'gross_amount_paise' => $totals['gross_paise'],
                'discount_amount_paise' => 0,
                'tax_amount_paise' => $totals['tax_paise'],
                'net_amount_paise' => $totals['net_paise'],
                'ot_round_count' => 1,
                'ot_printed_quantities' => $newPrintedMap,
                'status' => 'open',
                'created_by' => auth()->id(),
            ]);
            $round = 1;
            $this->activeHeldTabId = $tab->id;
        }

        $this->otPrintedMap = $newPrintedMap;
        $waiterName = $this->selectedWaiterId ? Waiter::find($this->selectedWaiterId)?->display_name : auth()->user()?->name;

        $kotService = app(KotPrintService::class);
        $dispatchedJobs = $kotService->dispatchOrderTicketJobs(
            items: $deltaItems,
            customerName: $tab->customer_name,
            customerIdentifier: $tab->customer_identifier,
            tableNumber: $tab->table_identifier,
            waiterName: $waiterName,
            counterName: $shift->counter?->name ?? 'Counter POS',
            roundNumber: $round,
            tabNumber: $tab->tab_number,
            notes: $tab->notes,
            posHeldTabId: $tab->id,
            shiftId: $shift->id,
            waiterId: $this->selectedWaiterId,
            userId: auth()->id()
        );

        $this->lastOrderTicketText = $dispatchedJobs->isNotEmpty()
            ? $dispatchedJobs->pluck('rendered_text')->implode("\n\n")
            : $printer->render80mmOrderTicket(
                items: $deltaItems,
                customerName: $tab->customer_name,
                customerIdentifier: $tab->customer_identifier,
                tableNumber: $tab->table_identifier,
                waiterName: $waiterName,
                counterName: $shift->counter?->name ?? 'Counter POS',
                roundNumber: $round,
                tabNumber: $tab->tab_number,
                notes: $tab->notes
            );
        $this->lastOtRound = $round;
        $this->lastTabNumber = $tab->tab_number;
        $this->viewStep = 'ticket';

        $jobTags = $dispatchedJobs->map(fn ($j) => strtoupper($j->ticket_type) . ' ' . $j->job_number)->implode(' • ');
        $this->successMessage = "OT Round #{$round} sent ({$tab->tab_number}" . ($jobTags !== '' ? " — {$jobTags}" : '') . ').';
    }

    public function backToTables(): void
    {
        $this->clearMessages();
        $this->resetOrderState();
        $this->viewStep = 'tables';
    }

    protected function resetOrderState(): void
    {
        $this->activeHeldTabId = null;
        $this->selectedTable = null;
        $this->customerType = 'member';
        $this->selectedMemberId = null;
        $this->selectedRoomReservationId = null;
        $this->selectedGuestId = null;
        $this->selectedCustomerName = '';
        $this->selectedCustomerIdentifier = '';
        $this->customerSearch = '';
        $this->notes = null;
        $this->cart = [];
        $this->otPrintedMap = [];
        $this->lastOrderTicketText = null;
        $this->lastOtRound = null;
        $this->lastTabNumber = null;
    }

    protected function authorizeWaiter(): void
    {
        abort_unless((bool) auth('web')->user()?->hasClubPermission('pos.take_orders'), 403, 'Access denied.');
    }

    protected function clearMessages(): void
    {
        $this->successMessage = null;
        $this->errorMessage = null;
    }

    public function render()
    {
        return view('livewire.waiter.waiter-order-app');
    }
}
