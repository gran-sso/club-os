<?php

namespace App\Domain\Billing\Services;

use App\Domain\Access\Models\Guest;
use App\Domain\Access\Services\GuestService;
use App\Domain\Billing\Models\Bill;
use App\Domain\Billing\Models\BillLine;
use App\Domain\Billing\Models\PaymentAllocation;
use App\Domain\Billing\Models\PaymentReceipt;
use App\Domain\Billing\Models\Promotion;
use App\Domain\Billing\Models\Refund;
use App\Domain\Billing\Models\Shift;
use App\Domain\Facility\Services\SubscriptionService;
use App\Domain\Finance\Services\JournalService;
use App\Domain\Integrations\Contracts\ReceiptPrinterInterface;
use App\Domain\Integrations\Models\OutboxMessage;
use App\Domain\Inventory\Services\InventoryService;
use App\Domain\Membership\Models\Dependent;
use App\Domain\Membership\Models\Member;
use App\Domain\Prepaid\Models\WalletAccount;
use App\Domain\Prepaid\Services\WalletService;
use App\Domain\Shared\Enums\BillStatus;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Exceptions\DuplicatePaymentException;
use App\Domain\Shared\Exceptions\InsufficientFundsException;
use App\Domain\Shared\Exceptions\ShiftNotOpenException;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Tariff\Models\Tariff;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class BillingService
{
    public function __construct(
        protected WalletService $walletService,
        protected JournalService $journalService,
        protected GuestService $guestService,
        protected ReceiptPrinterInterface $printer,
        protected ?InventoryService $inventoryService = null,
        protected ?PromotionService $promotionService = null
    ) {
        $this->inventoryService = $this->inventoryService ?? app(InventoryService::class);
        $this->promotionService = $this->promotionService ?? app(PromotionService::class);
    }

    /**
     * Create a draft sales bill.
     *
     * @param array{is_room_resident?: bool, is_guest_sale?: bool} $promotionContext
     */
    public function createDraftBill(
        ?Shift $shift,
        Model $customer,
        string $departmentCode,
        array $items,
        string $idempotencyKey,
        ?string $notes = null,
        ?int $userId = null,
        array $promotionContext = [],
        ?int $waiterId = null,
        ?string $tableNumber = null,
        ?string $accompanyingGuestName = null
    ): Bill {
        if ($shift !== null && !$shift->isOpen()) {
            throw new ShiftNotOpenException("Cannot create bills on a closed shift.");
        }

        return DB::transaction(function () use ($shift, $customer, $departmentCode, $items, $idempotencyKey, $notes, $userId, $promotionContext, $waiterId, $tableNumber, $accompanyingGuestName) {
            $payloadHash = hash('sha256', json_encode([
                'customer_type' => get_class($customer),
                'customer_id' => $customer->getKey(),
                'department_code' => $departmentCode,
                'items' => $items,
                'promotion_context' => $promotionContext,
                'waiter_id' => $waiterId,
                'table_number' => $tableNumber,
                'accompanying_guest_name' => $accompanyingGuestName,
            ]));

            $existingBill = Bill::where('idempotency_key', $idempotencyKey)->first();
            if ($existingBill) {
                if ($existingBill->idempotency_hash && $existingBill->idempotency_hash !== $payloadHash) {
                    throw new InvalidArgumentException("Idempotency key '{$idempotencyKey}' was already used with a different request payload.");
                }
                return $existingBill;
            }

            $yearMonth = now()->format('Ym');
            $count = Bill::where('bill_number', 'LIKE', "BILL-{$yearMonth}-%")->count() + 1;
            $billNumber = sprintf("BILL-%s-%05d", $yearMonth, $count);

            $businessDateStr = app(\App\Domain\Shared\Services\BusinessDateService::class)->getBusinessDate(now());
            $businessDate = \Carbon\Carbon::parse($businessDateStr);

            $evaluated = $this->promotionService->evaluateCart(
                lines: $items,
                customer: $customer,
                businessDate: $businessDate,
                context: $promotionContext
            );

            $lineItemsData = [];
            foreach ($evaluated['lines'] as $idx => $evalLine) {
                $originalItem = $items[$idx] ?? [];
                if (array_key_exists('expected_discount_paise', $originalItem)
                    && (int) $originalItem['expected_discount_paise'] > (int) $evalLine['discount_amount_paise']
                ) {
                    throw new InvalidArgumentException(
                        "Promotional discount on '{$evalLine['item_name']}' is no longer available or quota was exhausted. Please review the cart total."
                    );
                }

                $lineItemsData[] = [
                    'department_code' => $evalLine['department_code'] ?? $departmentCode,
                    'item_type' => $evalLine['item_type'] ?? 'service',
                    'item_id' => $evalLine['item_id'] ?? null,
                    'item_name' => $evalLine['item_name'],
                    'promotion_id' => $evalLine['promotion_id'] ?? null,
                    'promotion_name' => $evalLine['promotion_name'] ?? null,
                    'quantity' => $evalLine['quantity'],
                    'free_quantity' => $evalLine['free_quantity'] ?? 0,
                    'unit_price_paise' => $evalLine['unit_price_paise'],
                    'gross_amount_paise' => $evalLine['gross_amount_paise'],
                    'discount_amount_paise' => $evalLine['discount_amount_paise'],
                    'tax_percent' => $evalLine['tax_percent'],
                    'tax_amount_paise' => $evalLine['tax_amount_paise'],
                    'line_total_paise' => $evalLine['line_total_paise'],
                ];
            }

            $bill = Bill::create([
                'bill_number' => $billNumber,
                'shift_id' => $shift?->id,
                'customer_type' => get_class($customer),
                'customer_id' => $customer->getKey(),
                'waiter_id' => $waiterId,
                'table_number' => $tableNumber,
                'accompanying_guest_name' => $accompanyingGuestName,
                'department_code' => $departmentCode,
                'status' => BillStatus::DRAFT,
                'gross_amount_paise' => $evaluated['gross_paise'],
                'discount_amount_paise' => $evaluated['discount_paise'],
                'tax_amount_paise' => $evaluated['tax_paise'],
                'net_amount_paise' => $evaluated['net_paise'],
                'paid_amount_paise' => 0,
                'idempotency_key' => $idempotencyKey,
                'idempotency_hash' => $payloadHash,
                'notes' => $notes,
                'created_by_user_id' => $userId ?? auth()->id() ?? $shift?->user_id ?? \App\Models\User::orderBy('id')->value('id'),
            ]);

            foreach ($lineItemsData as $lineData) {
                $bill->lines()->create($lineData);
            }

            return $bill->fresh(['lines']);
        });
    }

    /**
     * Settle and fulfill a bill with confirmed payment tenders.
     * Enforces the non-negotiable no-credit policy: exact allocation required.
     *
     * @param array<array{tender_type: TenderType|string, amount_paise: int, reference?: string, wallet_account_id?: int}> $tenders
     */
    public function checkout(Bill $bill, array $tenders, ?int $userId = null, ?int $tipAmountPaise = null): array
    {
        return DB::transaction(function () use ($bill, $tenders, $userId, $tipAmountPaise) {
            // Check if already paid
            if ($bill->isPaid()) {
                $receipts = PaymentReceipt::where('bill_id', $bill->id)->get();
                return [
                    'bill' => $bill,
                    'receipts' => $receipts,
                    'receipt_text' => $this->printer->render80mmReceipt($bill, $receipts->first()),
                ];
            }

            if ($tipAmountPaise !== null) {
                $bill->tip_amount_paise = max(0, (int) $tipAmountPaise);
                $bill->save();
            }

            $tipPaise = (int) ($bill->tip_amount_paise ?? 0);
            $expectedPayablePaise = (int) $bill->net_amount_paise + $tipPaise;

            // Calculate total allocated tenders
            $totalTenderPaise = 0;
            foreach ($tenders as $tender) {
                $amount = (int) $tender['amount_paise'];
                if ($amount <= 0) {
                    throw new InvalidArgumentException("Tender amount must be greater than zero.");
                }
                $totalTenderPaise += $amount;
            }

            if ($totalTenderPaise !== $expectedPayablePaise) {
                throw new InvalidArgumentException(
                    sprintf("Tender total (₹%.2f) does not match bill payable amount (₹%.2f%s). No credit permitted.",
                    $totalTenderPaise / 100.0,
                    $expectedPayablePaise / 100.0,
                    $tipPaise > 0 ? sprintf(" including ₹%.2f staff tip", $tipPaise / 100.0) : "")
                );
            }

            $createdReceipts = [];
            $journalDebitLines = [];
            $customer = $bill->customer;

            foreach ($tenders as $tender) {
                $tenderType = $tender['tender_type'] instanceof TenderType 
                    ? $tender['tender_type'] 
                    : TenderType::from($tender['tender_type']);
                $amount = (int) $tender['amount_paise'];
                $walletTxId = null;

                if ($tenderType !== TenderType::PREPAID && $bill->shift_id === null) {
                    throw new ShiftNotOpenException("An open counter shift is required for {$tenderType->label()} collections.");
                }

                if ($tenderType === TenderType::PREPAID) {
                    // Resolve and validate wallet
                    $wallet = null;
                    if ($customer instanceof Member) {
                        $wallet = $customer->wallet;
                    } elseif ($customer instanceof Dependent) {
                        if (!$customer->can_spend_wallet) {
                            throw new UnauthorizedActionException("Dependent does not have authorized spending privileges on the member wallet.");
                        }
                        $wallet = $customer->member->wallet;
                    } elseif ($customer instanceof Guest && !empty($tender['wallet_account_id'])) {
                        $wallet = WalletAccount::find($tender['wallet_account_id']);
                    }

                    if (!$wallet) {
                        throw new InsufficientFundsException("No prepaid wallet account found for this customer.");
                    }

                    // Perform atomic debit with row-locking
                    $walletTx = $this->walletService->debit(
                        wallet: $wallet,
                        amountPaise: $amount,
                        referenceType: 'bill',
                        referenceId: $bill->id,
                        notes: "Payment for Bill {$bill->bill_number}",
                        userId: $userId
                    );
                    $walletTxId = $walletTx->id;

                    // Accounting: Debit Member Prepaid Advances Liability (2010)
                    $journalDebitLines[] = [
                        'account_code' => '2010',
                        'debit_paise' => $amount,
                        'narration' => "Prepaid redemption for {$bill->bill_number}",
                    ];
                } elseif ($tenderType === TenderType::CASH) {
                    // Accounting: Debit Cash in Till (1010)
                    $journalDebitLines[] = [
                        'account_code' => '1010',
                        'debit_paise' => $amount,
                        'narration' => "Cash collected for {$bill->bill_number}",
                    ];
                } elseif (in_array($tenderType, [TenderType::DIGITAL, TenderType::BANK_TRANSFER, TenderType::CHEQUE], true)) {
                    // Accounting: Debit Bank Clearing (1020)
                    $journalDebitLines[] = [
                        'account_code' => '1020',
                        'debit_paise' => $amount,
                        'narration' => "{$tenderType->label()} clearing for {$bill->bill_number}",
                    ];
                }

                $yearMonth = now()->format('Ym');
                $receiptCount = PaymentReceipt::where('receipt_number', 'LIKE', "RCP-{$yearMonth}-%")->count() + 1;
                $receiptNumber = sprintf("RCP-%s-%05d", $yearMonth, $receiptCount);

                $receipt = PaymentReceipt::create([
                    'receipt_number' => $receiptNumber,
                    'shift_id' => $bill->shift_id,
                    'bill_id' => $bill->id,
                    'wallet_transaction_id' => $walletTxId,
                    'customer_type' => get_class($customer),
                    'customer_id' => $customer->getKey(),
                    'tender_type' => $tenderType,
                    'amount_paise' => $amount,
                    'provider_name' => $tenderType === TenderType::DIGITAL ? 'upi' : 'cashier_manual',
                    'provider_reference' => $tender['reference'] ?? "RCP-{$receiptNumber}",
                    'provider_status' => 'confirmed',
                    'idempotency_key' => $bill->idempotency_key . '_' . $tenderType->value . '_' . uniqid(),
                    'confirmed_at' => now(),
                    'created_by_user_id' => $userId ?? auth()->id() ?? $bill->created_by_user_id ?? \App\Models\User::orderBy('id')->value('id'),
                ]);

                PaymentAllocation::create([
                    'payment_receipt_id' => $receipt->id,
                    'bill_id' => $bill->id,
                    'amount_paise' => $amount,
                ]);

                $createdReceipts[] = $receipt;
            }

            $billBusinessDateStr = $bill->business_date
                ? $bill->business_date->toDateString()
                : app(\App\Domain\Shared\Services\BusinessDateService::class)->getBusinessDate($bill->created_at ?? now());
            $billBusinessDate = \Carbon\Carbon::parse($billBusinessDateStr);

            // Atomically claim promotion quotas under row locks before journal/fulfilment
            foreach ($bill->lines as $line) {
                if ($line->promotion_id && (float) $line->free_quantity > 0) {
                    /** @var Promotion $promo */
                    $promo = Promotion::whereKey($line->promotion_id)->lockForUpdate()->firstOrFail();
                    if (!$promo->isEffectiveOn($billBusinessDate)) {
                        throw new InvalidArgumentException("Promotion '{$promo->name}' is no longer active for {$billBusinessDateStr}.");
                    }
                    $freeUnitsNeeded = (int) round((float) $line->free_quantity);
                    if (!$promo->hasAvailableQuota($freeUnitsNeeded)) {
                        throw new InvalidArgumentException("Promotion '{$promo->name}' has reached its maximum free-unit quota.");
                    }
                    $promo->increment('redeemed_free_units', $freeUnitsNeeded);
                }
            }

            // Post balanced journal entry:
            // Debits: Cash / Bank / Prepaid liability (already in $journalDebitLines)
            // Credits: Net Department Revenue (Gross - Discount) + GST (2030)
            $revenueAccountCode = match ($bill->department_code) {
                'bar' => '4020',
                'card_room' => '4010',
                'accommodation' => '4030',
                'sports' => '4040',
                'food' => \App\Domain\Finance\Models\Account::where('code', '4050')->exists() ? '4050' : '4010',
                default => '4010',
            };

            $netRevenuePaise = max(0, (int) $bill->gross_amount_paise - (int) $bill->discount_amount_paise);

            $journalLines = $journalDebitLines;
            if ($netRevenuePaise > 0) {
                $journalLines[] = [
                    'account_code' => $revenueAccountCode,
                    'credit_paise' => $netRevenuePaise,
                    'narration' => $bill->discount_amount_paise > 0
                        ? "Net sales revenue (after promo discount) for {$bill->bill_number}"
                        : "Sales revenue for {$bill->bill_number}",
                    'department_code' => $bill->department_code,
                ];
            }

            if ($bill->tax_amount_paise > 0) {
                $journalLines[] = [
                    'account_code' => '2030', // GST / Taxes Payable
                    'credit_paise' => $bill->tax_amount_paise,
                    'narration' => "GST collected on {$bill->bill_number}",
                ];
            }

            if ($tipPaise > 0) {
                $bearerName = $bill->waiter ? " (Bearer: {$bill->waiter->name})" : '';
                $journalLines[] = [
                    'account_code' => '2040', // Staff Tips & Gratuity Payable (liability)
                    'credit_paise' => $tipPaise,
                    'narration' => "Staff tip/gratuity collected on {$bill->bill_number}{$bearerName}",
                ];
            }

            $journal = $this->journalService->post(
                sourceType: 'bill',
                sourceId: $bill->id,
                description: "Sales settlement {$bill->bill_number}",
                lines: $journalLines,
                businessDate: $billBusinessDate,
                userId: $userId
            );

            // Update bill status
            $bill->update([
                'status' => BillStatus::PAID,
                'paid_amount_paise' => $expectedPayablePaise,
                'tip_amount_paise' => $tipPaise,
                'business_date' => $billBusinessDateStr,
            ]);

            // Issue inventory stock for any mapped bar/store items (skip if already deducted on walkout/room folio)
            foreach ($bill->lines as $line) {
                $alreadyIssued = \App\Domain\Inventory\Models\InventoryMovement::where('reference_type', 'bill_line')
                    ->where('reference_id', $line->id)
                    ->where('type', 'sale_issue')
                    ->exists();

                if (! $alreadyIssued) {
                    $this->inventoryService->issueStockForBillLine(
                        line: $line,
                        shiftId: $bill->shift_id,
                        userId: $userId
                    );
                }
            }

            // Activate any paid Guest Passes linked to this bill
            if ($customer instanceof Guest) {
                foreach ($bill->lines as $line) {
                    if (str_contains(strtolower($line->item_name), 'guest pass') || $line->department_code === 'card_room' || $line->department_code === 'bar') {
                        $this->guestService->activateGuestPass(
                            guest: $customer,
                            facilityCode: $bill->department_code === 'bar' ? 'bar' : 'bar_card_room',
                            billLineId: $line->id,
                            paidAmountPaise: $line->line_total_paise
                        );
                    }
                }
            }

            // Activate/extend any paid Sports Facility Subscriptions billed as Tariff lines
            $subscriptionService = app(SubscriptionService::class);
            foreach ($bill->lines as $line) {
                if ($line->item_type === 'tariff' && $line->department_code === 'sports' && $line->item_id) {
                    $tariff = Tariff::find($line->item_id);
                    if ($tariff && $subscriptionService->resolvePlanDetailsFromTariff($tariff) !== null) {
                        if (! ($customer instanceof Member)) {
                            throw new UnauthorizedActionException("Sports plan memberships ({$tariff->name}) can only be issued to active primary Club Members.");
                        }

                        $subscriptionService->activateFromPaidTariffLine(
                            member: $customer,
                            tariff: $tariff,
                            billLine: $line,
                            receipt: $createdReceipts[0] ?? null,
                            userId: $userId ?? auth()->id()
                        );
                    }
                }
            }

            // Record outbox message for external sync
            OutboxMessage::create([
                'event_type' => 'billing.bill.paid',
                'aggregate_type' => 'Bill',
                'aggregate_id' => $bill->id,
                'payload' => [
                    'bill_number' => $bill->bill_number,
                    'net_amount_paise' => $bill->net_amount_paise,
                    'department_code' => $bill->department_code,
                    'customer_id' => $bill->customer_id,
                ],
                'status' => 'pending',
                'idempotency_key' => "outbox_bill_{$bill->id}",
            ]);

            return [
                'bill' => $bill->fresh(['lines']),
                'receipts' => $createdReceipts,
                'journal' => $journal,
                'receipt_text' => $this->printer->render80mmReceipt($bill, $createdReceipts[0] ?? null),
            ];
        });
    }

    /**
     * Authorised refund of a paid bill.
     */
    public function refund(
        Bill $bill,
        int $amountPaise,
        string $reason,
        User $approver,
        ?string $idempotencyKey = null,
        bool $returnStock = false,
        ?bool $refundToWallet = null
    ): Refund {
        if (!$bill->isPaid()) {
            throw new InvalidArgumentException("Only fully paid bills can be refunded.");
        }

        if ($amountPaise <= 0) {
            throw new InvalidArgumentException("Refund amount must be greater than zero.");
        }

        // Cashier cannot approve refunds - requires manager or admin
        if (!$approver->hasClubPermission('refunds.approve')) {
            throw new UnauthorizedActionException("Only a Manager or Administrator can approve refunds.");
        }

        $idempotencyKey = $idempotencyKey ?: ('refund_' . $bill->id . '_' . (string) Str::uuid());

        return DB::transaction(function () use ($bill, $amountPaise, $reason, $approver, $idempotencyKey, $returnStock, $refundToWallet) {
            $existing = Refund::where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing;
            }

            $priorRefunds = (int) Refund::where('bill_id', $bill->id)->sum('amount_paise');
            if (($priorRefunds + $amountPaise) > $bill->paid_amount_paise) {
                throw new InvalidArgumentException("Refund amount exceeds net refundable balance.");
            }

            $primaryReceipt = PaymentReceipt::where('bill_id', $bill->id)->first();
            $tenderType = $primaryReceipt ? $primaryReceipt->tender_type : TenderType::CASH;

            if ($refundToWallet !== null) {
                if ($refundToWallet && $bill->customer instanceof Member) {
                    $tenderType = TenderType::PREPAID;
                } elseif (! $refundToWallet) {
                    $tenderType = TenderType::CASH;
                }
            }

            $yearMonth = now()->format('Ym');
            $count = Refund::where('refund_number', 'LIKE', "REF-{$yearMonth}-%")->count() + 1;
            $refundNumber = sprintf("REF-%s-%05d", $yearMonth, $count);

            $refund = Refund::create([
                'refund_number' => $refundNumber,
                'bill_id' => $bill->id,
                'payment_receipt_id' => $primaryReceipt?->id,
                'amount_paise' => $amountPaise,
                'tender_type' => $tenderType,
                'reason' => $reason,
                'approved_by_user_id' => $approver->id,
                'idempotency_key' => $idempotencyKey,
            ]);

            // If refunded to prepaid wallet, restore wallet balance atomically with lockForUpdate()
            if ($tenderType === TenderType::PREPAID && $bill->customer instanceof Member) {
                $wallet = $bill->customer->wallet;
                if ($wallet) {
                    /** @var WalletAccount $lockedWallet */
                    $lockedWallet = WalletAccount::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
                    $lockedWallet->balance_paise += $amountPaise;
                    $lockedWallet->version += 1;
                    $lockedWallet->save();

                    $lockedWallet->transactions()->create([
                        'type' => 'refund',
                        'amount_paise' => $amountPaise,
                        'balance_after_paise' => $lockedWallet->balance_paise,
                        'reference_type' => 'refund',
                        'reference_id' => $refund->id,
                        'notes' => "Refund for Bill {$bill->bill_number}: {$reason}",
                        'created_by_user_id' => $approver->id,
                    ]);
                }
            }

            $businessDateStr = app(\App\Domain\Shared\Services\BusinessDateService::class)->getBusinessDate(now());
            app(\App\Domain\Finance\Services\PeriodClosingService::class)->assertDateNotClosed($businessDateStr);

            // Post reversing journal entry matching original department revenue & tax split
            $revenueCode = match ($bill->department_code) {
                'bar' => '4020',
                'accommodation' => '4030',
                'sports' => '4040',
                'food' => \App\Domain\Finance\Models\Account::where('code', '4050')->exists() ? '4050' : '4010',
                default => '4010',
            };
            $assetOrLiabilityCode = match ($tenderType) {
                TenderType::PREPAID => '2010',
                TenderType::DIGITAL, TenderType::BANK_TRANSFER, TenderType::CHEQUE => '1020',
                default => '1010',
            };

            $taxReversalPaise = 0;
            if ((int) $bill->tax_amount_paise > 0 && (int) $bill->paid_amount_paise > 0) {
                $taxReversalPaise = min(
                    (int) $bill->tax_amount_paise,
                    (int) round(($amountPaise * (int) $bill->tax_amount_paise) / (int) $bill->paid_amount_paise)
                );
            }
            $revenueReversalPaise = max(0, $amountPaise - $taxReversalPaise);

            $journalLines = [];
            if ($revenueReversalPaise > 0) {
                $journalLines[] = [
                    'account_code' => $revenueCode,
                    'debit_paise' => $revenueReversalPaise,
                    'department_code' => $bill->department_code,
                    'narration' => "Sales reversal on {$bill->bill_number}",
                ];
            }
            if ($taxReversalPaise > 0) {
                $journalLines[] = [
                    'account_code' => '2030',
                    'debit_paise' => $taxReversalPaise,
                    'narration' => "GST reversal on {$bill->bill_number}",
                ];
            }
            $journalLines[] = [
                'account_code' => $assetOrLiabilityCode,
                'credit_paise' => $amountPaise,
                'narration' => "Refund disbursed via {$tenderType->label()}",
            ];

            $this->journalService->post(
                sourceType: 'refund',
                sourceId: $refund->id,
                description: "Refund {$refund->refund_number} for {$bill->bill_number}",
                lines: $journalLines,
                businessDate: \Carbon\Carbon::parse($businessDateStr),
                userId: $approver->id
            );

            if (($priorRefunds + $amountPaise) >= $bill->paid_amount_paise) {
                $bill->update(['status' => BillStatus::REFUNDED]);
            }

            // Handle physical stock restoration if unopened return; otherwise consumed liquor is not fabricated into stock
            foreach ($bill->lines as $line) {
                $this->inventoryService->handleRefundStock($line, $returnStock, $approver->id);

                if ($line->department_code === 'food') {
                    app(\App\Domain\Contractor\Services\ContractorSettlementService::class)->handlePostSettlementRefund(
                        foodLine: $line,
                        refundAmountPaise: $line->line_total_paise,
                        reason: $reason,
                        userId: $approver->id
                    );
                }
            }

            return $refund;
        });
    }

    /**
     * Record an unsettled walk-out bill for a customer who consumed items but left without paying.
     * Deducts inventory stock immediately to prevent cellar stock discrepancies.
     */
    public function recordUnsettledWalkout(
        Bill $bill,
        string $reason,
        ?int $userId = null,
        ?int $waiterId = null,
        ?string $tableNumber = null
    ): Bill {
        if ($bill->isPaid()) {
            throw new InvalidArgumentException("Cannot mark an already paid bill as unsettled.");
        }

        return DB::transaction(function () use ($bill, $reason, $userId, $waiterId, $tableNumber) {
            $updateData = [
                'status' => BillStatus::UNSETTLED,
                'unsettled_at' => now(),
                'unsettled_reason' => $reason,
            ];

            if ($waiterId !== null) {
                $updateData['waiter_id'] = $waiterId;
            }
            if ($tableNumber !== null) {
                $updateData['table_number'] = $tableNumber;
            }

            $bill->update($updateData);

            // Deduct inventory stock immediately so physical bar inventory matches cellar books
            foreach ($bill->lines as $line) {
                $this->inventoryService->issueStockForBillLine(
                    line: $line,
                    shiftId: $bill->shift_id,
                    userId: $userId
                );
            }

            return $bill->fresh(['lines', 'waiter', 'customer']);
        });
    }

    /**
     * Get all active outstanding unsettled bills for a customer.
     *
     * @return Collection<int, Bill>
     */
    public function getOutstandingUnsettledBills(Model $customer): Collection
    {
        return Bill::with(['lines', 'waiter'])
            ->where('customer_type', get_class($customer))
            ->where('customer_id', $customer->getKey())
            ->where('status', BillStatus::UNSETTLED)
            ->where(function ($q) {
                $q->whereNull('unsettled_reason')
                    ->orWhere('unsettled_reason', 'NOT LIKE', 'Room Folio%');
            })
            ->orderBy('created_at', 'asc')
            ->get();
    }
}
