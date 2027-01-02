<?php

namespace App\Domain\Facility\Services;

use App\Domain\Access\Models\Guest;
use App\Domain\Billing\Models\Bill;
use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Models\PaymentAllocation;
use App\Domain\Billing\Models\PaymentReceipt;
use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Services\ShiftService;
use App\Domain\Facility\Exceptions\FacilityNotReadyException;
use App\Domain\Facility\Exceptions\PaymentRequiredException;
use App\Domain\Facility\Exceptions\RoomUnavailableException;
use App\Domain\Facility\Models\FacilityMaintenanceBlock;
use App\Domain\Facility\Models\HousekeepingLog;
use App\Domain\Facility\Models\RoomFolioCharge;
use App\Domain\Facility\Models\RoomReservation;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\JournalHeader;
use App\Domain\Finance\Services\JournalService;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\Services\InventoryService;
use App\Domain\Membership\Models\AffiliatedMember;
use App\Domain\Membership\Models\Member;
use App\Domain\Prepaid\Exceptions\InsufficientFundsException;
use App\Domain\Prepaid\Services\WalletService;
use App\Domain\Shared\Enums\BillStatus;
use App\Domain\Shared\Enums\ShiftStatus;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Shared\Services\BusinessDateService;
use App\Domain\Tariff\Models\Facility;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class RoomReservationService
{
    /**
     * Reserve a room with half-open interval [check_in_date, check_out_date) protection.
     */
    public function createReservation(array $data, ?User $user = null): RoomReservation
    {
        return DB::transaction(function () use ($data, $user) {
            $facilityId = $data['facility_id'];
            $facility = Facility::where('id', $facilityId)->lockForUpdate()->firstOrFail();

            if ($facility->type !== 'room') {
                throw new InvalidArgumentException("Facility {$facility->code} is not an accommodation room.");
            }

            $checkIn = Carbon::parse($data['check_in_date'])->startOfDay();
            $checkOut = Carbon::parse($data['check_out_date'])->startOfDay();

            if ($checkOut->lte($checkIn)) {
                throw new InvalidArgumentException("Check-out date must be strictly after check-in date.");
            }

            $checkInStr = $checkIn->toDateString();
            $checkOutStr = $checkOut->toDateString();

            // 1. Check reservation overlap using half-open interval rule [A_start, A_end) and [B_start, B_end)
            $overlappingReservation = RoomReservation::where('facility_id', $facilityId)
                ->whereIn('status', ['reserved', 'checked_in'])
                ->where('check_in_date', '<', $checkOutStr)
                ->where('check_out_date', '>', $checkInStr)
                ->exists();

            if ($overlappingReservation) {
                throw new RoomUnavailableException("Room {$facility->name} is already reserved for the requested dates.");
            }

            // 2. Check maintenance blocks
            $overlappingMaintenance = FacilityMaintenanceBlock::where('facility_id', $facilityId)
                ->where('status', 'active')
                ->where('start_date', '<', $checkOutStr)
                ->where('end_date', '>', $checkInStr)
                ->exists();

            if ($overlappingMaintenance) {
                throw new RoomUnavailableException("Room {$facility->name} is under maintenance during the requested dates.");
            }

            $nights = $checkIn->diffInDays($checkOut);
            $affiliatedMemberId = ! empty($data['affiliated_member_id']) ? (int) $data['affiliated_member_id'] : null;

            if ($affiliatedMemberId) {
                $aff = AffiliatedMember::findOrFail($affiliatedMemberId);
                if (! $aff->is_verified || ($aff->valid_until !== null && $aff->valid_until->lt($checkIn))) {
                    throw new UnauthorizedActionException("Affiliated member #{$aff->home_membership_number} is not verified or has expired before check-in.");
                }
            }

            $tier = in_array($data['tariff_tier'] ?? '', [
                Facility::TIER_MEMBER,
                Facility::TIER_AFFILIATED_MEMBER,
                Facility::TIER_GUEST,
            ], true)
                ? $data['tariff_tier']
                : ($affiliatedMemberId
                    ? Facility::TIER_AFFILIATED_MEMBER
                    : (! empty($data['guest_id'])
                        ? Facility::TIER_GUEST
                        : ((! empty($data['sponsor_member_id']) || ($data['payer_type'] ?? null) === Member::class)
                            ? Facility::TIER_MEMBER
                            : Facility::TIER_GUEST)));

            $facility->loadMissing(['defaultTariff', 'affiliatedTariff', 'guestTariff']);
            $appliedTariff = $facility->resolveTariffForTier($tier);
            $ratePerNightPaise = array_key_exists('rate_per_night_paise', $data) && $data['rate_per_night_paise'] !== null
                ? (int) $data['rate_per_night_paise']
                : (int) ($appliedTariff?->rate_paise ?? 150000);
            $totalChargePaise = $ratePerNightPaise * $nights;
            $paidAmountPaise = (int) ($data['paid_amount_paise'] ?? 0);
            $securityDepositPaise = max(0, (int) ($data['security_deposit_paise'] ?? 0));

            return RoomReservation::create([
                'reservation_number' => 'RES-' . date('Ymd') . '-' . strtoupper(Str::random(6)),
                'facility_id' => $facilityId,
                'guest_id' => $data['guest_id'] ?? null,
                'sponsor_member_id' => $data['sponsor_member_id'] ?? null,
                'affiliated_member_id' => $affiliatedMemberId,
                'payer_type' => $data['payer_type'] ?? null,
                'payer_id' => $data['payer_id'] ?? null,
                'tariff_tier' => $tier,
                'applied_tariff_id' => $appliedTariff?->id,
                'check_in_date' => $checkInStr,
                'check_out_date' => $checkOutStr,
                'rate_per_night_paise' => $ratePerNightPaise,
                'total_charge_paise' => $totalChargePaise,
                'paid_amount_paise' => $paidAmountPaise,
                'security_deposit_paise' => $securityDepositPaise,
                'folio_charges_paise' => 0,
                'status' => 'reserved',
                'housekeeping_status' => $data['housekeeping_status'] ?? 'clean',
                'notes' => $data['notes'] ?? null,
                'created_by_user_id' => $user?->id,
            ]);
        });
    }

    /**
     * Record payment/deposit towards a reservation without touching the sponsor.
     */
    public function recordPayment(RoomReservation $reservation, int $amountPaise, ?User $user = null): RoomReservation
    {
        return DB::transaction(function () use ($reservation, $amountPaise) {
            $locked = RoomReservation::where('id', $reservation->id)->lockForUpdate()->firstOrFail();
            $locked->paid_amount_paise += $amountPaise;
            $locked->save();

            return $locked;
        });
    }

    /**
     * Check in a guest/member to the room.
     * Enforces:
     * 1. Full accommodation payment required (no-credit invariant).
     * 2. Room is clean and ready.
     * 3. No active maintenance blocks today.
     */
    public function checkIn(RoomReservation $reservation, ?User $user = null): RoomReservation
    {
        return DB::transaction(function () use ($reservation) {
            $locked = RoomReservation::where('id', $reservation->id)->lockForUpdate()->firstOrFail();
            $facility = Facility::where('id', $locked->facility_id)->lockForUpdate()->firstOrFail();

            if (!$facility->is_active) {
                throw new FacilityNotReadyException("Cannot check in: room {$facility->name} is currently inactive.");
            }

            if (!$locked->isFullyPaid() && (int) ($locked->security_deposit_paise ?? 0) <= 0) {
                $unpaid = $locked->total_charge_paise - $locked->paid_amount_paise;
                throw new PaymentRequiredException("Cannot check in: reservation requires full payment of accommodation charge or an upfront room security deposit (unpaid: {$unpaid} paise).");
            }

            $occupiedByOther = RoomReservation::where('facility_id', $locked->facility_id)
                ->where('id', '!=', $locked->id)
                ->where('status', 'checked_in')
                ->lockForUpdate()
                ->exists();

            if ($occupiedByOther) {
                throw new FacilityNotReadyException("Cannot check in: room is still occupied until current guest checks out.");
            }

            if ($locked->housekeeping_status !== 'clean' || ($facility->housekeeping_status ?? 'clean') !== 'clean') {
                $state = $locked->housekeeping_status !== 'clean'
                    ? $locked->housekeeping_status
                    : $facility->housekeeping_status;

                throw new FacilityNotReadyException("Cannot check in: room is not clean (current status: {$state}).");
            }

            $latestCheckedOut = RoomReservation::where('facility_id', $locked->facility_id)
                ->where('id', '!=', $locked->id)
                ->where('status', 'checked_out')
                ->orderByDesc('checked_out_at')
                ->orderByDesc('id')
                ->first();

            if ($latestCheckedOut && $latestCheckedOut->housekeeping_status === 'dirty') {
                throw new FacilityNotReadyException("Cannot check in: room requires housekeeping cleanup after previous check-out.");
            }

            $inMaintenance = FacilityMaintenanceBlock::where('facility_id', $locked->facility_id)
                ->where('status', 'active')
                ->where('start_date', '<=', now()->toDateString())
                ->where('end_date', '>', now()->toDateString())
                ->exists();

            if ($inMaintenance) {
                throw new FacilityNotReadyException("Cannot check in: room is currently blocked for maintenance.");
            }

            $locked->update([
                'status' => 'checked_in',
                'checked_in_at' => now(),
            ]);

            app(\App\Domain\Shared\Services\AuditLogService::class)->log(
                category: 'facilities',
                action: 'room.checked_in',
                description: "Checked in guest/member into {$facility->name} (Reservation #{$locked->id})",
                auditable: $locked
            );

            return $locked;
        });
    }

    /**
     * Collect an upfront Room Security Deposit / Advance and record a ledger liability entry (2010).
     */
    public function collectSecurityDeposit(
        RoomReservation $reservation,
        int $amountPaise,
        string $paymentMode = 'cash',
        ?User $user = null
    ): RoomReservation {
        if ($amountPaise <= 0) {
            throw new InvalidArgumentException('Security deposit amount must be greater than zero.');
        }

        return DB::transaction(function () use ($reservation, $amountPaise, $paymentMode, $user) {
            $locked = RoomReservation::where('id', $reservation->id)->lockForUpdate()->firstOrFail();
            $actor = $user ?? auth()->user() ?? User::first();
            $shift = $this->resolveFrontDeskShift($actor);

            $tenderType = match ($paymentMode) {
                'upi', 'digital' => TenderType::DIGITAL,
                'wallet', 'prepaid' => TenderType::PREPAID,
                default => TenderType::CASH,
            };

            $customer = $this->resolvePayerCustomer($locked, $tenderType);
            $walletTxId = null;

            if ($tenderType === TenderType::PREPAID) {
                $wallet = $customer instanceof Member ? $customer->wallet : null;
                if (! $wallet || $wallet->balance_paise < $amountPaise) {
                    throw new InsufficientFundsException('Insufficient member prepaid wallet balance for room security deposit.');
                }
                $walletTx = app(WalletService::class)->debit(
                    wallet: $wallet,
                    amountPaise: $amountPaise,
                    referenceType: 'room_deposit',
                    referenceId: $locked->id,
                    notes: "Room Security Deposit for {$locked->reservation_number}",
                    userId: $actor?->id
                );
                $walletTxId = $walletTx->id;
            } else {
                $yearMonth = now()->format('Ym');
                $seq = PaymentReceipt::where('receipt_number', 'LIKE', "RCP-{$yearMonth}-%")->count() + 1;
                $receiptNum = sprintf('RCP-%s-%05d', $yearMonth, $seq);
                PaymentReceipt::create([
                    'receipt_number' => $receiptNum,
                    'shift_id' => $shift?->id,
                    'bill_id' => null,
                    'wallet_transaction_id' => $walletTxId,
                    'customer_type' => get_class($customer),
                    'customer_id' => $customer->getKey(),
                    'tender_type' => $tenderType,
                    'amount_paise' => $amountPaise,
                    'provider_name' => $tenderType === TenderType::DIGITAL ? 'upi' : 'cashier_manual',
                    'provider_reference' => "DEP-{$locked->reservation_number}-{$receiptNum}",
                    'provider_status' => 'confirmed',
                    'idempotency_key' => 'room_dep_' . $locked->id . '_' . uniqid(),
                    'confirmed_at' => now(),
                    'created_by_user_id' => $actor?->id ?? User::orderBy('id')->value('id'),
                ]);

                $debitAcct = $tenderType === TenderType::DIGITAL ? '1020' : '1010';
                app(JournalService::class)->post(
                    sourceType: 'room_deposit',
                    sourceId: $locked->id,
                    description: "Room Security Deposit collected for {$locked->reservation_number}",
                    lines: [
                        ['account_code' => $debitAcct, 'debit_paise' => $amountPaise, 'narration' => "Security deposit received ({$tenderType->label()})"],
                        ['account_code' => '2010', 'credit_paise' => $amountPaise, 'narration' => "Room advance / deposit liability ({$locked->reservation_number})"],
                    ],
                    businessDate: Carbon::parse(app(BusinessDateService::class)->getBusinessDate()),
                    userId: $actor?->id
                );
            }

            $locked->security_deposit_paise = (int) ($locked->security_deposit_paise ?? 0) + $amountPaise;
            $locked->save();

            app(\App\Domain\Shared\Services\AuditLogService::class)->log(
                category: 'facilities',
                action: 'room.security_deposit_collected',
                description: "Collected security deposit of ₹" . number_format($amountPaise / 100, 2) . " for {$locked->reservation_number}",
                auditable: $locked
            );

            return $locked->fresh();
        });
    }

    /**
     * Post an active POS Bill onto a checked-in Room's Folio (deferred to Checkout).
     * Requires a mandatory upfront Room Security Deposit and deducts stock immediately.
     */
    public function postRoomFolioCharge(
        RoomReservation $reservation,
        Bill $bill,
        ?string $description = null,
        ?User $actor = null
    ): RoomFolioCharge {
        return DB::transaction(function () use ($reservation, $bill, $description, $actor) {
            $lockedRes = RoomReservation::with(['facility', 'guest', 'sponsorMember'])
                ->where('id', $reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRes->status !== 'checked_in') {
                throw new FacilityNotReadyException("Cannot charge to Room Folio: {$lockedRes->facility->name} is not currently checked in.");
            }

            if ((int) ($lockedRes->security_deposit_paise ?? 0) <= 0) {
                throw new PaymentRequiredException('Zero-Credit Policy: Charge to Room Folio requires a confirmed upfront Room Security Deposit recorded on check-in.');
            }

            $lockedBill = Bill::with('lines')->where('id', $bill->id)->lockForUpdate()->firstOrFail();
            if ($lockedBill->isPaid()) {
                throw new InvalidArgumentException("Bill {$lockedBill->bill_number} is already paid.");
            }

            $lockedBill->update([
                'status' => BillStatus::UNSETTLED,
                'unsettled_at' => now(),
                'unsettled_reason' => "Room Folio — {$lockedRes->facility->name} ({$lockedRes->reservation_number})",
            ]);

            $inventoryService = app(InventoryService::class);
            foreach ($lockedBill->lines as $line) {
                $alreadyIssued = InventoryMovement::where('reference_type', 'bill_line')
                    ->where('reference_id', $line->id)
                    ->where('type', 'sale_issue')
                    ->exists();
                if (! $alreadyIssued) {
                    $inventoryService->issueStockForBillLine($line, $lockedBill->shift_id, $actor?->id);
                }
            }

            $summaryDesc = $description ?: ($lockedBill->lines->map(fn ($l) => (int) $l->quantity . 'x ' . $l->item_name)->implode(', ') ?: "POS Order {$lockedBill->bill_number}");

            $folioCharge = RoomFolioCharge::create([
                'room_reservation_id' => $lockedRes->id,
                'bill_id' => $lockedBill->id,
                'department_code' => $lockedBill->department_code,
                'description' => mb_strimwidth($summaryDesc, 0, 240, '...'),
                'amount_paise' => (int) $lockedBill->net_amount_paise,
                'status' => 'posted',
                'posted_by_user_id' => $actor?->id ?? auth()->id(),
            ]);

            $lockedRes->folio_charges_paise = (int) ($lockedRes->folio_charges_paise ?? 0) + (int) $lockedBill->net_amount_paise;
            $lockedRes->save();

            app(\App\Domain\Shared\Services\AuditLogService::class)->log(
                category: 'facilities',
                action: 'room.folio_charged',
                description: "Posted Bill {$lockedBill->bill_number} (₹" . number_format($lockedBill->net_amount_paise / 100, 2) . ") to {$lockedRes->facility->name} Folio",
                auditable: $lockedRes
            );

            return $folioCharge;
        });
    }

    /**
     * Collect full remaining room + folio balance (even if exceeding upfront deposit) and check out the room.
     */
    public function collectCheckoutSettlement(
        RoomReservation $reservation,
        string $paymentMode = 'cash',
        ?int $collectedPaise = null,
        ?User $user = null
    ): RoomReservation {
        return DB::transaction(function () use ($reservation, $paymentMode, $collectedPaise, $user) {
            $locked = RoomReservation::with(['facility', 'folioCharges.bill', 'guest', 'sponsorMember.wallet', 'affiliatedMember'])
                ->where('id', $reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'checked_in') {
                throw new FacilityNotReadyException("Room {$locked->facility->name} is not currently checked in.");
            }

            $summary = $locked->getFolioSummary();
            $balanceDuePaise = $summary['balance_due_paise'];
            $refundablePaise = $summary['refundable_deposit_paise'];

            $payAmountPaise = $collectedPaise ?? $balanceDuePaise;
            if ($payAmountPaise < $balanceDuePaise) {
                throw new PaymentRequiredException(sprintf(
                    'Insufficient settlement at checkout (Balance due: ₹%.2f, Collected: ₹%.2f). Zero-Credit Policy requires full settlement before release.',
                    $balanceDuePaise / 100.0,
                    $payAmountPaise / 100.0
                ));
            }
            $payAmountPaise = $balanceDuePaise;

            $actor = $user ?? auth()->user() ?? User::first();
            $shift = $this->resolveFrontDeskShift($actor);
            $tenderType = match ($paymentMode) {
                'upi', 'digital' => TenderType::DIGITAL,
                'wallet', 'prepaid' => TenderType::PREPAID,
                default => TenderType::CASH,
            };

            $unpaidRoomRentPaise = max(0, (int) $locked->total_charge_paise - (int) $locked->paid_amount_paise);
            $postedCharges = $locked->folioCharges->where('status', 'posted');
            $unsettledFolioTotalPaise = (int) $postedCharges->sum('amount_paise');
            $totalGrossDueBeforeDeposit = $unpaidRoomRentPaise + $unsettledFolioTotalPaise;

            if ($totalGrossDueBeforeDeposit > 0) {
                $customer = $this->resolvePayerCustomer($locked, $tenderType);
                $walletTxId = null;

                if ($payAmountPaise > 0) {
                    if ($tenderType === TenderType::PREPAID) {
                        $wallet = $customer instanceof Member ? $customer->wallet : null;
                        if (! $wallet || $wallet->balance_paise < $payAmountPaise) {
                            throw new InsufficientFundsException('Insufficient prepaid wallet balance to settle room checkout balance.');
                        }
                        $walletTx = app(WalletService::class)->debit(
                            wallet: $wallet,
                            amountPaise: $payAmountPaise,
                            referenceType: 'room_checkout',
                            referenceId: $locked->id,
                            notes: "Room Checkout Balance Settlement for {$locked->reservation_number}",
                            userId: $actor?->id
                        );
                        $walletTxId = $walletTx->id;
                    }

                    $yearMonth = now()->format('Ym');
                    $seq = PaymentReceipt::where('receipt_number', 'LIKE', "RCP-{$yearMonth}-%")->count() + 1;
                    $receiptNum = sprintf('RCP-%s-%05d', $yearMonth, $seq);
                    $firstBillId = $postedCharges->first()?->bill_id;

                    $receipt = PaymentReceipt::create([
                        'receipt_number' => $receiptNum,
                        'shift_id' => $shift?->id,
                        'bill_id' => $firstBillId,
                        'wallet_transaction_id' => $walletTxId,
                        'customer_type' => get_class($customer),
                        'customer_id' => $customer->getKey(),
                        'tender_type' => $tenderType,
                        'amount_paise' => $payAmountPaise,
                        'provider_name' => $tenderType === TenderType::DIGITAL ? 'upi' : 'cashier_manual',
                        'provider_reference' => "CHK-{$locked->reservation_number}-{$receiptNum}",
                        'provider_status' => 'confirmed',
                        'idempotency_key' => 'room_chk_' . $locked->id . '_' . uniqid(),
                        'confirmed_at' => now(),
                        'created_by_user_id' => $actor?->id ?? User::orderBy('id')->value('id'),
                    ]);

                    if ($firstBillId) {
                        PaymentAllocation::create([
                            'payment_receipt_id' => $receipt->id,
                            'bill_id' => $firstBillId,
                            'amount_paise' => min($payAmountPaise, $unsettledFolioTotalPaise),
                        ]);
                    }
                }

                // Balanced double-entry Settlement Journal
                $journalLines = [];
                $depositUsed = max(0, $totalGrossDueBeforeDeposit - $payAmountPaise);
                if ($depositUsed > 0) {
                    $hasDepositLedger = JournalHeader::where('source_type', 'room_deposit')
                        ->where('source_id', $locked->id)
                        ->exists();
                    $journalLines[] = [
                        'account_code' => $hasDepositLedger ? '2010' : '1010',
                        'debit_paise' => $depositUsed,
                        'narration' => "Security deposit applied on {$locked->reservation_number}",
                    ];
                }

                if ($payAmountPaise > 0) {
                    $debitAcct = match ($tenderType) {
                        TenderType::PREPAID => '2010',
                        TenderType::DIGITAL => '1020',
                        default => '1010',
                    };
                    $journalLines[] = [
                        'account_code' => $debitAcct,
                        'debit_paise' => $payAmountPaise,
                        'narration' => "Checkout balance collected ({$tenderType->label()}) for {$locked->reservation_number}",
                    ];
                }

                if ($unpaidRoomRentPaise > 0) {
                    $journalLines[] = [
                        'account_code' => '4030',
                        'credit_paise' => $unpaidRoomRentPaise,
                        'narration' => "Room stay revenue for {$locked->reservation_number}",
                        'department_code' => 'accommodation',
                    ];
                }

                foreach ($postedCharges as $charge) {
                    if ($charge->bill) {
                        $bill = $charge->bill;
                        $revCode = match ($bill->department_code) {
                            'bar' => '4020',
                            'food' => Account::where('code', '4050')->exists() ? '4050' : '4010',
                            'accommodation' => '4030',
                            default => '4010',
                        };
                        $netRev = max(0, (int) $bill->gross_amount_paise - (int) $bill->discount_amount_paise);
                        if ($netRev > 0) {
                            $journalLines[] = [
                                'account_code' => $revCode,
                                'credit_paise' => $netRev,
                                'narration' => "Room Folio bill {$bill->bill_number}",
                                'department_code' => $bill->department_code,
                            ];
                        }
                        if ($bill->tax_amount_paise > 0) {
                            $journalLines[] = [
                                'account_code' => '2030',
                                'credit_paise' => (int) $bill->tax_amount_paise,
                                'narration' => "GST on Room Folio bill {$bill->bill_number}",
                            ];
                        }
                        $bill->update([
                            'status' => BillStatus::PAID,
                            'paid_amount_paise' => (int) $bill->net_amount_paise,
                        ]);
                    } else {
                        $journalLines[] = [
                            'account_code' => '4010',
                            'credit_paise' => (int) $charge->amount_paise,
                            'narration' => "Room Folio charge: {$charge->description}",
                            'department_code' => $charge->department_code ?: 'accommodation',
                        ];
                    }

                    $charge->update([
                        'status' => 'settled',
                        'settled_at' => now(),
                    ]);
                }

                if (! empty($journalLines)) {
                    app(JournalService::class)->post(
                        sourceType: 'room_checkout',
                        sourceId: $locked->id,
                        description: "Room Checkout Folio settlement {$locked->reservation_number}",
                        lines: $journalLines,
                        businessDate: Carbon::parse(app(BusinessDateService::class)->getBusinessDate()),
                        userId: $actor?->id
                    );
                }
            }

            if ($refundablePaise > 0) {
                $hasDepositLedger = JournalHeader::where('source_type', 'room_deposit')
                    ->where('source_id', $locked->id)
                    ->exists();
                if ($hasDepositLedger) {
                    app(JournalService::class)->post(
                        sourceType: 'room_deposit_refund',
                        sourceId: $locked->id,
                        description: "Unused security deposit refund on checkout {$locked->reservation_number}",
                        lines: [
                            ['account_code' => '2010', 'debit_paise' => $refundablePaise, 'narration' => "Refund unused deposit ({$locked->reservation_number})"],
                            ['account_code' => '1010', 'credit_paise' => $refundablePaise, 'narration' => "Cash refund at room checkout"],
                        ],
                        businessDate: Carbon::parse(app(BusinessDateService::class)->getBusinessDate()),
                        userId: $actor?->id
                    );
                }
            }

            $locked->paid_amount_paise = (int) $locked->paid_amount_paise + $payAmountPaise;
            $locked->save();

            return $this->checkOut($locked, $actor);
        });
    }

    /**
     * Check out from the room and mark it dirty for housekeeping.
     * Blocks check-out if unpaid room rent or Room Folio charges remain open.
     */
    public function checkOut(RoomReservation $reservation, ?User $user = null): RoomReservation
    {
        return DB::transaction(function () use ($reservation, $user) {
            $locked = RoomReservation::with('folioCharges')->where('id', $reservation->id)->lockForUpdate()->firstOrFail();
            $facility = Facility::where('id', $locked->facility_id)->lockForUpdate()->firstOrFail();

            $summary = $locked->getFolioSummary();
            if ($summary['balance_due_paise'] > 0) {
                throw new PaymentRequiredException(
                    'Cannot check out: Room Folio has an unpaid balance of ₹' . number_format($summary['balance_due_paise'] / 100, 2) . '. Please collect balance settlement at Checkout first.'
                );
            }

            $locked->update([
                'status' => 'checked_out',
                'checked_out_at' => now(),
                'housekeeping_status' => 'dirty',
            ]);

            $facility->update(['housekeeping_status' => 'dirty']);

            HousekeepingLog::create([
                'facility_id' => $facility->id,
                'room_reservation_id' => $locked->id,
                'action' => 'marked_dirty',
                'status_before' => 'clean',
                'status_after' => 'dirty',
                'notes' => "Guest checked out ({$locked->reservation_number}); room queued for housekeeping.",
                'performed_by_user_id' => $user?->id ?? auth()->id(),
                'performed_at' => now(),
            ]);

            app(\App\Domain\Shared\Services\AuditLogService::class)->log(
                category: 'facilities',
                action: 'room.checked_out',
                description: "Checked out guest/member from {$facility->name} (Reservation #{$locked->id}); room marked dirty",
                auditable: $locked
            );

            return $locked;
        });
    }

    /**
     * Mark a room clean & inspected with optional housekeeping checklist.
     */
    public function markCleanedWithChecklist(
        int $facilityId,
        array $checklist = [],
        ?string $notes = null,
        ?User $user = null
    ): HousekeepingLog {
        return DB::transaction(function () use ($facilityId, $checklist, $notes, $user) {
            $facility = Facility::where('id', $facilityId)->lockForUpdate()->firstOrFail();
            $before = (string) ($facility->housekeeping_status ?? 'dirty');
            $actorId = $user?->id ?? auth()->id();

            $this->updateRoomOperationalStatus($facility->id, 'clean', now()->toDateString(), null, null, $user);

            $facility->update([
                'last_cleaned_at' => now(),
                'last_cleaned_by_user_id' => $actorId,
            ]);

            $latestCheckedOut = RoomReservation::where('facility_id', $facility->id)
                ->whereIn('status', ['checked_out', 'reserved', 'checked_in'])
                ->orderByDesc('id')
                ->first();

            if ($latestCheckedOut) {
                $latestCheckedOut->update([
                    'last_cleaned_at' => now(),
                    'last_cleaned_by_user_id' => $actorId,
                ]);
            }

            $log = HousekeepingLog::create([
                'facility_id' => $facility->id,
                'room_reservation_id' => $latestCheckedOut?->id,
                'action' => 'cleaned',
                'status_before' => $before,
                'status_after' => 'clean',
                'checklist' => $checklist,
                'notes' => $notes,
                'performed_by_user_id' => $actorId,
                'performed_at' => now(),
            ]);

            app(\App\Domain\Shared\Services\AuditLogService::class)->log(
                category: 'facilities',
                action: 'room.housekeeping_cleaned',
                description: "Housekeeping cleaned & inspected {$facility->name}",
                auditable: $facility
            );

            return $log;
        });
    }

    protected function resolveFrontDeskShift(?User $actor): ?Shift
    {
        $shift = $actor
            ? Shift::where('user_id', $actor->id)->where('status', ShiftStatus::OPEN)->first()
            : null;
        $shift = $shift
            ?? Shift::where('status', ShiftStatus::OPEN)->whereHas('counter', fn ($q) => $q->where('code', 'COUNTER-1'))->first()
            ?? Shift::where('status', ShiftStatus::OPEN)->first();

        if (! $shift && $actor) {
            $counter = Counter::where('code', 'COUNTER-1')->first() ?? Counter::first();
            if ($counter) {
                $shift = app(ShiftService::class)->openShift(
                    counterId: $counter->id,
                    userId: $actor->id,
                    openingFloatPaise: 0,
                    notes: 'Front Desk Accommodation auto-shift'
                );
            }
        }

        return $shift;
    }

    protected function resolvePayerCustomer(RoomReservation $reservation, TenderType $tenderType): \Illuminate\Database\Eloquent\Model
    {
        $customer = null;
        if ($reservation->payer_type && $reservation->payer_id) {
            $customer = app($reservation->payer_type)->find($reservation->payer_id);
        }
        if (! $customer) {
            $customer = $reservation->guest ?? $reservation->affiliatedMember ?? $reservation->sponsorMember;
        }
        if ($tenderType === TenderType::PREPAID && ! ($customer instanceof Member)) {
            $customer = $reservation->sponsorMember;
        }
        if (! $customer) {
            $customer = Member::first() ?? Guest::first();
        }
        if (! $customer) {
            throw new InvalidArgumentException('No valid payer customer record linked to this room reservation.');
        }

        return $customer;
    }

    /**
     * Set housekeeping status (e.g. clean, dirty, maintenance).
     */
    public function setHousekeepingStatus(RoomReservation $reservation, string $status): RoomReservation
    {
        if (!in_array($status, ['clean', 'dirty', 'maintenance'])) {
            throw new InvalidArgumentException("Invalid housekeeping status: {$status}");
        }

        $reservation->update(['housekeeping_status' => $status]);

        return $reservation;
    }

    /**
     * Update physical room housekeeping / maintenance status cleanly across Facility,
     * RoomReservation, and FacilityMaintenanceBlock records inside a single transaction.
     */
    public function updateRoomOperationalStatus(
        int $facilityId,
        string $targetStatus,
        string $dateStr,
        ?string $maintenanceReason = null,
        ?string $maintenanceEndDate = null,
        ?User $user = null
    ): void {
        if (! in_array($targetStatus, ['clean', 'dirty', 'maintenance'], true)) {
            throw new InvalidArgumentException("Invalid room status: {$targetStatus}");
        }

        DB::transaction(function () use ($facilityId, $targetStatus, $dateStr, $maintenanceReason, $maintenanceEndDate, $user) {
            $facility = Facility::where('id', $facilityId)->lockForUpdate()->firstOrFail();
            if ($facility->type !== 'room') {
                throw new InvalidArgumentException("Facility {$facility->code} is not an accommodation room.");
            }

            $date = Carbon::parse($dateStr)->startOfDay();
            $dayStr = $date->toDateString();

            $activeReservations = RoomReservation::where('facility_id', $facility->id)
                ->whereIn('status', ['reserved', 'checked_in'])
                ->lockForUpdate()
                ->get();

            if ($targetStatus === 'maintenance') {
                if ($activeReservations->where('status', 'checked_in')->isNotEmpty()) {
                    throw new FacilityNotReadyException("Cannot place {$facility->name} under maintenance while a guest is currently checked in. Please check out the occupant first.");
                }

                $end = $maintenanceEndDate
                    ? Carbon::parse($maintenanceEndDate)->startOfDay()
                    : (clone $date)->addDay();

                if ($end->lte($date)) {
                    throw new InvalidArgumentException('Maintenance resume date must be strictly after the selected date.');
                }

                $endStr = $end->toDateString();
                $overlappingReservation = RoomReservation::where('facility_id', $facility->id)
                    ->where('status', 'reserved')
                    ->where('check_in_date', '<', $endStr)
                    ->where('check_out_date', '>', $dayStr)
                    ->lockForUpdate()
                    ->first();

                if ($overlappingReservation) {
                    throw new RoomUnavailableException(
                        "Cannot place {$facility->name} under maintenance from {$dayStr} to {$endStr}: overlapping reservation {$overlappingReservation->reservation_number} exists. Cancel or move the reservation first."
                    );
                }

                $reason = trim((string) ($maintenanceReason ?? ''));
                if ($reason === '') {
                    $reason = 'Scheduled maintenance / repair';
                }

                $existingBlock = FacilityMaintenanceBlock::where('facility_id', $facility->id)
                    ->where('status', 'active')
                    ->where('start_date', '<=', $dayStr)
                    ->where('end_date', '>', $dayStr)
                    ->lockForUpdate()
                    ->first();

                if ($existingBlock) {
                    $existingBlock->update([
                        'end_date' => $endStr,
                        'reason' => $reason,
                    ]);
                } else {
                    $this->createMaintenanceBlock($facility->id, $dayStr, $endStr, $reason, $user);
                }

                return;
            }

            // Leaving maintenance -> complete any active block covering the selected date
            FacilityMaintenanceBlock::where('facility_id', $facility->id)
                ->where('status', 'active')
                ->where('start_date', '<=', $dayStr)
                ->where('end_date', '>', $dayStr)
                ->update(['status' => 'completed']);

            if ($targetStatus === 'clean') {
                $facility->update(['housekeeping_status' => 'clean']);

                foreach ($activeReservations as $res) {
                    $this->setHousekeepingStatus($res, 'clean');
                }

                $dirtyCheckedOut = RoomReservation::where('facility_id', $facility->id)
                    ->where('status', 'checked_out')
                    ->whereIn('housekeeping_status', ['dirty', 'maintenance'])
                    ->get();

                foreach ($dirtyCheckedOut as $checkedOutRes) {
                    $this->setHousekeepingStatus($checkedOutRes, 'clean');
                }

                return;
            }

            // Target: 'dirty'
            $facility->update(['housekeeping_status' => 'dirty']);

            foreach ($activeReservations as $res) {
                if ($res->status === 'checked_in' || $res->check_in_date->toDateString() <= $dayStr) {
                    $this->setHousekeepingStatus($res, 'dirty');
                }
            }

            if ($activeReservations->where('status', 'checked_in')->isEmpty()) {
                $latestCheckedOut = RoomReservation::where('facility_id', $facility->id)
                    ->where('status', 'checked_out')
                    ->orderByDesc('checked_out_at')
                    ->orderByDesc('id')
                    ->first();

                if ($latestCheckedOut) {
                    $this->setHousekeepingStatus($latestCheckedOut, 'dirty');
                }
            }
        });
    }

    /**
     * Block a room for scheduled maintenance.
     */
    public function createMaintenanceBlock(int $facilityId, string $startDate, string $endDate, string $reason, ?User $user = null): FacilityMaintenanceBlock
    {
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();

        if ($end->lte($start)) {
            throw new InvalidArgumentException("End date must be strictly after start date.");
        }

        return FacilityMaintenanceBlock::create([
            'facility_id' => $facilityId,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'reason' => $reason,
            'status' => 'active',
            'created_by_user_id' => $user?->id,
        ]);
    }
}
