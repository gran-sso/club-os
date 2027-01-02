<?php

namespace App\Livewire;

use App\Domain\Access\Models\Guest;
use App\Domain\Access\Services\GuestService;
use App\Domain\Access\Services\MemberGateTokenService;
use App\Domain\Billing\Models\Bill;
use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Models\PaymentReceipt;
use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Billing\Services\KotPrintService;
use App\Domain\Billing\Services\PromotionService;
use App\Domain\Billing\Services\ShiftService;
use App\Domain\Facility\Models\RoomReservation;
use App\Domain\Facility\Services\RoomReservationService;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Services\ExpenseService;
use App\Domain\Integrations\Contracts\ReceiptPrinterInterface;
use App\Domain\Inventory\Models\InventoryItem;
use App\Domain\Inventory\Models\ServingMapping;
use App\Domain\Membership\Models\Card;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Services\CardService;
use App\Domain\Prepaid\Services\WalletService;
use App\Domain\Billing\Models\PosHeldTab;
use App\Domain\Billing\Models\Waiter;
use App\Domain\Shared\Enums\BillStatus;
use App\Domain\Shared\Enums\ShiftStatus;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Tariff\Models\Tariff;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class CounterPos extends Component
{
    // Shift state
    public ?Shift $activeShift = null;
    public int $selectedCounterId = 1;
    public float $openingFloat = 2000.00;
    public ?float $closingCashCounted = null;
    public ?string $shiftNotes = null;

    // Customer & Search state
    public string $searchQuery = '';
    public array $customerSearchResults = [];
    public int $highlightedCustomerIndex = 0;
    public ?Member $selectedMember = null;
    public ?Card $activeCard = null;
    public int $memberWalletBalancePaise = 0;

    // Resident Room Guest state
    public ?RoomReservation $selectedRoomReservation = null;
    public ?Guest $selectedGuest = null;
    public string $customerType = 'member'; // 'member' or 'room_guest'

    // Held Tabs / Running Bar Tabs State
    public ?int $activeHeldTabId = null;
    public ?string $tabTableIdentifier = null; // e.g. "Table 4", "Bar 2"
    public ?string $tabNotes = null;
    public bool $showHoldTabModal = false;
    public bool $showHeldTabsListModal = false;
    public string $heldTabSearch = '';

    // Bar Counter Table Grid Mode state ('tables' = equal table squares grid, 'order' = active table order)
    public string $barGridView = 'tables';

    // Existing Open Tab Prompt State
    public bool $showExistingTabPromptModal = false;
    public ?int $promptExistingTabId = null;
    public array $existingOpenTabsList = [];

    // View Mode: 'grid' (Touch Cards) or 'compact' (Searchable List)
    public string $viewMode = 'grid';

    // Item Search state
    public string $itemSearch = '';
    public array $itemSearchResults = [];
    public int $highlightedItemIndex = 0;

    // Multiple Serving Modal state
    public bool $showServingModal = false;
    public ?int $servingInventoryItemId = null;
    public string $servingItemName = '';
    public string $servingItemStockText = '';
    public array $servingItemOptions = [];
    public int $highlightedServingIndex = 0;

    // Cart & Sales state
    public array $cart = [];
    public float $cartGross = 0.00;
    public float $cartDiscount = 0.00;
    public float $cartTax = 0.00;
    public float $cartNet = 0.00;

    // Recharge state
    public float $rechargeAmount = 1000.00;
    public string $rechargeTender = 'cash';
    public ?string $rechargeRef = null;

    // Guest Registration state for guest passes
    public bool $isGuestSale = false;
    public string $guestFirstName = '';
    public string $guestLastName = '';
    public string $guestPhone = '';

    // Waiter / Bearer Attribution & Table state
    public ?int $selectedWaiterId = null;
    public ?string $tableNumber = null;
    public ?string $accompanyingGuestName = null;

    // Optional Gratuity / Tip state
    public float $tipAmount = 0.00;

    // Unsettled Walk-Out Recording state
    public bool $showUnsettledWalkoutModal = false;
    public string $unsettledWalkoutReason = 'Member left counter without making payment';

    // Outstanding Unsettled Dues Detection & Enforced Lockout state
    public bool $hasOutstandingUnsettledBills = false;
    public array $outstandingBillsList = [];
    public int $outstandingTotalPaise = 0;
    public bool $showOutstandingDuesModal = false;
    public ?int $settlingBillId = null;
    public float $settlingBillTipAmount = 0.00;
    public string $settlingTenderType = 'prepaid';

    // Payment Confirmation Modal & Idempotency state
    public bool $showPaymentConfirmModal = false;
    public ?string $pendingTenderType = null;
    public bool $isProcessingPayment = false;

    // Receipt Modal state
    public bool $showReceiptModal = false;
    public string $receiptContent = '';
    public ?string $lastReceiptNumber = null;
    public bool $resetCustomerOnReceiptClose = false;
    public bool $isTableCheckReceipt = false;
    public bool $isOrderTicketReceipt = false;
    public bool $isShiftHandoverSlip = false;
    public bool $isUpiQrSlip = false;
    public ?array $receiptUpiQr = null;

    // Shift Handover & Summary state
    public bool $showShiftSummaryModal = false;
    public ?array $currentShiftDetails = null;

    // Counter Petty-Cash Expense state
    public bool $showPettyCashModal = false;
    public string $pettyCashPayee = '';
    public ?float $pettyCashAmount = null;
    public ?int $pettyCashAccountId = null;
    public ?string $pettyCashRef = null;
    public ?string $pettyCashNotes = null;
    public ?string $pettyCashIdempotencyKey = null;

    // On-Demand Wallet Recharge Modal state
    public bool $showRechargeModal = false;

    // Close Shift / Reconciliation Modal state
    public bool $showCloseShiftModal = false;

    // Notifications
    public ?string $successMessage = null;
    public ?string $errorMessage = null;

    public function mount(): void
    {
        abort_unless((bool) auth('web')->user()?->hasClubPermission('counter.operate'), 403, 'Access denied. You do not have Counter POS access.');

        $this->openingFloat = (float) \App\Domain\Shared\Models\SystemSetting::get('default_opening_float', 2000.00);
        $this->refreshActiveShift();
    }

    public function getWaitersProperty(): Collection
    {
        return Waiter::active()->orderBy('code')->get();
    }

    public function setTip(float $amount): void
    {
        $this->tipAmount = max(0, round($amount, 2));
    }

    public function refreshActiveShift(): void
    {
        $this->activeShift = Shift::where('user_id', auth()->id())
            ->where('status', ShiftStatus::OPEN)
            ->with(['counter', 'cashMovements', 'paymentReceipts'])
            ->first();
    }

    public function openShift(ShiftService $shiftService): void
    {
        $this->clearMessages();

        if (! auth('web')->user()?->hasClubPermission('counter.operate')) {
            $this->errorMessage = 'Access denied. Counter shift operations require counter.operate permission.';
            return;
        }

        try {
            $this->activeShift = $shiftService->openShift(
                counterId: $this->selectedCounterId,
                userId: auth()->id(),
                openingFloatPaise: (int) round($this->openingFloat * 100),
                notes: $this->shiftNotes
            );
            $this->activeShift->loadMissing('counter');
            $this->barGridView = $this->activeShift->counter?->isBarTableGrid() ? 'tables' : 'order';
            $this->successMessage = "Shift {$this->activeShift->shift_number} opened successfully with ₹" . number_format($this->openingFloat, 2) . " opening cash.";
            $this->dispatch(
                'counter-banner-updated',
                counterName: $this->activeShift->counter?->name ? strtoupper($this->activeShift->counter->name) : null,
                isBar: $this->isBarTableGridMode(),
            );
            if (! $this->isBarTableGridMode()) {
                $this->dispatch('focus-customer-search');
            }
        } catch (\Exception $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    public function fillExpectedCash(): void
    {
        if ($this->activeShift) {
            $this->closingCashCounted = round($this->activeShift->calculateExpectedCashPaise() / 100, 2);
            $this->clearMessages();
        }
    }

    public function openCloseShiftModal(): void
    {
        $this->clearMessages();
        $this->showCloseShiftModal = true;
    }

    public function closeCloseShiftModal(): void
    {
        $this->showCloseShiftModal = false;
    }

    public function closeShift(ShiftService $shiftService): void
    {
        $this->clearMessages();

        if (! auth('web')->user()?->hasClubPermission('counter.operate')) {
            $this->errorMessage = 'Access denied. Closing shifts requires counter.operate permission.';
            return;
        }

        if (!$this->activeShift) {
            $this->errorMessage = "No active shift to close.";
            return;
        }

        $openTabsCount = PosHeldTab::forShift($this->activeShift->id)->open()->count();
        if ($openTabsCount > 0) {
            $this->errorMessage = "Cannot close shift: There are {$openTabsCount} unsettled running bar tab(s). Settle or void all open tabs before shift reconciliation.";
            return;
        }

        if ($this->closingCashCounted === null) {
            $this->errorMessage = 'Please enter the physical closing cash counted or click "Match Expected" before closing the shift.';
            return;
        }

        if ($this->closingCashCounted < 0) {
            $this->errorMessage = 'Counted closing cash cannot be negative.';
            return;
        }

        $expectedPaise = $this->activeShift->calculateExpectedCashPaise();
        $countedPaise = (int) round($this->closingCashCounted * 100);
        $discrepancyPaise = $countedPaise - $expectedPaise;

        if ($discrepancyPaise !== 0 && empty(trim($this->shiftNotes ?? ''))) {
            $varianceType = $discrepancyPaise < 0 ? 'Shortage' : 'Surplus';
            $varianceRupees = number_format(abs($discrepancyPaise) / 100, 2);
            $this->errorMessage = "A cash {$varianceType} of ₹{$varianceRupees} was detected (Expected: ₹" . number_format($expectedPaise / 100, 2) . ", Counted: ₹" . number_format($countedPaise / 100, 2) . "). Please enter an explanation in Handover & Variance Remarks before closing.";
            return;
        }

        try {
            $closed = $shiftService->closeShift(
                shift: $this->activeShift,
                closingCashCountedPaise: $countedPaise,
                notes: $this->shiftNotes
            );

            // Generate official Shift Handover Slip for physical cash bag
            $printer = app(\App\Domain\Integrations\Contracts\ReceiptPrinterInterface::class);
            $shiftDetails = $shiftService->getShiftTransactionDetails($closed);
            $slipContent = $printer->render80mmShiftHandoverSlip($shiftDetails);

            $this->receiptContent = $slipContent;
            $this->lastReceiptNumber = $closed->shift_number;
            $this->isTableCheckReceipt = false;
            $this->isShiftHandoverSlip = true;
            $this->showReceiptModal = true;

            $this->successMessage = "Shift {$closed->shift_number} closed. Expected: ₹" . number_format($closed->expected_cash_paise / 100, 2) . ", Counted: ₹" . number_format($closed->closing_cash_counted_paise / 100, 2) . ", Discrepancy: ₹" . number_format($closed->discrepancy_paise / 100, 2) . ". Shift Handover Slip is ready to print.";
            $this->activeShift = null;
            $this->showCloseShiftModal = false;
            $this->closingCashCounted = null;
            $this->shiftNotes = null;
            $this->resetMember();
            $this->clearCart();
            $this->dispatch('counter-banner-updated', counterName: null, isBar: false);
            $this->dispatch('shift-closed');
        } catch (\Exception $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    public function openShiftSummaryModal(ShiftService $shiftService): void
    {
        $this->clearMessages();

        if (!$this->activeShift) {
            $this->errorMessage = 'No active shift to summarize.';
            return;
        }

        $this->currentShiftDetails = $shiftService->getShiftTransactionDetails($this->activeShift);
        $this->showShiftSummaryModal = true;
    }

    public function closeShiftSummaryModal(): void
    {
        $this->showShiftSummaryModal = false;
        $this->currentShiftDetails = null;
    }

    public function printCurrentShiftSummarySlip(ShiftService $shiftService, ReceiptPrinterInterface $printer): void
    {
        if (!$this->activeShift) {
            return;
        }

        $details = $shiftService->getShiftTransactionDetails($this->activeShift);
        $this->receiptContent = $printer->render80mmShiftHandoverSlip($details);
        $this->lastReceiptNumber = $this->activeShift->shift_number;
        $this->isTableCheckReceipt = false;
        $this->isShiftHandoverSlip = true;
        $this->showShiftSummaryModal = false;
        $this->showReceiptModal = true;
    }

    public function canRecordPettyCash(): bool
    {
        $user = auth('web')->user();

        return (bool) ($user
            && $user->hasClubPermission('counter.operate')
            && $user->hasAnyClubPermission(['pos.petty_cash', 'expenses.manage']));
    }

    public function openPettyCashModal(): void
    {
        $this->clearMessages();

        if (! $this->activeShift) {
            $this->errorMessage = 'Open a counter shift before recording petty-cash expenses.';
            return;
        }

        if (! $this->canRecordPettyCash()) {
            $this->errorMessage = 'Access denied. Recording counter petty-cash expenses requires Counter Petty-Cash or Expense Management permission.';
            return;
        }

        $defaultAccount = Account::where('code', '5030')->where('is_active', true)->first()
            ?? Account::where('type', 'expense')->where('is_active', true)->whereNotIn('code', ['5010', '5020'])->orderBy('code')->first();

        $this->pettyCashPayee = '';
        $this->pettyCashAmount = null;
        $this->pettyCashAccountId = $defaultAccount?->id;
        $this->pettyCashRef = null;
        $this->pettyCashNotes = null;
        $this->pettyCashIdempotencyKey = (string) Str::uuid();
        $this->resetValidation();
        $this->showPettyCashModal = true;
    }

    public function closePettyCashModal(): void
    {
        $this->showPettyCashModal = false;
        $this->resetValidation();
    }

    public function recordPettyCashExpense(ExpenseService $expenseService): void
    {
        $this->clearMessages();

        if (! $this->activeShift) {
            $this->errorMessage = 'No active shift is open for petty-cash payout.';
            return;
        }

        if (! $this->canRecordPettyCash()) {
            $this->errorMessage = 'Access denied. Recording counter petty-cash expenses requires Counter Petty-Cash or Expense Management permission.';
            return;
        }

        $this->validate([
            'pettyCashPayee' => ['required', 'string', 'max:150'],
            'pettyCashAmount' => ['required', 'numeric', 'min:1'],
            'pettyCashAccountId' => ['nullable', 'integer', 'exists:accounts,id'],
            'pettyCashRef' => ['nullable', 'string', 'max:100'],
            'pettyCashNotes' => ['nullable', 'string', 'max:500'],
        ], [
            'pettyCashPayee.required' => 'Please enter the payee or vendor name.',
            'pettyCashAmount.required' => 'Please enter the cash amount paid.',
            'pettyCashAmount.min' => 'Expense amount must be at least ₹1.',
        ]);

        $amountPaise = (int) round(((float) $this->pettyCashAmount) * 100);
        $user = auth('web')->user();

        if (! $user) {
            $this->errorMessage = 'Authenticated staff session required.';
            return;
        }

        try {
            $expense = $expenseService->recordCounterPettyCashExpense(
                shift: $this->activeShift,
                data: [
                    'payee' => $this->pettyCashPayee,
                    'amount_paise' => $amountPaise,
                    'account_id' => $this->pettyCashAccountId,
                    'document_reference' => $this->pettyCashRef,
                    'notes' => $this->pettyCashNotes,
                ],
                user: $user,
                idempotencyKey: $this->pettyCashIdempotencyKey ?: (string) Str::uuid(),
            );

            $this->refreshActiveShift();
            $expectedRupees = $this->activeShift
                ? number_format($this->activeShift->calculateExpectedCashPaise() / 100, 2)
                : '0.00';

            $this->showPettyCashModal = false;
            $this->pettyCashPayee = '';
            $this->pettyCashAmount = null;
            $this->pettyCashRef = null;
            $this->pettyCashNotes = null;
            $this->pettyCashIdempotencyKey = null;

            $this->successMessage = "Petty-cash expense {$expense->expense_number} (₹"
                . number_format($expense->amount_paise / 100, 2)
                . " to {$expense->payee}) recorded. Expected Till Cash is now ₹{$expectedRupees}.";
        } catch (\Throwable $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    // ==========================================
    // Customer Search & Identification
    // ==========================================

    protected function hasSelectedCustomer(): bool
    {
        return (bool) ($this->selectedMember || $this->selectedRoomReservation || $this->selectedGuest);
    }

    protected function applyPersonNameOrPhoneFilter($personQuery, string $query, bool $exactPhone = false): void
    {
        $words = array_values(array_filter(preg_split('/\s+/', trim($query)) ?: []));

        $personQuery->where(function ($sub) use ($query, $words, $exactPhone) {
            $sub->where('phone', $exactPhone ? '=' : 'LIKE', $exactPhone ? $query : "{$query}%");

            if (! empty($words)) {
                $sub->orWhere(function ($nameQuery) use ($words) {
                    foreach ($words as $word) {
                        $nameQuery->where(function ($w) use ($word) {
                            $w->where('first_name', 'LIKE', "%{$word}%")
                                ->orWhere('last_name', 'LIKE', "%{$word}%");
                        });
                    }
                });
            }
        });
    }

    public function updatedSearchQuery(string $value): void
    {
        $query = trim($value);
        if (strlen($query) < 1) {
            $this->customerSearchResults = [];
            $this->highlightedCustomerIndex = 0;
            return;
        }

        $this->ensureBarOrderView();

        $results = [];

        // 1. Search Active Checked-In Room Occupants (Resident Guests & Staying Members)
        $cleanNum = preg_replace('/[^0-9]/', '', $query);
        $roomReservations = RoomReservation::with(['facility', 'guest.person', 'sponsorMember.person', 'sponsorMember.wallet'])
            ->where('status', 'checked_in')
            ->where(function ($q) use ($query, $cleanNum) {
                $q->whereHas('facility', function ($f) use ($query, $cleanNum) {
                    $f->where('code', 'LIKE', "%{$query}%")
                        ->orWhere('name', 'LIKE', "%{$query}%");
                    if (!empty($cleanNum)) {
                        $f->orWhere('code', 'LIKE', "%{$cleanNum}%");
                    }
                })
                ->orWhereHas('guest.person', fn ($p) => $this->applyPersonNameOrPhoneFilter($p, $query))
                ->orWhereHas('sponsorMember.person', fn ($p) => $this->applyPersonNameOrPhoneFilter($p, $query));
            })
            ->take(3)
            ->get();

        foreach ($roomReservations as $rRes) {
            $guestName = $rRes->guest?->name ?? $rRes->sponsorMember?->name ?? 'Resident Guest';
            $results[] = [
                'type' => 'room_guest',
                'id' => $rRes->id,
                'room_code' => $rRes->facility->code,
                'room_name' => $rRes->facility->name,
                'guest_name' => $guestName,
                'phone' => $rRes->guest?->phone ?? $rRes->sponsorMember?->phone ?? '—',
                'sponsor_name' => $rRes->sponsorMember ? ($rRes->sponsorMember->name . ' (' . $rRes->sponsorMember->membership_number . ')') : 'Direct Booking',
                'card_number' => $rRes->facility->code,
                'membership_number' => 'ROOM ' . str_replace('ROOM-', '', $rRes->facility->code),
                'name' => "{$guestName} ({$rRes->facility->name})",
                'category' => 'Resident Room Guest',
                'status' => 'checked_in',
                'balance_paise' => (int) ($rRes->sponsorMember?->wallet?->balance_paise ?? 0),
            ];
        }

        // 2. Search Members by card, membership_number, name, or phone
        $members = Member::with(['person', 'category', 'wallet', 'activeCard'])
            ->where('membership_number', 'LIKE', "{$query}%")
            ->orWhereHas('person', fn ($q) => $this->applyPersonNameOrPhoneFilter($q, $query))
            ->orWhereHas('cards', function ($q) use ($query) {
                $q->where('card_number', 'LIKE', "{$query}%");
            })
            ->take(5)
            ->get();

        foreach ($members as $m) {
            $results[] = [
                'type' => 'member',
                'id' => $m->id,
                'membership_number' => $m->membership_number,
                'name' => trim(($m->person->first_name ?? '') . ' ' . ($m->person->last_name ?? '')),
                'phone' => $m->person->phone ?? '',
                'card_number' => $m->activeCard?->card_number ?? 'No Card',
                'category' => $m->category->name ?? 'Standard',
                'status' => $m->status->value,
                'balance_paise' => (int) ($m->wallet?->balance_paise ?? 0),
            ];
        }

        // 3. Search Saved / Registered Visiting Guests by name, phone, or pass code
        $guests = Guest::with(['person', 'sponsor.person'])
            ->whereNotIn('status', ['barred', 'banned', 'revoked'])
            ->where(function ($q) use ($query) {
                $q->whereHas('person', fn ($p) => $this->applyPersonNameOrPhoneFilter($p, $query))
                    ->orWhereHas('passes', fn ($pass) => $pass->where('pass_code', 'LIKE', "{$query}%"));
            })
            ->orderByDesc('visit_date')
            ->orderByDesc('id')
            ->take(5)
            ->get();

        foreach ($guests as $g) {
            $sponsorName = $g->sponsor instanceof Member
                ? ($g->sponsor->name . ' (' . $g->sponsor->membership_number . ')')
                : ($g->sponsor?->name ?? 'Sponsor Linked');

            $results[] = [
                'type' => 'guest',
                'id' => $g->id,
                'name' => $g->name,
                'phone' => $g->phone ?? '—',
                'sponsor_name' => $sponsorName,
                'visit_date' => $g->visit_date?->format('d M Y') ?? '—',
                'status' => (string) ($g->status ?? 'registered'),
                'category' => 'Saved Guest',
                'balance_paise' => 0,
            ];
        }

        $this->customerSearchResults = $results;
        $this->highlightedCustomerIndex = 0;
    }

    public function navigateCustomerResults(string $direction): void
    {
        $count = count($this->customerSearchResults);
        if ($count === 0) {
            return;
        }

        if ($direction === 'down') {
            $this->highlightedCustomerIndex = ($this->highlightedCustomerIndex + 1) % $count;
        } elseif ($direction === 'up') {
            $this->highlightedCustomerIndex = ($this->highlightedCustomerIndex - 1 + $count) % $count;
        }
    }

    public function selectHighlightedCustomer(): void
    {
        if (isset($this->customerSearchResults[$this->highlightedCustomerIndex])) {
            $match = $this->customerSearchResults[$this->highlightedCustomerIndex];
            if (($match['type'] ?? 'member') === 'room_guest') {
                $this->selectRoomGuest($match['id']);
            } elseif (($match['type'] ?? 'member') === 'guest') {
                $this->selectSavedGuest($match['id']);
            } else {
                $this->selectCustomerById($match['id']);
            }
        } else {
            $this->searchMember(app(CardService::class));
        }
    }

    public function selectSavedGuest(int $guestId): void
    {
        $this->clearMessages();
        $guest = Guest::with(['person', 'sponsor.person'])->find($guestId);
        if (! $guest) {
            return;
        }

        $this->ensureBarOrderView();
        $this->selectedRoomReservation = null;
        $this->selectedMember = null;
        $this->activeCard = null;
        $this->memberWalletBalancePaise = 0;
        $this->selectedGuest = $guest;
        $this->customerType = 'guest';
        $this->searchQuery = $guest->name;
        $this->customerSearchResults = [];
        $this->recalculateCart();
        $this->checkForOutstandingUnsettledBills();
        if (! $this->hasOutstandingUnsettledBills && ! $this->activeHeldTabId) {
            $this->checkForExistingOpenTab($guest);
        }
        $this->dispatch('focus-item-search');
    }

    /**
     * Handle rapid USB keyboard-wedge RFID card scan from anywhere on the POS terminal.
     * Prevents duplicate triggers when the active card is rescanned and rejects blocked cards.
     */
    public function scanCardToken(string $rawToken, CardService $cardService): void
    {
        if (! $this->activeShift) {
            return;
        }

        $trimmed = trim($rawToken);
        if ($trimmed === '') {
            return;
        }

        $gateTokenService = app(MemberGateTokenService::class);
        if ($gateTokenService->extractToken($trimmed) !== null) {
            $verified = $gateTokenService->verifyToken($trimmed);
            if (! $verified['valid'] || ! ($verified['member'] instanceof Member)) {
                $this->errorMessage = $verified['reason'] ?? 'Invalid or expired digital gate QR pass.';

                return;
            }

            $this->clearMessages();
            $this->ensureBarOrderView();
            $this->selectedRoomReservation = null;
            $this->selectedGuest = null;
            $this->customerType = 'member';
            $this->selectMemberRecord($verified['member'], $verified['card']);
            $this->customerSearchResults = [];
            $this->itemSearch = '';
            $this->itemSearchResults = [];
            $this->dispatch('focus-item-search');

            return;
        }

        $card = $cardService->findCard($trimmed);
        if (! $card) {
            $this->errorMessage = "Scanned token '{$trimmed}' does not match any issued RFID card.";

            return;
        }

        if (! $card->isActive()) {
            $this->errorMessage = "Card {$card->card_number} is {$card->status->value} and cannot be used.";

            return;
        }

        if (! ($card->cardable instanceof Member)) {
            $this->errorMessage = "Card {$card->card_number} is not assigned to a club member.";

            return;
        }

        // Duplicate scan guard: if this exact active card is already loaded on screen, ignore repeat tap cleanly
        if ($this->activeCard && (int) $this->activeCard->id === (int) $card->id && $this->selectedMember && (int) $this->selectedMember->id === (int) $card->cardable->id) {
            $this->dispatch('focus-item-search');

            return;
        }

        $this->clearMessages();
        $this->ensureBarOrderView();
        $this->selectedRoomReservation = null;
        $this->selectedGuest = null;
        $this->customerType = 'member';
        $this->selectMemberRecord($card->cardable, $card);
        $this->customerSearchResults = [];
        $this->itemSearch = '';
        $this->itemSearchResults = [];
        $this->dispatch('focus-item-search');
    }

    public function selectCustomerById(int $memberId): void
    {
        $this->clearMessages();
        $member = Member::find($memberId);
        if ($member) {
            $this->selectedRoomReservation = null;
            $this->selectedGuest = null;
            $this->customerType = 'member';
            $this->selectMemberRecord($member);
            $this->customerSearchResults = [];
            $this->dispatch('focus-item-search');
        }
    }

    public function selectRoomGuest(int $reservationId): void
    {
        $this->clearMessages();
        $res = RoomReservation::with(['facility', 'folioCharges', 'guest.person', 'sponsorMember.wallet', 'sponsorMember.person', 'sponsorMember.category'])->find($reservationId);
        if ($res) {
            $this->ensureBarOrderView();
            $this->selectedRoomReservation = $res;
            $this->customerType = 'room_guest';
            $this->selectedGuest = $res->guest;
            $this->selectedMember = $res->sponsorMember;
            $this->activeCard = null;
            $this->memberWalletBalancePaise = (int) ($res->sponsorMember?->wallet?->balance_paise ?? 0);
            $guestName = $res->guest?->name ?? $res->sponsorMember?->name ?? 'Guest';
            $this->searchQuery = "{$res->facility->name} - {$guestName}";
            $this->customerSearchResults = [];
            $this->recalculateCart();
            $this->checkForOutstandingUnsettledBills();
            if (!$this->hasOutstandingUnsettledBills && !$this->activeHeldTabId) {
                $this->checkForExistingOpenTab($res);
            }
            $this->dispatch('focus-item-search');
        }
    }

    public function searchMember(CardService $cardService): void
    {
        $this->clearMessages();
        $query = trim($this->searchQuery);

        if (empty($query)) {
            $this->resetMember();
            return;
        }

        // If results dropdown has highlighted item, use it
        if (!empty($this->customerSearchResults) && isset($this->customerSearchResults[$this->highlightedCustomerIndex])) {
            $match = $this->customerSearchResults[$this->highlightedCustomerIndex];
            if (($match['type'] ?? 'member') === 'room_guest') {
                $this->selectRoomGuest($match['id']);
            } elseif (($match['type'] ?? 'member') === 'guest') {
                $this->selectSavedGuest($match['id']);
            } else {
                $this->selectCustomerById($match['id']);
            }
            return;
        }

        // 1. Check signed Member Digital Gate QR pass or exact RFID card
        $gateTokenService = app(MemberGateTokenService::class);
        if ($gateTokenService->extractToken($query) !== null) {
            $verified = $gateTokenService->verifyToken($query);
            if (! $verified['valid'] || ! ($verified['member'] instanceof Member)) {
                $this->errorMessage = $verified['reason'] ?? 'Invalid or expired digital gate QR pass.';

                return;
            }

            $this->selectedRoomReservation = null;
            $this->selectedGuest = null;
            $this->customerType = 'member';
            $this->selectMemberRecord($verified['member'], $verified['card']);
            $this->customerSearchResults = [];
            $this->dispatch('focus-item-search');

            return;
        }

        $card = $cardService->findCard($query);
        if ($card && $card->cardable instanceof Member) {
            $this->selectedRoomReservation = null;
            $this->selectedGuest = null;
            $this->customerType = 'member';
            $this->selectMemberRecord($card->cardable, $card);
            $this->customerSearchResults = [];
            $this->dispatch('focus-item-search');
            return;
        }

        // 2. Try match checked-in room number or resident guest
        $cleanNum = preg_replace('/[^0-9]/', '', $query);
        $roomRes = RoomReservation::with(['facility', 'guest.person', 'sponsorMember.wallet', 'sponsorMember.person'])
            ->where('status', 'checked_in')
            ->where(function ($q) use ($query, $cleanNum) {
                $q->whereHas('facility', function ($f) use ($query, $cleanNum) {
                    $f->where('code', $query)
                        ->orWhere('code', 'ROOM-' . $query)
                        ->orWhere('name', 'LIKE', "%{$query}%");
                    if (!empty($cleanNum)) {
                        $f->orWhere('code', 'LIKE', "%{$cleanNum}%");
                    }
                })
                ->orWhereHas('guest.person', function ($p) use ($query) {
                    $p->where('first_name', 'LIKE', "%{$query}%")
                        ->orWhere('last_name', 'LIKE', "%{$query}%")
                        ->orWhere('phone', $query);
                })
                ->orWhereHas('sponsorMember.person', function ($p) use ($query) {
                    $p->where('first_name', 'LIKE', "%{$query}%")
                        ->orWhere('last_name', 'LIKE', "%{$query}%")
                        ->orWhere('phone', $query);
                });
            })
            ->first();

        if ($roomRes) {
            $this->selectRoomGuest($roomRes->id);
            $this->customerSearchResults = [];
            $this->dispatch('focus-item-search');
            return;
        }

        // 3. Exact or partial search by membership number, name, phone
        $member = Member::where('membership_number', $query)
            ->orWhereHas('person', fn ($q) => $this->applyPersonNameOrPhoneFilter($q, $query))
            ->first();

        if ($member) {
            $this->selectedRoomReservation = null;
            $this->selectedGuest = null;
            $this->customerType = 'member';
            $this->selectMemberRecord($member);
            $this->customerSearchResults = [];
            $this->dispatch('focus-item-search');
            return;
        }

        // 4. Fallback: search saved / registered visiting guests by name, phone, or pass code
        $guest = Guest::whereNotIn('status', ['barred', 'banned', 'revoked'])
            ->where(function ($q) use ($query) {
                $q->whereHas('person', fn ($p) => $this->applyPersonNameOrPhoneFilter($p, $query))
                    ->orWhereHas('passes', fn ($pass) => $pass->where('pass_code', $query));
            })
            ->orderByDesc('visit_date')
            ->orderByDesc('id')
            ->first();

        if ($guest) {
            $this->selectSavedGuest($guest->id);
        } else {
            $this->errorMessage = "No active member, saved guest, or checked-in room occupant found matching '{$query}'.";
            $this->resetMember();
        }
    }

    protected function selectMemberRecord(Member $member, ?Card $card = null): void
    {
        $this->ensureBarOrderView();
        $this->selectedMember = $member->load(['person', 'category', 'wallet', 'dependents.person']);
        $this->activeCard = $card ?? $member->activeCard;
        $this->memberWalletBalancePaise = (int) ($member->wallet?->balance_paise ?? 0);
        $this->searchQuery = $member->membership_number;
        $this->recalculateCart();
        $this->checkForOutstandingUnsettledBills();
        if (!$this->hasOutstandingUnsettledBills && !$this->activeHeldTabId) {
            $this->checkForExistingOpenTab($member);
        }
    }

    public function resetMember(): void
    {
        $this->selectedMember = null;
        $this->selectedRoomReservation = null;
        $this->selectedGuest = null;
        $this->customerType = 'member';
        $this->activeCard = null;
        $this->memberWalletBalancePaise = 0;
        $this->searchQuery = '';
        $this->customerSearchResults = [];
        $this->highlightedCustomerIndex = 0;
        $this->hasOutstandingUnsettledBills = false;
        $this->outstandingBillsList = [];
        $this->outstandingTotalPaise = 0;
        $this->showOutstandingDuesModal = false;
        $this->showRechargeModal = false;
        $this->settlingBillId = null;
        $this->settlingBillTipAmount = 0.00;
        $this->showExistingTabPromptModal = false;
        $this->promptExistingTabId = null;
        $this->existingOpenTabsList = [];
        $this->recalculateCart();
        $this->dispatch('focus-customer-search');
    }

    public function updatedIsGuestSale(): void
    {
        $this->recalculateCart();
    }

    // ==========================================
    // View Mode Switcher
    // ==========================================

    public function setViewMode(string $mode): void
    {
        if (in_array($mode, ['grid', 'compact'], true)) {
            $this->viewMode = $mode;
        }
    }

    // ==========================================
    // Item Search & Multiple Serving Support
    // ==========================================

    public function updatedItemSearch(string $value): void
    {
        $query = trim($value);
        if (strlen($query) < 1) {
            $this->itemSearchResults = [];
            $this->highlightedItemIndex = 0;
            return;
        }

        $results = [];
        $allowZeroStock = $this->allowZeroStockSales();
        $promoService = $this->promotionService();
        $promoCustomer = $this->getPromotionCustomer();
        $promoContext = $this->getPromotionContext();

        // 1. Search Inventory Items (which may have multiple servings or single serving)
        $inventoryItems = InventoryItem::with(['servingMappings.tariff'])
            ->where('is_active', true)
            ->where(function ($q) use ($query) {
                $q->where('name', 'LIKE', "%{$query}%")
                    ->orWhere('sku', 'LIKE', "{$query}%")
                    ->orWhere('barcode', 'LIKE', "{$query}%");
            })
            ->take(8)
            ->get();

        foreach ($inventoryItems as $invItem) {
            $mappings = $invItem->servingMappings->filter(fn($m) => $m->tariff && $m->tariff->is_active);
            $count = $mappings->count();

            if ($count > 1) {
                // Item has MULTIPLE serving sizes (e.g. 30ml, 60ml, Bottle)
                $minRate = $mappings->min(fn($m) => $m->tariff->rate_paise);
                $servingNames = $mappings->pluck('serving_name')->implode(', ');
                $servingOptions = $mappings->map(function (ServingMapping $sm) use ($invItem, $promoService, $promoCustomer, $promoContext) {
                    $taxPaise = (int) round(($sm->tariff->rate_paise * $sm->tariff->tax_percent) / 100);
                    $promoBadge = $promoService->getOfferBadgeForTariff($sm->tariff->id, $promoCustomer, null, $promoContext);
                    return [
                        'tariff_id' => $sm->tariff->id,
                        'code' => $sm->tariff->code,
                        'name' => $sm->tariff->name,
                        'serving_name' => $sm->serving_name,
                        'serving_qty' => $sm->serving_qty,
                        'base_unit' => $invItem->base_unit,
                        'rate_paise' => $sm->tariff->rate_paise,
                        'tax_percent' => (float) $sm->tariff->tax_percent,
                        'net_rate_paise' => $sm->tariff->rate_paise + $taxPaise,
                        'promo_badge' => $promoBadge,
                    ];
                })->values()->toArray();

                $promoBadges = collect($servingOptions)->pluck('promo_badge')->filter()->unique()->values()->all();

                $results[] = [
                    'type' => 'inventory_parent',
                    'inventory_item_id' => $invItem->id,
                    'tariff_id' => null,
                    'code' => $invItem->sku,
                    'barcode' => $invItem->barcode,
                    'name' => $invItem->name,
                    'department_code' => $invItem->department_code,
                    'rate_display' => 'From ₹' . number_format($minRate / 100, 2),
                    'serving_display' => "Multiple ({$count} units: {$servingNames})",
                    'stock_qty' => $invItem->current_stock_qty,
                    'base_unit' => $invItem->base_unit,
                    'is_in_stock' => $allowZeroStock || ($invItem->current_stock_qty > 0),
                    'has_multiple_servings' => true,
                    'serving_options' => $servingOptions,
                    'promo_badge' => !empty($promoBadges) ? implode(' • ', $promoBadges) : null,
                ];
            } elseif ($count === 1) {
                // Single serving inventory item (e.g. Beer bottle)
                $sm = $mappings->first();
                $tariff = $sm->tariff;
                $taxPaise = (int) round(($tariff->rate_paise * $tariff->tax_percent) / 100);

                $results[] = [
                    'type' => 'single_tariff',
                    'inventory_item_id' => $invItem->id,
                    'tariff_id' => $tariff->id,
                    'code' => $tariff->code,
                    'barcode' => $tariff->barcode ?? $invItem->barcode,
                    'name' => $tariff->name,
                    'department_code' => $tariff->department_code,
                    'rate_display' => '₹' . number_format(($tariff->rate_paise + $taxPaise) / 100, 2),
                    'serving_display' => $sm->serving_name,
                    'stock_qty' => $invItem->current_stock_qty,
                    'base_unit' => $invItem->base_unit,
                    'is_in_stock' => $allowZeroStock || ($invItem->current_stock_qty >= $sm->serving_qty),
                    'has_multiple_servings' => false,
                    'serving_options' => [],
                    'promo_badge' => $promoService->getOfferBadgeForTariff($tariff->id, $promoCustomer, null, $promoContext),
                ];
            }
        }

        // 2. Search Direct Tariffs (Food, Sports, Accommodation, Guest Passes, etc.)
        $tariffs = Tariff::with('servingMapping.inventoryItem')
            ->where('is_active', true)
            ->where(function ($q) use ($query) {
                $q->where('name', 'LIKE', "%{$query}%")
                    ->orWhere('code', 'LIKE', "{$query}%")
                    ->orWhere('barcode', 'LIKE', "{$query}%");
            })
            ->take(8)
            ->get();

        foreach ($tariffs as $tariff) {
            // If already included via inventory item, check
            $mapping = $tariff->servingMapping;
            $invItem = $mapping?->inventoryItem;

            if ($invItem) {
                // Check how many servings the parent inventory item has
                $allMappings = ServingMapping::where('inventory_item_id', $invItem->id)->get();
                if ($allMappings->count() > 1) {
                    // This tariff belongs to a multi-serving item!
                    // Ensure the parent is present in results
                    $alreadyPresent = collect($results)->contains(fn($r) => ($r['inventory_item_id'] ?? null) === $invItem->id);
                    if (!$alreadyPresent) {
                        $minRate = Tariff::whereIn('id', $allMappings->pluck('tariff_id'))->min('rate_paise') ?? $tariff->rate_paise;
                        $servingOptions = $allMappings->map(function (ServingMapping $sm) use ($invItem, $promoService, $promoCustomer, $promoContext) {
                            $t = $sm->tariff;
                            $taxPaise = (int) round(($t->rate_paise * $t->tax_percent) / 100);
                            return [
                                'tariff_id' => $t->id,
                                'code' => $t->code,
                                'name' => $t->name,
                                'serving_name' => $sm->serving_name,
                                'serving_qty' => $sm->serving_qty,
                                'base_unit' => $invItem->base_unit,
                                'rate_paise' => $t->rate_paise,
                                'tax_percent' => (float) $t->tax_percent,
                                'net_rate_paise' => $t->rate_paise + $taxPaise,
                                'promo_badge' => $promoService->getOfferBadgeForTariff($t->id, $promoCustomer, null, $promoContext),
                            ];
                        })->values()->toArray();

                        $promoBadges = collect($servingOptions)->pluck('promo_badge')->filter()->unique()->values()->all();

                        $results[] = [
                            'type' => 'inventory_parent',
                            'inventory_item_id' => $invItem->id,
                            'tariff_id' => null,
                            'code' => $invItem->sku,
                            'barcode' => $invItem->barcode ?? $tariff->barcode,
                            'name' => $invItem->name,
                            'department_code' => $invItem->department_code,
                            'rate_display' => 'From ₹' . number_format($minRate / 100, 2),
                            'serving_display' => "Multiple ({$allMappings->count()} units: " . $allMappings->pluck('serving_name')->implode(', ') . ")",
                            'stock_qty' => $invItem->current_stock_qty,
                            'base_unit' => $invItem->base_unit,
                            'is_in_stock' => $allowZeroStock || ($invItem->current_stock_qty > 0),
                            'has_multiple_servings' => true,
                            'serving_options' => $servingOptions,
                            'promo_badge' => !empty($promoBadges) ? implode(' • ', $promoBadges) : null,
                        ];
                    }
                    continue;
                }
            }

            // Single direct tariff or single-serving item
            $alreadyPresent = collect($results)->contains(fn($r) => ($r['tariff_id'] ?? null) === $tariff->id);
            if ($alreadyPresent) {
                continue;
            }

            $taxPaise = (int) round(($tariff->rate_paise * $tariff->tax_percent) / 100);
            $stockQty = $invItem ? $invItem->current_stock_qty : null;
            $baseUnit = $invItem ? $invItem->base_unit : 'unit';
            $isInStock = $invItem ? ($allowZeroStock || ($invItem->current_stock_qty >= ($mapping->serving_qty ?? 1))) : true;

            $results[] = [
                'type' => 'single_tariff',
                'inventory_item_id' => $invItem?->id,
                'tariff_id' => $tariff->id,
                'code' => $tariff->code,
                'barcode' => $tariff->barcode,
                'name' => $tariff->name,
                'department_code' => $tariff->department_code,
                'rate_display' => '₹' . number_format(($tariff->rate_paise + $taxPaise) / 100, 2),
                'serving_display' => $mapping?->serving_name ?? 'Standard Unit',
                'stock_qty' => $stockQty,
                'base_unit' => $baseUnit,
                'is_in_stock' => $isInStock,
                'has_multiple_servings' => false,
                'serving_options' => [],
                'promo_badge' => $promoService->getOfferBadgeForTariff($tariff->id, $promoCustomer, null, $promoContext),
            ];
        }

        $this->itemSearchResults = array_slice($results, 0, 8);
        $this->highlightedItemIndex = 0;
    }

    public function navigateItemResults(string $direction): void
    {
        $count = count($this->itemSearchResults);
        if ($count === 0) {
            return;
        }

        if ($direction === 'down') {
            $this->highlightedItemIndex = ($this->highlightedItemIndex + 1) % $count;
        } elseif ($direction === 'up') {
            $this->highlightedItemIndex = ($this->highlightedItemIndex - 1 + $count) % $count;
        }
    }

    public function selectHighlightedItem(): void
    {
        if (empty($this->itemSearchResults) || !isset($this->itemSearchResults[$this->highlightedItemIndex])) {
            return;
        }

        $item = $this->itemSearchResults[$this->highlightedItemIndex];

        if (!empty($item['has_multiple_servings'])) {
            $this->openServingModalForItem($item);
        } else {
            $this->addToCart((int) $item['tariff_id']);
            $this->itemSearch = '';
            $this->itemSearchResults = [];
            $this->highlightedItemIndex = 0;
            $this->dispatch('focus-item-search');
        }
    }

    public function openServingModalForItem(array $item): void
    {
        $this->clearMessages();
        $this->servingInventoryItemId = $item['inventory_item_id'] ?? null;
        $this->servingItemName = $item['name'];
        $this->servingItemStockText = ($item['stock_qty'] !== null)
            ? "Available: {$item['stock_qty']} {$item['base_unit']}"
            : "Available";
        $this->servingItemOptions = $item['serving_options'] ?? [];
        $this->highlightedServingIndex = 0;
        $this->showServingModal = true;
        $this->itemSearch = '';
        $this->itemSearchResults = [];
        $this->highlightedItemIndex = 0;
    }

    public function openServingModalForInventoryItem(int $inventoryItemId): void
    {
        $this->clearMessages();
        $invItem = InventoryItem::with(['servingMappings.tariff'])->find($inventoryItemId);
        if (!$invItem) {
            return;
        }

        $promoService = $this->promotionService();
        $promoCustomer = $this->getPromotionCustomer();
        $promoContext = $this->getPromotionContext();

        $mappings = $invItem->servingMappings->filter(fn($m) => $m->tariff && $m->tariff->is_active);
        $servingOptions = $mappings->map(function (ServingMapping $sm) use ($invItem, $promoService, $promoCustomer, $promoContext) {
            $taxPaise = (int) round(($sm->tariff->rate_paise * $sm->tariff->tax_percent) / 100);
            return [
                'tariff_id' => $sm->tariff->id,
                'code' => $sm->tariff->code,
                'name' => $sm->tariff->name,
                'serving_name' => $sm->serving_name,
                'serving_qty' => $sm->serving_qty,
                'base_unit' => $invItem->base_unit,
                'rate_paise' => $sm->tariff->rate_paise,
                'tax_percent' => (float) $sm->tariff->tax_percent,
                'net_rate_paise' => $sm->tariff->rate_paise + $taxPaise,
                'promo_badge' => $promoService->getOfferBadgeForTariff($sm->tariff->id, $promoCustomer, null, $promoContext),
            ];
        })->values()->toArray();

        $this->servingInventoryItemId = $invItem->id;
        $this->servingItemName = $invItem->name;
        $this->servingItemStockText = "Available: {$invItem->current_stock_qty} {$invItem->base_unit}";
        $this->servingItemOptions = $servingOptions;
        $this->highlightedServingIndex = 0;
        $this->showServingModal = true;
        $this->itemSearch = '';
        $this->itemSearchResults = [];
        $this->highlightedItemIndex = 0;
    }

    public function navigateServingOptions(string $direction): void
    {
        $count = count($this->servingItemOptions);
        if ($count === 0) {
            return;
        }

        if ($direction === 'down') {
            $this->highlightedServingIndex = ($this->highlightedServingIndex + 1) % $count;
        } elseif ($direction === 'up') {
            $this->highlightedServingIndex = ($this->highlightedServingIndex - 1 + $count) % $count;
        }
    }

    public function selectHighlightedServing(): void
    {
        if (isset($this->servingItemOptions[$this->highlightedServingIndex])) {
            $option = $this->servingItemOptions[$this->highlightedServingIndex];
            $this->selectServingAndAddToCart($option['tariff_id']);
        }
    }

    public function selectServingAndAddToCart(int $tariffId): void
    {
        $this->addTariffToCartInternal($tariffId, true);
        $this->closeServingModal();
        $this->itemSearch = '';
        $this->itemSearchResults = [];
        $this->highlightedItemIndex = 0;
        $this->dispatch('focus-item-search');
    }

    public function closeServingModal(): void
    {
        $this->showServingModal = false;
        $this->servingInventoryItemId = null;
        $this->servingItemOptions = [];
        $this->highlightedServingIndex = 0;
        $this->dispatch('focus-item-search');
    }

    // ==========================================
    // Cart & Sales Operations
    // ==========================================

    public function addToCart(int $tariffId): void
    {
        $this->addTariffToCartInternal($tariffId, false);

        if (!$this->showServingModal) {
            $this->itemSearch = '';
            $this->itemSearchResults = [];
            $this->highlightedItemIndex = 0;
        }

        $this->dispatch('focus-item-search');
    }

    protected function addTariffToCartInternal(int $tariffId, bool $skipServingModalCheck = false): void
    {
        $this->clearMessages();
        $this->ensureBarOrderView();

        if ($this->hasOutstandingUnsettledBills) {
            $this->errorMessage = "Ordering locked! Member has outstanding walk-out dues that must be settled first.";
            $this->showOutstandingDuesModal = true;
            return;
        }

        $tariff = Tariff::with('servingMapping.inventoryItem')->find($tariffId);
        if (!$tariff || !$tariff->is_active) {
            $this->errorMessage = "Tariff not available or inactive.";
            return;
        }

        // Check if item has multiple servings and was invoked from touch card
        $mapping = $tariff->servingMapping;
        if ($mapping && $mapping->inventoryItem) {
            $invItem = $mapping->inventoryItem;
            $allowZeroStock = $this->allowZeroStockSales();

            // Check if item is completely out of stock first (only when zero stock sales are disallowed)
            if (!$allowZeroStock && $invItem->current_stock_qty <= 0) {
                $this->errorMessage = sprintf(
                    "Item '%s' is out of stock (Available: %.2f %s). Cannot add to bill.",
                    $invItem->name,
                    $invItem->current_stock_qty,
                    $invItem->base_unit
                );
                return;
            }

            $otherMappings = ServingMapping::where('inventory_item_id', $invItem->id)->count();

            // If user clicked a multi-serving item without serving modal
            if (!$skipServingModalCheck && $otherMappings > 1 && !$this->showServingModal) {
                $this->openServingModalForInventoryItem($invItem->id);
                return;
            }
        }

        // Check cumulative stock availability across existing cart + this increment
        $existingQty = 0;
        foreach ($this->cart as $existingItem) {
            if ((int) ($existingItem['tariff_id'] ?? 0) === $tariffId) {
                $existingQty += (int) ($existingItem['quantity'] ?? 0);
            }
        }

        if (!$this->canAccommodateTariffQuantity($tariffId, $existingQty + 1)) {
            return;
        }

        // Check if already in cart -> increment quantity
        foreach ($this->cart as &$item) {
            if ($item['tariff_id'] === $tariffId) {
                $item['quantity'] += 1;
                $this->recalculateCart();
                $this->dispatch('focus-item-search');
                return;
            }
        }

        // Default quantity to ONE
        $this->cart[] = [
            'tariff_id' => $tariff->id,
            'code' => $tariff->code,
            'name' => $tariff->name,
            'serving_name' => $mapping?->serving_name ?? 'Unit',
            'department_code' => $tariff->department_code,
            'quantity' => 1,
            'unit_price_paise' => $tariff->rate_paise,
            'tax_percent' => (float) $tariff->tax_percent,
        ];

        if (str_contains(strtolower($tariff->name), 'guest')) {
            $this->isGuestSale = true;
        }

        $this->recalculateCart();
        $this->dispatch('focus-item-search');
    }

    public function setCartQuantity(int $index, $quantity): void
    {
        $this->clearMessages();
        $qty = (int) $quantity;
        if (isset($this->cart[$index])) {
            if ($qty <= 0) {
                $this->removeFromCart($index);
            } else {
                $tariffId = (int) ($this->cart[$index]['tariff_id'] ?? 0);
                if (!$this->canAccommodateTariffQuantity($tariffId, $qty)) {
                    return;
                }
                $this->cart[$index]['quantity'] = $qty;
                $this->recalculateCart();
            }
        }
        $this->dispatch('focus-item-search');
    }

    public function updateQuantity(int $index, int $delta): void
    {
        $this->clearMessages();
        if (isset($this->cart[$index])) {
            $targetQty = (int) $this->cart[$index]['quantity'] + $delta;
            if ($targetQty <= 0) {
                unset($this->cart[$index]);
                $this->cart = array_values($this->cart);
                $this->recalculateCart();
            } else {
                $tariffId = (int) ($this->cart[$index]['tariff_id'] ?? 0);
                if ($delta > 0 && !$this->canAccommodateTariffQuantity($tariffId, $targetQty)) {
                    return;
                }
                $this->cart[$index]['quantity'] = $targetQty;
                $this->recalculateCart();
            }
        }
    }

    public function claimPromoFreeItem(int $index): void
    {
        $this->clearMessages();
        if (!isset($this->cart[$index])) {
            return;
        }

        $addQty = (int) ($this->cart[$index]['promo_cta_add_qty'] ?? 0);
        if ($addQty <= 0) {
            $this->recalculateCart();
            $addQty = (int) ($this->cart[$index]['promo_cta_add_qty'] ?? 0);
        }

        if ($addQty <= 0) {
            return;
        }

        $targetQty = (int) $this->cart[$index]['quantity'] + $addQty;
        $tariffId = (int) ($this->cart[$index]['tariff_id'] ?? 0);
        if (!$this->canAccommodateTariffQuantity($tariffId, $targetQty)) {
            return;
        }

        $this->cart[$index]['quantity'] = $targetQty;
        $this->recalculateCart();
        $this->dispatch('focus-item-search');
    }

    public function removeFromCart(int $index): void
    {
        if (isset($this->cart[$index])) {
            unset($this->cart[$index]);
            $this->cart = array_values($this->cart);
            $this->recalculateCart();
        }
        $this->dispatch('focus-item-search');
    }

    public function clearCart(): void
    {
        $this->cart = [];
        $this->isGuestSale = false;
        $this->clearMessages();
        $this->recalculateCart();
        $this->dispatch('focus-item-search');
    }

    protected function recalculateCart(): void
    {
        if (empty($this->cart)) {
            $this->cartGross = 0.00;
            $this->cartDiscount = 0.00;
            $this->cartTax = 0.00;
            $this->cartNet = 0.00;
            return;
        }

        $evaluation = $this->promotionService()->evaluateCart(
            lines: $this->cart,
            customer: $this->getPromotionCustomer(),
            context: $this->getPromotionContext()
        );

        $this->cart = $evaluation['lines'];
        $this->cartGross = $evaluation['gross_paise'] / 100.0;
        $this->cartDiscount = $evaluation['discount_paise'] / 100.0;
        $this->cartTax = $evaluation['tax_paise'] / 100.0;
        $this->cartNet = $evaluation['net_paise'] / 100.0;
    }

    protected function promotionService(): PromotionService
    {
        return app(PromotionService::class);
    }

    /**
     * @return array{is_room_resident: bool, is_guest_sale: bool}
     */
    protected function getPromotionContext(): array
    {
        return [
            'is_room_resident' => $this->selectedRoomReservation !== null || $this->customerType === 'room_guest',
            'is_guest_sale' => $this->isGuestSale || ($this->selectedGuest !== null && $this->selectedRoomReservation === null),
        ];
    }

    protected function getPromotionCustomer(): ?\Illuminate\Database\Eloquent\Model
    {
        if ($this->selectedRoomReservation) {
            return $this->selectedGuest ?? $this->selectedMember ?? $this->selectedRoomReservation->sponsorMember;
        }

        return $this->selectedMember ?? $this->selectedGuest;
    }

    protected function canAccommodateTariffQuantity(int $tariffId, int|float $targetLineQty): bool
    {
        if ($this->allowZeroStockSales()) {
            return true;
        }

        $tariff = Tariff::with('servingMapping.inventoryItem')->find($tariffId);
        $mapping = $tariff?->servingMapping;
        if (!$mapping || !$mapping->inventoryItem) {
            return true;
        }

        $invItem = $mapping->inventoryItem;
        if ((float) $invItem->current_stock_qty <= 0) {
            $this->errorMessage = sprintf(
                "Item '%s' is out of stock (Available: %.2f %s). Cannot add to bill.",
                $invItem->name,
                $invItem->current_stock_qty,
                $invItem->base_unit
            );
            return false;
        }

        $otherTariffIds = collect($this->cart)
            ->pluck('tariff_id')
            ->filter(fn ($id) => (int) $id !== $tariffId)
            ->unique()
            ->values();

        $otherMappings = $otherTariffIds->isNotEmpty()
            ? ServingMapping::whereIn('tariff_id', $otherTariffIds)
                ->where('inventory_item_id', $invItem->id)
                ->get()
                ->keyBy('tariff_id')
            : collect();

        $otherQtyRequired = 0.0;
        foreach ($this->cart as $cartLine) {
            $lineTariffId = (int) ($cartLine['tariff_id'] ?? 0);
            if ($lineTariffId !== $tariffId && isset($otherMappings[$lineTariffId])) {
                $otherQtyRequired += (float) $cartLine['quantity'] * (float) $otherMappings[$lineTariffId]->serving_qty;
            }
        }

        $requiredQty = $otherQtyRequired + ((float) $targetLineQty * (float) $mapping->serving_qty);

        if (round((float) $invItem->current_stock_qty, 4) < round($requiredQty, 4)) {
            $this->errorMessage = sprintf(
                "Insufficient stock for '%s' (Available: %.2f %s, Required: %.2f %s).",
                $invItem->name,
                $invItem->current_stock_qty,
                $invItem->base_unit,
                $requiredQty,
                $invItem->base_unit
            );
            return false;
        }

        return true;
    }

    // ==========================================
    // Running Bar & Table Tabs (Held Bills)
    // ==========================================

    public function openHoldTabModal(): void
    {
        $this->clearMessages();

        if (!$this->activeShift) {
            $this->errorMessage = "Cannot park bill without an active open shift.";
            return;
        }

        if (empty($this->cart)) {
            $this->errorMessage = "Cannot park an empty bill. Add items first.";
            return;
        }

        if (!$this->hasSelectedCustomer()) {
            $this->errorMessage = "Member-First Policy: Please identify a member, saved guest, or room occupant before parking the tab.";
            $this->dispatch('focus-customer-search');
            return;
        }

        // If tab is already active, update it directly
        if ($this->activeHeldTabId) {
            $this->holdCurrentCart();
            return;
        }

        $this->showHoldTabModal = true;
    }

    public function closeHoldTabModal(): void
    {
        $this->showHoldTabModal = false;
        $this->dispatch('focus-item-search');
    }

    public function openHeldTabsListModal(): void
    {
        $this->showHeldTabsListModal = true;
    }

    public function closeHeldTabsListModal(): void
    {
        $this->showHeldTabsListModal = false;
    }

    public function isBarTableGridMode(): bool
    {
        return (bool) $this->activeShift?->counter?->isBarTableGrid();
    }

    protected function ensureBarOrderView(): void
    {
        if ($this->isBarTableGridMode() && $this->barGridView !== 'order') {
            $this->barGridView = 'order';
        }
    }

    public function openBarTable(string $tableName): void
    {
        $this->clearMessages();

        if (! $this->activeShift) {
            $this->errorMessage = 'Please open a counter shift first.';
            return;
        }

        $normalized = mb_strtolower(trim($tableName));
        $existingTab = PosHeldTab::forShift($this->activeShift->id)
            ->open()
            ->get()
            ->first(fn (PosHeldTab $tab): bool => mb_strtolower(trim((string) $tab->table_identifier)) === $normalized);

        if ($existingTab) {
            $this->barGridView = 'order';
            $this->loadHeldTab($existingTab->id);
            return;
        }

        $this->resetWorkspaceToNewBill();
        $this->tableNumber = trim($tableName);
        $this->tabTableIdentifier = trim($tableName);
        $this->barGridView = 'order';
        $this->dispatch('focus-customer-search');
    }

    public function openWalkUpBarOrder(): void
    {
        $this->clearMessages();
        $this->resetWorkspaceToNewBill();
        $this->tableNumber = null;
        $this->tabTableIdentifier = null;
        $this->barGridView = 'order';
        $this->dispatch('focus-customer-search');
    }

    public function returnToBarTableGrid(): void
    {
        $this->clearMessages();

        if (! empty($this->cart) && $this->hasSelectedCustomer()) {
            $tab = $this->upsertCurrentCartTab();
            $this->successMessage = "Saved {$tab->table_identifier} ({$tab->customer_name}).";
        }

        $this->resetWorkspaceToNewBill();
        $this->barGridView = 'tables';
    }

    protected function upsertCurrentCartTab(): PosHeldTab
    {
        $grossPaise = (int) round($this->cartGross * 100);
        $discountPaise = (int) round($this->cartDiscount * 100);
        $taxPaise = (int) round($this->cartTax * 100);
        $netPaise = (int) round($this->cartNet * 100);

        $customerName = $this->selectedRoomReservation
            ? ($this->selectedGuest?->name ?? $this->selectedRoomReservation->facility->name . ' Resident')
            : ($this->selectedMember?->name ?? $this->selectedGuest?->name ?? 'Customer');

        $customerIdentifier = $this->selectedRoomReservation
            ? $this->selectedRoomReservation->facility->code
            : ($this->selectedMember?->membership_number ?? ($this->selectedGuest ? 'GUEST-' . $this->selectedGuest->id : 'MEMBER'));

        $resolvedTable = $this->tableNumber ?: $this->tabTableIdentifier;

        if ($this->activeHeldTabId) {
            $tab = PosHeldTab::find($this->activeHeldTabId);
            if ($tab && $tab->status === 'open') {
                $tab->update([
                    'table_identifier' => $resolvedTable,
                    'accompanying_guest_name' => $this->accompanyingGuestName ? trim($this->accompanyingGuestName) : null,
                    'waiter_id' => $this->selectedWaiterId,
                    'tip_amount_paise' => (int) round($this->tipAmount * 100),
                    'notes' => $this->tabNotes,
                    'cart_items' => $this->cart,
                    'gross_amount_paise' => $grossPaise,
                    'discount_amount_paise' => $discountPaise,
                    'tax_amount_paise' => $taxPaise,
                    'net_amount_paise' => $netPaise,
                ]);

                return $tab->fresh();
            }
        }

        $nextSeq = PosHeldTab::where('shift_id', $this->activeShift->id)->count() + 1;
        $tabNumber = sprintf('TAB-%02d', $nextSeq);

        $tab = PosHeldTab::create([
            'shift_id' => $this->activeShift->id,
            'counter_id' => $this->selectedCounterId,
            'tab_number' => $tabNumber,
            'customer_type' => $this->customerType,
            'member_id' => $this->selectedMember?->id,
            'room_reservation_id' => $this->selectedRoomReservation?->id,
            'guest_id' => $this->selectedGuest?->id,
            'customer_name' => $customerName,
            'customer_identifier' => $customerIdentifier,
            'table_identifier' => $resolvedTable,
            'accompanying_guest_name' => $this->accompanyingGuestName ? trim($this->accompanyingGuestName) : null,
            'waiter_id' => $this->selectedWaiterId,
            'tip_amount_paise' => (int) round($this->tipAmount * 100),
            'notes' => $this->tabNotes,
            'cart_items' => $this->cart,
            'gross_amount_paise' => $grossPaise,
            'discount_amount_paise' => $discountPaise,
            'tax_amount_paise' => $taxPaise,
            'net_amount_paise' => $netPaise,
            'status' => 'open',
            'created_by' => auth()->id(),
        ]);

        $this->activeHeldTabId = $tab->id;

        return $tab;
    }

    public function printOrderTicketAndParkTab(ReceiptPrinterInterface $printer): void
    {
        $this->clearMessages();

        if (! $this->activeShift) {
            $this->errorMessage = 'Cannot print OT without an active open shift.';
            return;
        }

        if (empty($this->cart)) {
            $this->errorMessage = 'Cannot print OT: order cart is empty.';
            return;
        }

        if (! $this->hasSelectedCustomer()) {
            $this->errorMessage = 'Member-First Policy: Please select a member, saved guest, or room occupant first.';
            $this->dispatch('focus-customer-search');
            return;
        }

        $maxTabs = (int) \App\Domain\Shared\Models\SystemSetting::get('pos_max_held_tabs', config('club.pos.max_held_tabs', 50));
        $currentOpenCount = PosHeldTab::forShift($this->activeShift->id)->open()->count();

        if (! $this->activeHeldTabId && $currentOpenCount >= $maxTabs) {
            $this->errorMessage = "Cannot hold bill: Limit of {$maxTabs} concurrent active tabs reached on this shift.";
            return;
        }

        $tab = $this->upsertCurrentCartTab();

        $printedMap = is_array($tab->ot_printed_quantities) ? $tab->ot_printed_quantities : [];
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
            $this->errorMessage = "No new items added since OT Round #{$tab->ot_round_count}. Use Table Check [F7] for the full bill or add new items.";
            return;
        }

        $round = (int) ($tab->ot_round_count ?? 0) + 1;
        $tab->update([
            'ot_round_count' => $round,
            'ot_printed_quantities' => $newPrintedMap,
        ]);

        $waiterName = null;
        if ($this->selectedWaiterId) {
            $waiter = Waiter::find($this->selectedWaiterId);
            if ($waiter) {
                $waiterName = "{$waiter->name} ({$waiter->code})";
            }
        }

        $dispatchedJobs = app(KotPrintService::class)->dispatchOrderTicketJobs(
            items: $deltaItems,
            customerName: $tab->customer_name,
            customerIdentifier: $tab->customer_identifier,
            tableNumber: $tab->table_identifier,
            waiterName: $waiterName,
            counterName: $this->activeShift?->counter?->name ?? 'Bar Counter',
            roundNumber: $round,
            tabNumber: $tab->tab_number,
            accompanyingGuestName: $tab->accompanying_guest_name,
            notes: $tab->notes,
            posHeldTabId: $tab->id,
            shiftId: $this->activeShift->id,
            waiterId: $this->selectedWaiterId,
            userId: auth()->id()
        );

        $this->receiptContent = $dispatchedJobs->isNotEmpty()
            ? $dispatchedJobs->pluck('rendered_text')->implode("\n\n")
            : $printer->render80mmOrderTicket(
                items: $deltaItems,
                customerName: $tab->customer_name,
                customerIdentifier: $tab->customer_identifier,
                tableNumber: $tab->table_identifier,
                waiterName: $waiterName,
                counterName: $this->activeShift?->counter?->name ?? 'Bar Counter',
                roundNumber: $round,
                tabNumber: $tab->tab_number,
                accompanyingGuestName: $tab->accompanying_guest_name,
                notes: $tab->notes
            );

        $this->isOrderTicketReceipt = true;
        $this->isTableCheckReceipt = false;
        $this->isShiftHandoverSlip = false;
        $this->resetCustomerOnReceiptClose = true;
        $this->showReceiptModal = true;
        $jobTags = $dispatchedJobs->map(fn ($j) => strtoupper($j->ticket_type) . ' ' . $j->job_number)->implode(' • ');
        $this->successMessage = "OT Round #{$round} generated for " . ($tab->table_identifier ?: $tab->tab_number) . ($jobTags !== '' ? " [{$jobTags}]" : '') . '.';
    }

    public function holdCurrentCart(): void
    {
        $this->clearMessages();

        if (!$this->activeShift) {
            $this->errorMessage = "Cannot park bill without an active open shift.";
            return;
        }

        if (empty($this->cart)) {
            $this->errorMessage = "Cannot park an empty bill.";
            return;
        }

        if (!$this->hasSelectedCustomer()) {
            $this->errorMessage = "Member-First Policy: Please select a member, saved guest, or room occupant to park the tab.";
            $this->dispatch('focus-customer-search');
            return;
        }

        $maxTabs = (int) \App\Domain\Shared\Models\SystemSetting::get('pos_max_held_tabs', config('club.pos.max_held_tabs', 50));
        $currentOpenCount = PosHeldTab::forShift($this->activeShift->id)->open()->count();

        if (!$this->activeHeldTabId && $currentOpenCount >= $maxTabs) {
            $this->errorMessage = "Cannot hold bill: Limit of {$maxTabs} concurrent active tabs reached on this shift.";
            return;
        }

        $wasUpdate = (bool) $this->activeHeldTabId;
        $tab = $this->upsertCurrentCartTab();
        $actionWord = $wasUpdate ? 'updated' : 'parked';
        $this->successMessage = "Tab #{$tab->tab_number} {$actionWord} for {$tab->customer_name} (₹" . number_format($this->cartNet, 2) . ").";

        $this->showHoldTabModal = false;
        $this->resetWorkspaceToNewBill();
    }

    public function loadHeldTab(int $tabId): void
    {
        $this->clearMessages();

        $tab = PosHeldTab::with(['member.person', 'member.wallet', 'member.activeCard', 'member.category', 'roomReservation.facility', 'guest.person'])
            ->find($tabId);

        if (!$tab || $tab->status !== 'open') {
            $this->errorMessage = "Held tab is no longer active or was settled.";
            return;
        }

        // If current cart is dirty and not this tab, auto-save if on another tab or block
        if (!empty($this->cart) && $this->activeHeldTabId !== $tabId) {
            if ($this->activeHeldTabId) {
                $currentTab = PosHeldTab::find($this->activeHeldTabId);
                if ($currentTab && $currentTab->status === 'open') {
                    $currentTab->update([
                        'cart_items' => $this->cart,
                        'gross_amount_paise' => (int) round($this->cartGross * 100),
                        'discount_amount_paise' => (int) round($this->cartDiscount * 100),
                        'tax_amount_paise' => (int) round($this->cartTax * 100),
                        'net_amount_paise' => (int) round($this->cartNet * 100),
                    ]);
                }
            } else {
                $this->errorMessage = "Please park (<kbd>F6</kbd>) or clear your current bill before switching tabs.";
                return;
            }
        }

        $this->activeHeldTabId = $tab->id;
        $this->tabTableIdentifier = $tab->table_identifier;
        $this->tableNumber = $tab->table_identifier;
        $this->accompanyingGuestName = $tab->accompanying_guest_name;
        $this->selectedWaiterId = $tab->waiter_id;
        $this->tipAmount = round(($tab->tip_amount_paise ?? 0) / 100, 2);
        $this->tabNotes = $tab->notes;
        $this->customerType = $tab->customer_type;

        if ($tab->customer_type === 'room_guest' && $tab->roomReservation) {
            $this->selectedRoomReservation = $tab->roomReservation;
            $this->selectedGuest = $tab->guest;
            $this->selectedMember = $tab->roomReservation->sponsorMember;
            $this->activeCard = null;
            $this->memberWalletBalancePaise = (int) ($this->selectedMember?->wallet?->balance_paise ?? 0);
            $this->searchQuery = "{$tab->roomReservation->facility->name} - {$tab->customer_name}";
        } elseif ($tab->customer_type === 'guest' && $tab->guest) {
            $this->selectedRoomReservation = null;
            $this->selectedMember = null;
            $this->activeCard = null;
            $this->memberWalletBalancePaise = 0;
            $this->selectedGuest = $tab->guest->loadMissing(['person', 'sponsor.person']);
            $this->customerType = 'guest';
            $this->searchQuery = $this->selectedGuest->name;
        } elseif ($tab->member) {
            $this->selectedRoomReservation = null;
            $this->selectedGuest = null;
            $this->customerType = 'member';
            $this->selectMemberRecord($tab->member, $tab->member->activeCard);
            $this->searchQuery = $tab->member->membership_number;
        }

        $this->cart = $tab->cart_items ?? [];
        $this->isGuestSale = collect($this->cart)->contains(
            fn ($item) => str_contains(strtolower((string) ($item['name'] ?? '')), 'guest')
        );
        $this->recalculateCart();
        $this->showHeldTabsListModal = false;
        if ($this->isBarTableGridMode()) {
            $this->barGridView = 'order';
        }
        $this->successMessage = "Loaded Tab #{$tab->tab_number}: {$tab->customer_name} ({$tab->formatted_net_amount}).";
        $this->dispatch('focus-item-search');
    }

    public function voidActiveHeldTab(?string $reason = null): void
    {
        if (!$this->activeHeldTabId) {
            return;
        }

        $tab = PosHeldTab::find($this->activeHeldTabId);
        if ($tab && $tab->status === 'open') {
            $tab->update([
                'status' => 'voided',
                'notes' => trim(($tab->notes ?? '') . " [Voided: " . ($reason ?: 'Cancelled by staff') . "]"),
            ]);
            $this->successMessage = "Tab #{$tab->tab_number} for {$tab->customer_name} has been voided.";
        }

        $this->resetWorkspaceToNewBill();
    }

    public function resetWorkspaceToNewBill(): void
    {
        $this->activeHeldTabId = null;
        $this->tabTableIdentifier = null;
        $this->tabNotes = null;
        $this->tableNumber = null;
        $this->selectedWaiterId = null;
        $this->tipAmount = 0.00;
        $this->accompanyingGuestName = null;
        $this->resetMember();
        $this->cart = [];
        $this->isGuestSale = false;
        $this->recalculateCart();
        if ($this->isBarTableGridMode()) {
            $this->barGridView = 'tables';
        } else {
            $this->dispatch('focus-customer-search');
        }
    }

    public function checkForExistingOpenTab(Member|RoomReservation|Guest $customer): void
    {
        if (!$this->activeShift || $this->activeHeldTabId) {
            return;
        }

        $query = PosHeldTab::forShift($this->activeShift->id)
            ->open()
            ->with('waiter');

        if ($customer instanceof Member) {
            $query->where('customer_type', 'member')
                ->where('member_id', $customer->id);
        } elseif ($customer instanceof RoomReservation) {
            $query->where('customer_type', 'room_guest')
                ->where('room_reservation_id', $customer->id);
        } elseif ($customer instanceof Guest) {
            $query->where('customer_type', 'guest')
                ->where('guest_id', $customer->id);
        }

        $openTabs = $query->latest()->get();

        if ($openTabs->isNotEmpty()) {
            $this->existingOpenTabsList = $openTabs->map(function (PosHeldTab $t) {
                $itemsSummary = collect($t->cart_items ?? [])->map(function ($i) {
                    return ($i['quantity'] ?? 1) . 'x ' . ($i['name'] ?? 'Item');
                })->implode(', ');

                return [
                    'id' => $t->id,
                    'tab_number' => $t->tab_number,
                    'table_identifier' => $t->table_identifier ?: 'Unassigned Table',
                    'accompanying_guest_name' => $t->accompanying_guest_name,
                    'waiter_name' => $t->waiter ? "{$t->waiter->name} ({$t->waiter->code})" : 'Direct Counter',
                    'items_count' => count($t->cart_items ?? []),
                    'items_summary' => $itemsSummary ?: 'No items',
                    'net_amount' => round(($t->net_amount_paise ?: 0) / 100, 2),
                    'held_time' => $t->held_at ? $t->held_at->diffForHumans() : 'recently',
                ];
            })->toArray();

            $this->promptExistingTabId = $openTabs->first()->id;
            $this->showExistingTabPromptModal = true;
        } else {
            $this->existingOpenTabsList = [];
            $this->promptExistingTabId = null;
            $this->showExistingTabPromptModal = false;
        }
    }

    public function resumePromptTab(?int $tabId = null): void
    {
        $id = $tabId ?? $this->promptExistingTabId;
        $this->showExistingTabPromptModal = false;
        $this->existingOpenTabsList = [];
        $this->promptExistingTabId = null;

        if (!$id) {
            return;
        }

        $tab = PosHeldTab::find($id);
        if (!$tab || $tab->status !== 'open') {
            $this->errorMessage = "Held tab is no longer active or was settled.";
            return;
        }

        $pendingNewItems = $this->cart;

        $this->cart = [];
        $this->loadHeldTab($id);

        if (!empty($pendingNewItems)) {
            foreach ($pendingNewItems as $newItem) {
                $matched = false;
                foreach ($this->cart as &$existingItem) {
                    if ($existingItem['tariff_id'] === $newItem['tariff_id']) {
                        $existingItem['quantity'] += $newItem['quantity'];
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    $this->cart[] = $newItem;
                }
            }
            $this->recalculateCart();
        }

        $this->dispatch('focus-item-search');
    }

    public function dismissExistingTabPrompt(): void
    {
        $this->showExistingTabPromptModal = false;
        $this->existingOpenTabsList = [];
        $this->promptExistingTabId = null;
        $this->dispatch('focus-item-search');
    }

    // ==========================================
    // Checkout & Payment Confirmation
    // ==========================================

    public function openSettleBillModal(): void
    {
        $this->clearMessages();
        $this->ensureBarOrderView();

        if ($this->hasOutstandingUnsettledBills) {
            $this->errorMessage = "Ordering locked! Member has outstanding walk-out dues that must be settled first.";
            $this->showOutstandingDuesModal = true;
            return;
        }

        if (!$this->activeShift) {
            $this->errorMessage = "Cannot checkout without an open counter shift.";
            return;
        }

        if (empty($this->cart)) {
            $this->errorMessage = "Cart is empty. Add items to checkout.";
            return;
        }

        if ($this->isGuestSale && !$this->selectedMember && empty($this->guestFirstName)) {
            $this->errorMessage = "A sponsoring member or guest registration is required for guest entry.";
            return;
        }

        $totalPaise = (int) round(($this->cartNet + $this->tipAmount) * 100);
        $this->pendingTenderType = ($this->selectedMember && $this->memberWalletBalancePaise >= $totalPaise)
            ? TenderType::PREPAID->value
            : TenderType::CASH->value;

        $this->showPaymentConfirmModal = true;
    }

    /**
     * Post current POS cart to the checked-in guest's Room Folio (settled at Room Checkout).
     */
    public function chargeToRoomFolio(BillingService $billingService, RoomReservationService $roomService): void
    {
        $this->clearMessages();

        if (! auth('web')->user()?->hasClubPermission('sales.checkout')) {
            $this->showPaymentConfirmModal = false;
            $this->errorMessage = 'Access denied. Posting room folio charges requires sales.checkout permission.';
            return;
        }

        if (! $this->activeShift) {
            $this->errorMessage = 'Cannot post to Room Folio without an open counter shift.';
            return;
        }

        if (empty($this->cart)) {
            $this->errorMessage = 'Cart is empty. Add items before charging to Room Folio.';
            return;
        }

        if (! $this->selectedRoomReservation) {
            $this->errorMessage = 'Please select a checked-in Room Guest first.';
            return;
        }

        try {
            $res = $this->selectedRoomReservation->fresh(['facility', 'guest.person', 'sponsorMember']);
            $customer = $this->selectedGuest ?? $this->selectedMember ?? Member::first();
            if (! $customer) {
                throw new \RuntimeException('No valid customer record linked to this room reservation.');
            }

            $billItems = [];
            $primaryDept = $this->cart[0]['department_code'] ?? 'bar';
            foreach ($this->cart as $item) {
                $payload = [
                    'department_code' => $item['department_code'],
                    'item_type' => 'tariff',
                    'item_id' => $item['tariff_id'],
                    'item_name' => $item['name'],
                    'quantity' => $item['quantity'],
                    'unit_price_paise' => $item['unit_price_paise'],
                    'tax_percent' => $item['tax_percent'],
                ];
                if (! empty($item['discount_amount_paise'])) {
                    $payload['expected_discount_paise'] = (int) $item['discount_amount_paise'];
                }
                $billItems[] = $payload;
            }

            $guestName = $this->selectedGuest?->name ?? $res->occupant_name;
            $bill = $billingService->createDraftBill(
                shift: $this->activeShift,
                customer: $customer,
                departmentCode: $primaryDept,
                items: $billItems,
                idempotencyKey: 'folio_' . $res->id . '_' . $this->activeShift->id . '_' . time() . '_' . Str::random(6),
                notes: "Room Folio Order — {$res->facility->name} (Resident: {$guestName})",
                userId: auth()->id(),
                promotionContext: $this->getPromotionContext(),
                waiterId: $this->selectedWaiterId,
                tableNumber: $this->tableNumber ?: $this->tabTableIdentifier,
                accompanyingGuestName: $this->accompanyingGuestName ? trim($this->accompanyingGuestName) : null
            );

            $folioCharge = $roomService->postRoomFolioCharge(
                reservation: $res,
                bill: $bill,
                description: null,
                actor: auth()->user(),
            );

            if ($this->activeHeldTabId) {
                $tab = PosHeldTab::find($this->activeHeldTabId);
                if ($tab && $tab->status === 'open') {
                    $tab->update([
                        'status' => 'settled',
                        'settled_at' => now(),
                        'settled_bill_id' => $bill->id,
                    ]);
                }
                $this->activeHeldTabId = null;
                $this->tabTableIdentifier = null;
                $this->tabNotes = null;
            }

            $this->showPaymentConfirmModal = false;
            $this->pendingTenderType = null;
            $this->successMessage = sprintf(
                'Order ₹%s posted to %s Room Folio (Bill #%s). Balance will settle at Room Checkout.',
                number_format($folioCharge->amount_paise / 100, 2),
                $res->facility->name,
                $bill->bill_number
            );
            $this->resetWorkspaceToNewBill();
        } catch (\Throwable $e) {
            $this->showPaymentConfirmModal = false;
            $this->errorMessage = $e->getMessage();
        }
    }

    public function selectPendingTender(string $tenderTypeStr): void
    {
        $tenderType = TenderType::tryFrom($tenderTypeStr);
        if (!$tenderType) {
            return;
        }

        if ($tenderType === TenderType::PREPAID && !$this->selectedMember) {
            return;
        }

        $this->pendingTenderType = $tenderType->value;
    }

    public function initiateCheckout(string $tenderTypeStr): void
    {
        $this->clearMessages();
        $this->ensureBarOrderView();

        if ($this->hasOutstandingUnsettledBills) {
            $this->errorMessage = "Ordering locked! Member has outstanding walk-out dues that must be settled first.";
            $this->showOutstandingDuesModal = true;
            return;
        }

        if (!$this->activeShift) {
            $this->errorMessage = "Cannot checkout without an open counter shift.";
            return;
        }

        if (empty($this->cart)) {
            $this->errorMessage = "Cart is empty. Add items to checkout.";
            return;
        }

        $tenderType = TenderType::tryFrom($tenderTypeStr);
        if (!$tenderType) {
            $this->errorMessage = "Invalid payment tender type.";
            return;
        }

        $tipPaise = (int) round($this->tipAmount * 100);
        $totalPaise = (int) round(($this->cartNet + $this->tipAmount) * 100);

        // Pre-validation for Prepaid Wallet: Strict No-Credit
        if ($tenderType === TenderType::PREPAID) {
            if (!$this->selectedMember) {
                $this->errorMessage = "Please select a member card to pay using Prepaid Wallet.";
                $this->dispatch('focus-customer-search');
                return;
            }

            if ($this->memberWalletBalancePaise < $totalPaise) {
                $this->errorMessage = sprintf(
                    "Insufficient prepaid balance (Available: ₹%.2f, Required: ₹%.2f%s). No credit permitted.",
                    $this->memberWalletBalancePaise / 100.0,
                    $totalPaise / 100.0,
                    $tipPaise > 0 ? sprintf(" including ₹%.2f tip", $this->tipAmount) : ""
                );
                return;
            }
        }

        // Guest validation
        if ($this->isGuestSale && !$this->selectedMember && empty($this->guestFirstName)) {
            $this->errorMessage = "A sponsoring member or guest registration is required for guest entry.";
            return;
        }

        // Open Confirmation Dialog
        $this->pendingTenderType = $tenderTypeStr;
        $this->showPaymentConfirmModal = true;
    }

    public function confirmCheckout(
        BillingService $billingService,
        GuestService $guestService,
        ReceiptPrinterInterface $printer
    ): void {
        $this->clearMessages();

        if (! auth('web')->user()?->hasClubPermission('sales.checkout')) {
            $this->showPaymentConfirmModal = false;
            $this->errorMessage = 'Access denied. Completing POS checkouts requires sales.checkout permission.';
            return;
        }

        // 1. Double submit & race condition safeguard
        if ($this->isProcessingPayment) {
            return;
        }

        if (!$this->pendingTenderType) {
            $this->showPaymentConfirmModal = false;
            return;
        }

        $this->isProcessingPayment = true;

        try {
            if (!$this->activeShift) {
                throw new \RuntimeException("Cannot checkout without an open counter shift.");
            }

            if (empty($this->cart)) {
                throw new \RuntimeException("Cart is empty.");
            }

            $tenderType = TenderType::from($this->pendingTenderType);
            $tipPaise = max(0, (int) round($this->tipAmount * 100));
            $totalPaise = (int) round(($this->cartNet + $this->tipAmount) * 100);

            // Re-verify prepaid balance
            if ($tenderType === TenderType::PREPAID) {
                if (!$this->selectedMember) {
                    throw new \RuntimeException("Please select a member to pay using Prepaid Wallet.");
                }

                if ($this->memberWalletBalancePaise < $totalPaise) {
                    throw new \RuntimeException(sprintf(
                        "Insufficient prepaid balance (Available: ₹%.2f, Required: ₹%.2f%s). No credit permitted.",
                        $this->memberWalletBalancePaise / 100.0,
                        $totalPaise / 100.0,
                        $tipPaise > 0 ? sprintf(" including ₹%.2f tip", $this->tipAmount) : ""
                    ));
                }
            }

            // Determine customer & bill narration
            $customer = null;
            $notes = '';

            if ($this->selectedRoomReservation) {
                $customer = $this->selectedGuest ?? $this->selectedMember ?? Member::first();
                $guestName = $this->selectedGuest?->name ?? $this->selectedRoomReservation->occupant_name;
                $notes = "Counter sale for {$this->selectedRoomReservation->facility->name} (Resident: {$guestName})";
            } elseif ($this->isGuestSale && !empty($this->guestFirstName)) {
                if (! auth('web')->user()?->hasClubPermission('guests.register')) {
                    throw new \RuntimeException("Access denied. Registering guests or issuing guest passes requires guests.register permission.");
                }
                if (!$this->selectedMember) {
                    throw new \RuntimeException("A sponsoring member is required for guest entry.");
                }
                $guest = $guestService->registerGuest(
                    personData: [
                        'first_name' => $this->guestFirstName,
                        'last_name' => $this->guestLastName ?: null,
                        'phone' => $this->guestPhone ?: null,
                    ],
                    sponsorType: Member::class,
                    sponsorId: $this->selectedMember->id
                );
                $customer = $guest;
            } else {
                $customer = $this->selectedMember ?? $this->selectedGuest;
                if ($customer instanceof Guest) {
                    $notes = "Counter sale for Registered Guest: {$customer->name}";
                }
            }

            if (!$customer) {
                throw new \RuntimeException("Please select a customer, room guest, or provide guest registration details.");
            }

            $billItems = [];
            $primaryDept = $this->cart[0]['department_code'] ?? 'bar';

            foreach ($this->cart as $item) {
                $itemPayload = [
                    'department_code' => $item['department_code'],
                    'item_type' => 'tariff',
                    'item_id' => $item['tariff_id'],
                    'item_name' => $item['name'],
                    'quantity' => $item['quantity'],
                    'unit_price_paise' => $item['unit_price_paise'],
                    'tax_percent' => $item['tax_percent'],
                ];

                if (!empty($item['discount_amount_paise'])) {
                    $itemPayload['expected_discount_paise'] = (int) $item['discount_amount_paise'];
                }

                $billItems[] = $itemPayload;
            }

            // Server-side unique idempotency key
            $idempotencyKey = 'bill_' . $this->activeShift->id . '_' . time() . '_' . Str::random(8);

            $bill = $billingService->createDraftBill(
                shift: $this->activeShift,
                customer: $customer,
                departmentCode: $primaryDept,
                items: $billItems,
                idempotencyKey: $idempotencyKey,
                notes: $notes,
                userId: auth()->id(),
                promotionContext: $this->getPromotionContext(),
                waiterId: $this->selectedWaiterId,
                tableNumber: $this->tableNumber ?: $this->tabTableIdentifier,
                accompanyingGuestName: $this->accompanyingGuestName ? trim($this->accompanyingGuestName) : null
            );

            $checkoutResult = $billingService->checkout(
                bill: $bill,
                tenders: [
                    [
                        'tender_type' => $tenderType,
                        'amount_paise' => $totalPaise,
                    ]
                ],
                userId: auth()->id(),
                tipAmountPaise: $tipPaise
            );

            $this->tipAmount = 0.00;

            // Refresh balances
            if ($this->selectedMember) {
                $this->selectedMember->load('wallet');
                $this->memberWalletBalancePaise = (int) ($this->selectedMember->wallet?->balance_paise ?? 0);
            }

            $this->refreshActiveShift();

            $receipts = collect($checkoutResult['receipts'] ?? PaymentReceipt::where('bill_id', $bill->id)->get());
            $firstReceipt = $receipts->first();
            $this->lastReceiptNumber = $bill->bill_number;
            $this->receiptContent = $printer->render80mmReceipt($bill, $firstReceipt);

            $this->showPaymentConfirmModal = false;
            $this->pendingTenderType = null;
            $this->resetCustomerOnReceiptClose = true;
            $this->showReceiptModal = true;

            // Settle active held tab if applicable
            if ($this->activeHeldTabId) {
                $tab = PosHeldTab::find($this->activeHeldTabId);
                if ($tab && $tab->status === 'open') {
                    $tab->update([
                        'status' => 'settled',
                        'settled_at' => now(),
                        'settled_bill_id' => $bill->id,
                    ]);
                }
                $this->activeHeldTabId = null;
                $this->tabTableIdentifier = null;
                $this->tabNotes = null;
            }

            $this->successMessage = "Bill {$bill->bill_number} settled successfully via {$tenderType->label()}! Total: ₹" . number_format($this->cartNet, 2);
            $this->clearCart();
            $this->guestFirstName = '';
            $this->guestLastName = '';
            $this->guestPhone = '';
        } catch (\Exception $e) {
            $this->errorMessage = $e->getMessage();
            $this->showPaymentConfirmModal = false;
        } finally {
            $this->isProcessingPayment = false;
        }
    }

    public function closePaymentConfirmModal(): void
    {
        $this->showPaymentConfirmModal = false;
        $this->pendingTenderType = null;
        $this->dispatch('focus-item-search');
    }

    // Direct legacy checkout wrapper (for backward compatibility)
    public function checkout(
        string $tenderTypeStr,
        BillingService $billingService,
        GuestService $guestService,
        ReceiptPrinterInterface $printer
    ): void {
        $this->initiateCheckout($tenderTypeStr);
        if ($this->showPaymentConfirmModal) {
            $this->confirmCheckout($billingService, $guestService, $printer);
        }
    }

    public function closeReceiptModal(): void
    {
        $this->showReceiptModal = false;
        $this->receiptContent = '';
        $this->isTableCheckReceipt = false;
        $this->isOrderTicketReceipt = false;
        $this->isShiftHandoverSlip = false;
        $this->isUpiQrSlip = false;
        $this->receiptUpiQr = null;
        if ($this->resetCustomerOnReceiptClose) {
            $this->resetWorkspaceToNewBill();
            $this->resetCustomerOnReceiptClose = false;
        } else {
            $this->dispatch('focus-item-search');
        }
    }

    // ==========================================
    // Pre-Settlement Floor Service Table Check
    // ==========================================

    public function printCurrentCartTableCheck(ReceiptPrinterInterface $printer): void
    {
        $this->clearMessages();

        if (empty($this->cart)) {
            $this->errorMessage = "Cannot print table check: cart is empty.";
            return;
        }

        if (!$this->hasSelectedCustomer()) {
            $this->errorMessage = "Member-First Policy: Please select a member, saved guest, or room occupant first to print their table check.";
            $this->dispatch('focus-customer-search');
            return;
        }

        $customerName = $this->selectedRoomReservation
            ? ($this->selectedGuest?->name ?? $this->selectedRoomReservation->facility->name . ' Resident')
            : ($this->selectedMember?->name ?? $this->selectedGuest?->name ?? 'Customer');

        $customerIdentifier = $this->selectedRoomReservation
            ? $this->selectedRoomReservation->facility->code
            : ($this->selectedMember?->membership_number ?? ($this->selectedGuest ? 'GUEST-' . $this->selectedGuest->id : 'MEMBER'));

        $waiterName = null;
        if ($this->selectedWaiterId) {
            $waiter = Waiter::find($this->selectedWaiterId);
            if ($waiter) {
                $waiterName = "{$waiter->name} ({$waiter->code})";
            }
        }

        $grossPaise = (int) round($this->cartGross * 100);
        $taxPaise = (int) round($this->cartTax * 100);
        $netPaise = (int) round($this->cartNet * 100);
        $discountPaise = (int) round($this->cartDiscount * 100);
        $counterName = $this->activeShift?->counter?->name ?? 'Counter Till';

        $tabNumber = null;
        if ($this->activeHeldTabId) {
            $activeTab = PosHeldTab::find($this->activeHeldTabId);
            $tabNumber = $activeTab?->tab_number;
        }

        $this->receiptContent = $printer->render80mmTableCheck(
            cartItems: $this->cart,
            customerName: $customerName,
            customerIdentifier: $customerIdentifier,
            tableNumber: $this->tableNumber,
            waiterName: $waiterName,
            counterName: $counterName,
            grossPaise: $grossPaise,
            taxPaise: $taxPaise,
            netPaise: $netPaise,
            discountPaise: $discountPaise,
            tabNumber: $tabNumber,
            accompanyingGuestName: $this->accompanyingGuestName
        );

        $this->isTableCheckReceipt = true;
        $this->isUpiQrSlip = false;
        $this->receiptUpiQr = SystemSetting::getBool('print_upi_qr_on_receipts', true)
            ? $this->buildPosUpiQrPayload((int) $netPaise, trim(($tabNumber ? $tabNumber . ' ' : '') . ($this->tableNumber ?: $customerName)), 136)
            : null;
        $this->resetCustomerOnReceiptClose = false;
        $this->showReceiptModal = true;
        $this->successMessage = "Table Check generated for {$customerName} (" . ($this->tableNumber ?: 'Bar/Counter') . "). Hand to floor bearer.";
    }

    public function printHeldTabTableCheck(int $tabId, ReceiptPrinterInterface $printer): void
    {
        $this->clearMessages();

        $tab = PosHeldTab::with('waiter')->find($tabId);
        if (!$tab) {
            $this->errorMessage = "Running tab not found.";
            return;
        }

        $waiterName = $tab->waiter ? "{$tab->waiter->name} ({$tab->waiter->code})" : null;
        $counterName = $tab->counter?->name ?? $this->activeShift?->counter?->name ?? 'Counter Till';

        $this->receiptContent = $printer->render80mmTableCheck(
            cartItems: (array) ($tab->cart_items ?? []),
            customerName: $tab->customer_name ?? 'Member',
            customerIdentifier: $tab->customer_identifier,
            tableNumber: $tab->table_identifier,
            waiterName: $waiterName,
            counterName: $counterName,
            grossPaise: (int) ($tab->gross_amount_paise ?? 0),
            taxPaise: (int) ($tab->tax_amount_paise ?? 0),
            netPaise: (int) ($tab->net_amount_paise ?? 0),
            discountPaise: (int) ($tab->discount_amount_paise ?? 0),
            tabNumber: $tab->tab_number,
            accompanyingGuestName: $tab->accompanying_guest_name
        );

        $this->isTableCheckReceipt = true;
        $this->isUpiQrSlip = false;
        $this->receiptUpiQr = SystemSetting::getBool('print_upi_qr_on_receipts', true)
            ? $this->buildPosUpiQrPayload((int) ($tab->net_amount_paise ?? 0), trim("{$tab->tab_number} " . ($tab->table_identifier ?: $tab->customer_name)), 136)
            : null;
        $this->resetCustomerOnReceiptClose = false;
        $this->showReceiptModal = true;
        $this->successMessage = "Table Check generated for Tab #{$tab->tab_number} ({$tab->customer_name}). Hand to floor bearer.";
    }

    public function buildPosUpiQrPayload(int $amountPaise, ?string $note = null, int $size = 148): ?array
    {
        return app(\App\Domain\Finance\Services\UpiQrService::class)->renderQrPayload(
            amountPaise: $amountPaise,
            note: $note,
            size: $size
        );
    }

    public function openStandaloneUpiQrSlip(): void
    {
        $this->clearMessages();
        $totalPaise = (int) round(($this->cartNet + $this->tipAmount) * 100);
        if ($totalPaise <= 0) {
            $this->errorMessage = 'Add items before generating a payable UPI QR slip.';

            return;
        }

        $note = trim(($this->tableNumber ? $this->tableNumber . ' ' : '') . ($this->selectedMember?->membership_number ?? 'POS'));
        $qr = $this->buildPosUpiQrPayload($totalPaise, $note, 176);

        if (! $qr) {
            $this->errorMessage = 'No Club UPI ID configured. Set it under System Settings -> Club Info or Bank Accounts.';

            return;
        }

        $clubName = SystemSetting::get('club_name', config('club.name', 'Malabar Club'));
        $counterName = $this->activeShift?->counter?->name ?? 'Counter POS';
        $customerLabel = $this->selectedMember
            ? trim(($this->selectedMember->person?->first_name ?? '') . ' ' . ($this->selectedMember->person?->last_name ?? '') . " ({$this->selectedMember->membership_number})")
            : ($this->tableNumber ?: 'Counter Customer');

        $this->receiptContent = sprintf(
            "================================================\n%s\n%s\n================================================\nCustomer: %s\nCounter:  %s\nPayable:  ₹%s\nUPI ID:   %s\n------------------------------------------------",
            str_pad(mb_substr($clubName, 0, 48), 24 + intdiv(mb_strlen(mb_substr($clubName, 0, 48)), 2), ' ', STR_PAD_LEFT),
            '            UPI PAYMENT QR SLIP',
            $customerLabel,
            $counterName,
            number_format($totalPaise / 100, 2),
            $qr['upi_id']
        );

        $this->receiptUpiQr = $qr;
        $this->isUpiQrSlip = true;
        $this->isTableCheckReceipt = false;
        $this->isOrderTicketReceipt = false;
        $this->isShiftHandoverSlip = false;
        $this->resetCustomerOnReceiptClose = false;
        $this->showPaymentConfirmModal = false;
        $this->showReceiptModal = true;
    }

    // ==========================================
    // Unsettled Walk-Out Recording
    // ==========================================

    public function openUnsettledWalkoutModal(): void
    {
        $this->clearMessages();

        if (empty($this->cart)) {
            $this->errorMessage = "Cannot record an empty cart as an unsettled bill.";
            return;
        }

        if (!$this->selectedMember && !$this->selectedRoomReservation) {
            $this->errorMessage = "Member-First Policy: Please select the member who left the counter.";
            $this->dispatch('focus-customer-search');
            return;
        }

        $this->showUnsettledWalkoutModal = true;
    }

    public function closeUnsettledWalkoutModal(): void
    {
        $this->showUnsettledWalkoutModal = false;
    }

    public function recordUnsettledWalkout(BillingService $billingService): void
    {
        $this->clearMessages();

        if (!$this->activeShift) {
            $this->errorMessage = "Cannot record bills without an open counter shift.";
            $this->showUnsettledWalkoutModal = false;
            return;
        }

        if (empty($this->cart)) {
            $this->errorMessage = "Cart is empty.";
            $this->showUnsettledWalkoutModal = false;
            return;
        }

        $customer = $this->selectedRoomReservation 
            ? ($this->selectedGuest ?? $this->selectedMember ?? Member::first()) 
            : ($this->selectedMember ?? $this->selectedGuest);

        if (!$customer) {
            $this->errorMessage = "A member or customer must be selected to record an unsettled walk-out.";
            $this->showUnsettledWalkoutModal = false;
            return;
        }

        try {
            $billItems = [];
            $primaryDept = $this->cart[0]['department_code'] ?? 'bar';

            foreach ($this->cart as $item) {
                $itemPayload = [
                    'department_code' => $item['department_code'],
                    'item_type' => 'tariff',
                    'item_id' => $item['tariff_id'],
                    'item_name' => $item['name'],
                    'quantity' => $item['quantity'],
                    'unit_price_paise' => $item['unit_price_paise'],
                    'tax_percent' => $item['tax_percent'],
                ];
                if (!empty($item['discount_amount_paise'])) {
                    $itemPayload['expected_discount_paise'] = (int) $item['discount_amount_paise'];
                }
                $billItems[] = $itemPayload;
            }

            $idempotencyKey = 'walkout_' . $this->activeShift->id . '_' . time() . '_' . Str::random(8);
            $notes = "Unsettled walk-out bill. Table/Spot: " . ($this->tableNumber ?: ($this->tabTableIdentifier ?: 'Counter'));

            $bill = $billingService->createDraftBill(
                shift: $this->activeShift,
                customer: $customer,
                departmentCode: $primaryDept,
                items: $billItems,
                idempotencyKey: $idempotencyKey,
                notes: $notes,
                userId: auth()->id(),
                promotionContext: $this->getPromotionContext(),
                waiterId: $this->selectedWaiterId,
                tableNumber: $this->tableNumber ?: $this->tabTableIdentifier,
                accompanyingGuestName: $this->accompanyingGuestName ? trim($this->accompanyingGuestName) : null
            );

            $billingService->recordUnsettledWalkout(
                bill: $bill,
                reason: $this->unsettledWalkoutReason ?: 'Member left counter without making payment',
                userId: auth()->id(),
                waiterId: $this->selectedWaiterId,
                tableNumber: $this->tableNumber ?: $this->tabTableIdentifier
            );

            // Settle active held tab if applicable
            if ($this->activeHeldTabId) {
                $heldTab = PosHeldTab::find($this->activeHeldTabId);
                if ($heldTab && $heldTab->status === 'open') {
                    $heldTab->update([
                        'status' => 'settled',
                        'settled_at' => now(),
                        'settled_bill_id' => $bill->id,
                    ]);
                }
                $this->activeHeldTabId = null;
                $this->tabTableIdentifier = null;
                $this->tabNotes = null;
            }

            $customerName = $this->selectedMember?->person?->first_name 
                ? "{$this->selectedMember->person->first_name} {$this->selectedMember->person->last_name} ({$this->selectedMember->membership_number})"
                : 'Customer';

            $this->cart = [];
            $this->recalculateCart();
            $this->showUnsettledWalkoutModal = false;

            $this->successMessage = "Bill #{$bill->bill_number} (₹" . number_format($bill->net_amount, 2) . ") recorded as UNSETTLED WALK-OUT for {$customerName}. Cellar stock has been deducted. Future ordering for this member is now locked.";

            $this->checkForOutstandingUnsettledBills();
        } catch (\Throwable $e) {
            $this->errorMessage = "Failed to record unsettled walkout: " . $e->getMessage();
            $this->showUnsettledWalkoutModal = false;
        }
    }

    // ==========================================
    // Outstanding Dues Settlement & Lockout
    // ==========================================

    public function checkForOutstandingUnsettledBills(): void
    {
        $customer = $this->selectedMember ?? $this->selectedGuest;
        if (!$customer) {
            $this->hasOutstandingUnsettledBills = false;
            $this->outstandingBillsList = [];
            $this->outstandingTotalPaise = 0;
            $this->showOutstandingDuesModal = false;
            return;
        }

        $bills = app(BillingService::class)->getOutstandingUnsettledBills($customer);

        if ($bills->isNotEmpty()) {
            $this->hasOutstandingUnsettledBills = true;
            $this->outstandingBillsList = $bills->map(function (Bill $b) {
                return [
                    'id' => $b->id,
                    'bill_number' => $b->bill_number,
                    'business_date' => $b->business_date?->format('d M Y') ?? $b->created_at->format('d M Y'),
                    'created_at' => $b->created_at->format('d M Y, h:i A'),
                    'table_number' => $b->table_number ?? 'Bar / Counter',
                    'waiter_name' => $b->waiter ? "{$b->waiter->name} ({$b->waiter->code})" : 'Unassigned',
                    'waiter_id' => $b->waiter_id,
                    'net_amount_paise' => $b->net_amount_paise,
                    'net_amount' => round($b->net_amount_paise / 100, 2),
                    'unsettled_reason' => $b->unsettled_reason ?: 'Walk-out without payment',
                    'lines' => $b->lines->map(fn ($l) => "{$l->quantity}x {$l->item_name}")->implode(', '),
                ];
            })->toArray();

            $this->outstandingTotalPaise = (int) $bills->sum('net_amount_paise');
            $this->settlingBillId = $bills->first()->id;
            $this->settlingBillTipAmount = 0.00;
            $this->settlingTenderType = ($this->memberWalletBalancePaise >= $bills->first()->net_amount_paise) ? 'prepaid' : 'cash';
            $this->showOutstandingDuesModal = true;
        } else {
            $this->hasOutstandingUnsettledBills = false;
            $this->outstandingBillsList = [];
            $this->outstandingTotalPaise = 0;
            $this->showOutstandingDuesModal = false;
        }
    }

    public function closeOutstandingDuesModal(): void
    {
        $this->showOutstandingDuesModal = false;
    }

    public function openOutstandingDuesModal(): void
    {
        if ($this->hasOutstandingUnsettledBills) {
            $this->showOutstandingDuesModal = true;
        }
    }

    public function settleOutstandingBill(BillingService $billingService, ReceiptPrinterInterface $printer): void
    {
        $this->clearMessages();

        if (! auth('web')->user()?->hasClubPermission('sales.checkout')) {
            $this->errorMessage = 'Access denied. Settling bills requires sales.checkout permission.';
            return;
        }

        if (!$this->settlingBillId) {
            $this->errorMessage = "No outstanding bill selected for settlement.";
            return;
        }

        $bill = Bill::with(['lines', 'waiter', 'customer'])->find($this->settlingBillId);
        if (!$bill || $bill->status !== BillStatus::UNSETTLED) {
            $this->errorMessage = "Bill is no longer in unsettled status.";
            $this->checkForOutstandingUnsettledBills();
            return;
        }

        $tipPaise = max(0, (int) round($this->settlingBillTipAmount * 100));
        $payablePaise = $bill->net_amount_paise + $tipPaise;
        $tenderType = TenderType::tryFrom($this->settlingTenderType) ?? TenderType::CASH;

        // Strict No-Credit check for prepaid wallet
        if ($tenderType === TenderType::PREPAID) {
            if ($this->memberWalletBalancePaise < $payablePaise) {
                $this->errorMessage = sprintf(
                    "Insufficient prepaid balance (Available: ₹%.2f, Required: ₹%.2f). Please recharge wallet or select Cash/UPI.",
                    $this->memberWalletBalancePaise / 100.0,
                    $payablePaise / 100.0
                );
                return;
            }
        }

        try {
            $result = $billingService->checkout(
                bill: $bill,
                tenders: [
                    [
                        'tender_type' => $tenderType,
                        'amount_paise' => $payablePaise,
                    ]
                ],
                userId: auth()->id(),
                tipAmountPaise: $tipPaise
            );

            // Refresh member wallet balance
            if ($this->selectedMember) {
                $this->selectedMember->load('wallet');
                $this->memberWalletBalancePaise = (int) ($this->selectedMember->wallet?->balance_paise ?? 0);
            }

            $this->refreshActiveShift();

            $receipts = collect($result['receipts'] ?? PaymentReceipt::where('bill_id', $bill->id)->get());
            $this->lastReceiptNumber = $bill->bill_number;
            $this->receiptContent = $printer->render80mmReceipt($bill, $receipts->first());
            $this->resetCustomerOnReceiptClose = false;
            $this->showReceiptModal = true;

            $this->successMessage = "Outstanding Bill #{$bill->bill_number} successfully settled (₹" . number_format($payablePaise / 100, 2) . ") via " . $tenderType->label() . ".";

            $this->checkForOutstandingUnsettledBills();
        } catch (\Throwable $e) {
            $this->errorMessage = "Settlement failed: " . $e->getMessage();
        }
    }

    // ==========================================
    // Wallet Top-Up
    // ==========================================

    public function canRechargeWallet(): bool
    {
        return (bool) auth('web')->user()?->hasClubPermission('wallet.recharge');
    }

    public function openRechargeModal(): void
    {
        $this->clearMessages();

        if (! $this->canRechargeWallet()) {
            $this->errorMessage = 'Access denied. Prepaid wallet recharges require wallet.recharge permission.';
            return;
        }

        if (! $this->activeShift) {
            $this->errorMessage = 'Cannot recharge wallet without an open counter shift.';
            return;
        }

        if (! $this->selectedMember) {
            $this->errorMessage = 'Please select an active member first.';
            return;
        }

        $this->showRechargeModal = true;
    }

    public function closeRechargeModal(): void
    {
        $this->showRechargeModal = false;
    }

    public function rechargeWallet(WalletService $walletService, ReceiptPrinterInterface $printer): void
    {
        $this->clearMessages();

        if (! auth('web')->user()?->hasClubPermission('wallet.recharge')) {
            $this->errorMessage = 'Access denied. Prepaid wallet recharges require wallet.recharge permission.';
            return;
        }

        if (!$this->activeShift) {
            $this->errorMessage = "Cannot recharge wallet without an open counter shift.";
            return;
        }

        if (!$this->selectedMember || !$this->selectedMember->wallet) {
            $this->errorMessage = "Please select an active member first.";
            return;
        }

        $amountPaise = (int) round($this->rechargeAmount * 100);
        if ($amountPaise <= 0) {
            $this->errorMessage = "Recharge amount must be greater than zero.";
            return;
        }

        $tender = $this->rechargeTender === 'digital' ? TenderType::DIGITAL : TenderType::CASH;
        $idempotencyKey = 'rcg_' . $this->selectedMember->id . '_' . time() . '_' . Str::random(8);

        try {
            $result = $walletService->recharge(
                wallet: $this->selectedMember->wallet,
                amountPaise: $amountPaise,
                tenderType: $tender,
                idempotencyKey: $idempotencyKey,
                shiftId: $this->activeShift->id,
                providerRef: $this->rechargeRef,
                userId: auth()->id()
            );

            $this->memberWalletBalancePaise = $result['wallet']->balance_paise;
            $this->selectedMember->load('wallet');
            $this->refreshActiveShift();

            $receipt = $result['receipt'];
            $this->lastReceiptNumber = $receipt->receipt_number;
            $this->receiptContent = $printer->render80mmReceipt(null, $receipt);
            $this->showRechargeModal = false;
            $this->showReceiptModal = true;

            $this->successMessage = "Recharge of ₹" . number_format($this->rechargeAmount, 2) . " confirmed! Updated Balance: ₹" . number_format($this->memberWalletBalancePaise / 100, 2);
            $this->rechargeRef = null;
        } catch (\Exception $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    protected function clearMessages(): void
    {
        $this->successMessage = null;
        $this->errorMessage = null;
    }

    public function allowZeroStockSales(): bool
    {
        return \App\Domain\Shared\Models\SystemSetting::getBool('allow_zero_stock_sales', false);
    }

    public function render()
    {
        $counters = Counter::where('is_active', true)->get();
        $tariffs = Tariff::where('is_active', true)->orderBy('department_code')->get();

        $totalHeldTabsCount = $this->activeShift
            ? PosHeldTab::forShift($this->activeShift->id)->open()->count()
            : 0;

        $heldTabs = $this->activeShift
            ? PosHeldTab::forShift($this->activeShift->id)
                ->open()
                ->when(!empty($this->heldTabSearch), function ($q) {
                    $search = trim($this->heldTabSearch);
                    $q->where(function ($sub) use ($search) {
                        $sub->where('customer_name', 'LIKE', "%{$search}%")
                            ->orWhere('customer_identifier', 'LIKE', "%{$search}%")
                            ->orWhere('table_identifier', 'LIKE', "%{$search}%")
                            ->orWhere('tab_number', 'LIKE', "%{$search}%");
                    });
                })
                ->orderBy('updated_at', 'desc')
                ->get()
            : collect();

        $pettyCashAccounts = Account::where('type', 'expense')
            ->where('is_active', true)
            ->whereNotIn('code', ['5010', '5020'])
            ->orderBy('code')
            ->get();

        $showQuickPickItems = \App\Domain\Shared\Models\SystemSetting::getBool('pos_show_quick_items', false);

        $quickPickTariffs = $showQuickPickItems
            ? $tariffs
                ->reject(fn (Tariff $t): bool => $t->department_code === 'accommodation')
                ->take(8)
                ->values()
            : collect();

        $isBarTableGridMode = $this->isBarTableGridMode();
        $barTableCards = collect();
        $otherBarTabs = collect();

        if ($isBarTableGridMode && $this->activeShift) {
            $configuredTables = $this->activeShift->counter->getConfiguredTables();
            $openShiftTabs = PosHeldTab::forShift($this->activeShift->id)
                ->open()
                ->orderBy('updated_at', 'desc')
                ->get();

            $tabsByNormalizedTable = [];
            foreach ($openShiftTabs as $openTab) {
                $norm = mb_strtolower(trim((string) $openTab->table_identifier));
                if ($norm !== '' && ! isset($tabsByNormalizedTable[$norm])) {
                    $tabsByNormalizedTable[$norm] = $openTab;
                }
            }

            $matchedTabIds = [];
            $barTableCards = collect($configuredTables)->map(function (string $label) use ($tabsByNormalizedTable, &$matchedTabIds): array {
                $norm = mb_strtolower(trim($label));
                $tab = $tabsByNormalizedTable[$norm] ?? null;
                if ($tab) {
                    $matchedTabIds[] = $tab->id;
                }

                $pendingOtCount = 0;
                if ($tab) {
                    $printedMap = is_array($tab->ot_printed_quantities) ? $tab->ot_printed_quantities : [];
                    foreach ($tab->cart_items ?? [] as $item) {
                        $key = ($item['tariff_id'] ?? $item['code'] ?? 'item') . '|' . ($item['serving_name'] ?? '');
                        $curr = (float) ($item['quantity'] ?? 1);
                        $prev = (float) ($printedMap[$key] ?? 0);
                        if ($curr > $prev) {
                            $pendingOtCount++;
                        }
                    }
                }

                return [
                    'label' => $label,
                    'tab' => $tab,
                    'items_count' => $tab ? count($tab->cart_items ?? []) : 0,
                    'pending_ot_items' => $pendingOtCount,
                ];
            });

            $otherBarTabs = $openShiftTabs->reject(fn (PosHeldTab $t): bool => in_array($t->id, $matchedTabIds, true))->values();
        }

        return view('livewire.counter-pos', [
            'counters' => $counters,
            'tariffs' => $tariffs,
            'quickPickTariffs' => $quickPickTariffs,
            'showQuickPickItems' => $showQuickPickItems,
            'heldTabs' => $heldTabs,
            'totalHeldTabsCount' => $totalHeldTabsCount,
            'isBarTableGridMode' => $isBarTableGridMode,
            'barTableCards' => $barTableCards,
            'otherBarTabs' => $otherBarTabs,
            'pettyCashAccounts' => $pettyCashAccounts,
            'maxHeldTabs' => (int) \App\Domain\Shared\Models\SystemSetting::get('pos_max_held_tabs', config('club.pos.max_held_tabs', 50)),
        ]);
    }
}
