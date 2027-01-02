<?php

namespace App\Domain\Integrations\Adapters;

use App\Domain\Billing\Models\Bill;
use App\Domain\Billing\Models\PaymentReceipt;
use App\Domain\Integrations\Contracts\ReceiptPrinterInterface;

class ThermalReceiptPrinter implements ReceiptPrinterInterface
{
    private const LINE_WIDTH = 48;

    private function centerLine(string $text, int $width = self::LINE_WIDTH): string
    {
        $trimmed = trim($text);
        $len = mb_strlen($trimmed, 'UTF-8');
        if ($len >= $width) {
            return $trimmed;
        }

        $leftPad = intdiv($width - $len, 2);

        return str_repeat(' ', $leftPad) . $trimmed;
    }

    private function formatRow(string $left, string $right, int $width = self::LINE_WIDTH): string
    {
        $rightLen = mb_strlen($right, 'UTF-8');
        $maxLeftLen = max(1, $width - $rightLen - 1);
        $leftClean = mb_strlen($left, 'UTF-8') > $maxLeftLen
            ? mb_strimwidth($left, 0, $maxLeftLen, '..', 'UTF-8')
            : $left;

        $padding = max(1, $width - mb_strlen($leftClean, 'UTF-8') - $rightLen);

        return $leftClean . str_repeat(' ', $padding) . $right;
    }

    private function formatCurrency(?string $amount, string $prefix = ''): string
    {
        if ($amount === null || $amount === '' || $amount === '—') {
            return '—';
        }

        if (str_starts_with($amount, '-')) {
            return '-₹' . substr($amount, 1);
        }

        return "{$prefix}₹{$amount}";
    }

    public function render80mmReceipt(?Bill $bill = null, ?PaymentReceipt $receipt = null): string
    {
        $clubName = config('club.name', config('app.name', 'Malabar Club'));
        $clubLocation = config('club.location', 'Vadakkencherry, Kerala');
        $headerClub = $this->centerLine($clubName);
        $headerLoc = $this->centerLine($clubLocation);
        $date = ($bill?->created_at ?? $receipt?->created_at ?? now())->timezone(config('club.timezone', 'Asia/Kolkata'));
        $dateStr = $date->format('d/m/Y h:i A');

        if (!$bill && $receipt) {
            $amount = number_format($receipt->amount_paise / 100.0, 2);
            $tender = $receipt->tender_type->label();
            $customerName = 'Member';
            if ($receipt->customer) {
                $customerName = method_exists($receipt->customer, 'person')
                    ? ($receipt->customer->person->full_name ?? ($receipt->customer->person->first_name . ' ' . $receipt->customer->person->last_name))
                    : ($receipt->customer->name ?? 'Member');
            }
            $amountRow = $this->formatRow('Amount Added:', "₹{$amount}");
            $footerThanks = $this->centerLine('Thank you for your visit!');

            return <<<TXT
================================================
{$headerClub}
{$headerLoc}
================================================
PREPAID WALLET RECHARGE RECEIPT
Receipt: {$receipt->receipt_number}
Date:    {$dateStr}
Customer: {$customerName}
Counter:  {$receipt->shift?->counter?->name}
------------------------------------------------
Description: Wallet Top-Up
Tender Type: {$tender}
{$amountRow}
------------------------------------------------
Status: Confirmed Server Ledger Posting
================================================
{$footerThanks}
================================================
TXT;
        }

        $linesText = "";
        if ($bill) {
            foreach ($bill->lines as $line) {
                $qty = (float) $line->quantity;
                $unit = $line->unit_price_paise / 100.0;
                $lineGrossPaise = (int) ($line->gross_amount_paise ?: round($qty * $line->unit_price_paise));
                $lineDiscountPaise = (int) ($line->discount_amount_paise ?? 0);
                $lineGrossDisplay = $lineGrossPaise / 100.0;

                $itemLabel = mb_strimwidth((string) $line->item_name, 0, 20, '..', 'UTF-8');
                $rightPart = sprintf("%2.0f x %6.2f = %7.2f", $qty, $unit, $lineGrossDisplay);
                $linesText .= $this->formatRow($itemLabel, $rightPart) . "\n";

                if ($lineDiscountPaise > 0 || (float) ($line->free_quantity ?? 0) > 0) {
                    $freeQty = (float) ($line->free_quantity ?? 0);
                    $offerLabel = $line->promotion_name
                        ? mb_strimwidth((string) $line->promotion_name, 0, 26, '..', 'UTF-8')
                        : ($freeQty > 0 ? sprintf("%.0f Free Offer", $freeQty) : 'Promo Discount');
                    $linesText .= $this->formatRow("  Offer: {$offerLabel}", sprintf("-%6.2f", $lineDiscountPaise / 100.0)) . "\n";
                }
            }
        }

        $gross = number_format(($bill?->gross_amount_paise ?? 0) / 100.0, 2);
        $discountPaise = (int) ($bill?->discount_amount_paise ?? 0);
        $discountLine = $discountPaise > 0
            ? $this->formatRow('Promo Discount:', '-₹' . number_format($discountPaise / 100.0, 2)) . "\n"
            : "";
        $tax = number_format(($bill?->tax_amount_paise ?? 0) / 100.0, 2);
        $net = number_format(($bill?->net_amount_paise ?? 0) / 100.0, 2);
        $tender = $receipt ? $receipt->tender_type->label() : 'Paid';

        $customerName = 'Guest';
        if ($bill && $bill->customer) {
            $customerName = method_exists($bill->customer, 'person')
                ? ($bill->customer->person->full_name ?? ($bill->customer->person->first_name . ' ' . $bill->customer->person->last_name))
                : ($bill->customer->name ?? 'Member');
        }

        $waiterLine = $bill?->waiter ? "Bearer:   {$bill->waiter->name} ({$bill->waiter->code})\n" : "";
        $tableLine = $bill?->table_number ? "Table:    {$bill->table_number}\n" : "";
        $guestLine = $bill?->accompanying_guest_name ? "Guest:    {$bill->accompanying_guest_name}\n" : "";
        $notesLine = $bill?->notes ? "Ref:      {$bill->notes}\n" : "";

        $tipPaise = (int) ($bill?->tip_amount_paise ?? 0);
        $tipLine = $tipPaise > 0
            ? $this->formatRow('Staff Tip (Gratuity):', '₹' . number_format($tipPaise / 100.0, 2)) . "\n"
            : "";
        $totalPaidPaise = ($bill?->paid_amount_paise ?? 0) ?: (($bill?->net_amount_paise ?? 0) + $tipPaise);
        $totalPaidDisplay = number_format($totalPaidPaise / 100.0, 2);

        $grossRow = $this->formatRow('Gross Total:', "₹{$gross}");
        $taxRow = $this->formatRow('GST / Tax:', "₹{$tax}");
        $netRow = $this->formatRow('Net Payable:', "₹{$net}");
        $totalPaidRow = $this->formatRow('Total Tendered:', "₹{$totalPaidDisplay}");
        $footerThanks = $this->centerLine('Thank you for visiting!');

        return <<<TXT
================================================
{$headerClub}
{$headerLoc}
================================================
Receipt: {$bill?->bill_number}
Date:    {$dateStr}
Customer: {$customerName}
Counter:  {$bill?->shift?->counter?->name}
{$waiterLine}{$tableLine}{$guestLine}{$notesLine}------------------------------------------------
Item                  Qty    Price    Total(INR)
------------------------------------------------
{$linesText}------------------------------------------------
{$grossRow}
{$discountLine}{$taxRow}
{$netRow}
{$tipLine}{$totalPaidRow}
Tender: {$tender}
Status: Confirmed Paid
================================================
{$footerThanks}
================================================
TXT;
    }

    public function renderA4Document(?Bill $bill = null, ?PaymentReceipt $receipt = null): string
    {
        return $this->render80mmReceipt($bill, $receipt);
    }

    public function render80mmTableCheck(
        array $cartItems,
        string $customerName,
        ?string $customerIdentifier = null,
        ?string $tableNumber = null,
        ?string $waiterName = null,
        ?string $counterName = null,
        int $grossPaise = 0,
        int $taxPaise = 0,
        int $netPaise = 0,
        int $discountPaise = 0,
        ?string $tabNumber = null,
        ?string $accompanyingGuestName = null
    ): string {
        $clubName = config('club.name', config('app.name', 'Malabar Club'));
        $clubLocation = config('club.location', 'Vadakkencherry, Kerala');
        $headerClub = $this->centerLine($clubName);
        $headerLoc = $this->centerLine($clubLocation);
        $date = now()->timezone(config('club.timezone', 'Asia/Kolkata'));
        $dateStr = $date->format('d/m/Y h:i A');

        $tableLine = $tableNumber ? "Table:    {$tableNumber}\n" : "Spot:     Bar / Counter\n";
        $waiterLine = $waiterName ? "Bearer:   {$waiterName}\n" : "";
        $guestLine = $accompanyingGuestName ? "Guest:    {$accompanyingGuestName}\n" : "";
        $tabLine = $tabNumber ? "Tab Ref:  {$tabNumber}\n" : "";
        $counterLine = $counterName ? "Counter:  {$counterName}\n" : "";

        $customerDisplay = $customerName;
        if ($customerIdentifier) {
            $customerDisplay .= " ({$customerIdentifier})";
        }

        $linesText = "";
        foreach ($cartItems as $item) {
            $name = (string) ($item['name'] ?? $item['item_name'] ?? 'Item');
            $qty = (float) ($item['quantity'] ?? 1);
            $unitPaise = (int) ($item['unit_price_paise'] ?? 0);
            $unitDisplay = $unitPaise / 100.0;
            $lineGross = ($qty * $unitPaise) / 100.0;

            $itemLabel = mb_strimwidth($name, 0, 20, '..', 'UTF-8');
            $rightPart = sprintf("%2.0f x %6.2f = %7.2f", $qty, $unitDisplay, $lineGross);
            $linesText .= $this->formatRow($itemLabel, $rightPart) . "\n";

            $lineDiscountPaise = (int) ($item['discount_paise'] ?? 0);
            if ($lineDiscountPaise > 0) {
                $promoLabel = !empty($item['promotion_name'])
                    ? mb_strimwidth((string) $item['promotion_name'], 0, 24, '..', 'UTF-8')
                    : 'Promo Discount';
                $linesText .= $this->formatRow("  Offer: {$promoLabel}", sprintf("-%6.2f", $lineDiscountPaise / 100.0)) . "\n";
            }
        }

        $gross = number_format($grossPaise / 100.0, 2);
        $tax = number_format($taxPaise / 100.0, 2);
        $net = number_format($netPaise / 100.0, 2);

        $discountLine = "";
        if ($discountPaise > 0) {
            $discountLine = $this->formatRow('Promo Discount:', '-₹' . number_format($discountPaise / 100.0, 2)) . "\n";
        }

        $grossRow = $this->formatRow('Gross Total:', "₹{$gross}");
        $taxRow = $this->formatRow('GST / Taxes:', "₹{$tax}");
        $netRow = $this->formatRow('TOTAL PAYABLE:', "₹{$net}");

        return <<<TXT
================================================
{$headerClub}
{$headerLoc}
================================================
            TABLE CHECK / PRE-BILL
           (Interim Bill for Table)
Date:    {$dateStr}
{$tabLine}{$tableLine}{$waiterLine}{$guestLine}Customer: {$customerDisplay}
{$counterLine}------------------------------------------------
Item                  Qty    Price    Total(INR)
------------------------------------------------
{$linesText}------------------------------------------------
{$grossRow}
{$discountLine}{$taxRow}
------------------------------------------------
{$netRow}
================================================
PAYMENT & GRATUITY INSTRUCTION:
[ ] Prepaid Wallet / Smartcard
[ ] Cash
[ ] UPI / QR Code (GPay / PhonePe)

Add Bearer Tip (Gratuity): ₹ ______________

Member Signature:          ________________
================================================
  Please return this check with card / payment
               to your bearer.
================================================
TXT;
    }

    public function render80mmOrderTicket(
        array $items,
        string $customerName,
        ?string $customerIdentifier = null,
        ?string $tableNumber = null,
        ?string $waiterName = null,
        ?string $counterName = null,
        int $roundNumber = 1,
        ?string $tabNumber = null,
        ?string $accompanyingGuestName = null,
        ?string $notes = null,
        ?string $ticketTitle = null
    ): string {
        $clubName = config('club.name', config('app.name', 'Malabar Club'));
        $headerClub = $this->centerLine($clubName);
        $baseTitle = $ticketTitle ?: 'ORDER TICKET (OT)';
        $roundTag = $roundNumber > 1 ? "{$baseTitle} - ROUND #{$roundNumber} ADD-ON" : "{$baseTitle} - ROUND #1";
        $otBanner = $this->centerLine($roundTag);

        $date = now()->timezone(config('club.timezone', 'Asia/Kolkata'));
        $dateStr = $date->format('d/m/Y h:i A');

        $tableLine = $tableNumber ? "Table:    {$tableNumber}\n" : "Spot:     Bar / Counter\n";
        $tabLine = $tabNumber ? "Tab Ref:  {$tabNumber}\n" : "";
        $waiterLine = $waiterName ? "Bearer:   {$waiterName}\n" : "";
        $guestLine = $accompanyingGuestName ? "Guest:    {$accompanyingGuestName}\n" : "";
        $counterLine = $counterName ? "Counter:  {$counterName}\n" : "";
        $notesLine = $notes ? "Notes:    {$notes}\n" : "";

        $customerDisplay = $customerName;
        if ($customerIdentifier) {
            $customerDisplay .= " ({$customerIdentifier})";
        }

        $linesText = "";
        foreach ($items as $item) {
            $name = (string) ($item['name'] ?? $item['item_name'] ?? 'Item');
            $serving = trim((string) ($item['serving_name'] ?? ''));
            $fullName = $serving !== '' ? "{$name} ({$serving})" : $name;
            $qty = (float) ($item['quantity'] ?? 1);
            $qtyFormatted = rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');

            $itemLabel = mb_strimwidth($fullName, 0, 38, '..', 'UTF-8');
            $linesText .= $this->formatRow($itemLabel, "x {$qtyFormatted}") . "\n";
        }

        $footerPin = $this->centerLine('PIN ON BAR / SERVICE DESK');

        return <<<TXT
================================================
{$headerClub}
{$otBanner}
================================================
Time:     {$dateStr}
{$tableLine}{$tabLine}{$waiterLine}{$guestLine}Member:   {$customerDisplay}
{$counterLine}{$notesLine}------------------------------------------------
Item                                         Qty
------------------------------------------------
{$linesText}------------------------------------------------
{$footerPin}
================================================
TXT;
    }

    public function render80mmShiftHandoverSlip(array $details): string
    {
        $clubName = config('club.name', config('app.name', 'Malabar Club'));
        $clubLocation = config('club.location', 'Vadakkencherry, Kerala');
        $headerClub = $this->centerLine($clubName);
        $headerLoc = $this->centerLine($clubLocation);
        $titleLine = $this->centerLine('SHIFT CLOSING & HANDOVER SUMMARY');

        $shiftNum = $details['shift_number'] ?? 'SFT-00000';
        $counterName = $details['counter_name'] ?? 'Counter Station';
        $cashierName = $details['cashier_name'] ?? 'Staff Cashier';
        $dateStr = $details['business_date'] ?? now()->format('d/m/Y');
        $timings = $details['timings'] ?? ($details['opened_at'] ?? '');
        $status = strtoupper($details['status_label'] ?? 'SESSION SUMMARY');

        $billsCount = (int) ($details['billed_turnover']['total_bills'] ?? 0);
        $netSales = $details['billed_turnover']['net_rupees'] ?? '0.00';
        $grossSales = $details['billed_turnover']['gross_rupees'] ?? '0.00';
        $taxSales = $details['billed_turnover']['tax_rupees'] ?? '0.00';

        $cashSales = $details['tender_breakdown']['cash_sales_rupees'] ?? '0.00';
        $digitalSales = $details['tender_breakdown']['digital_sales_rupees'] ?? '0.00';
        $prepaidSales = $details['tender_breakdown']['prepaid_sales_rupees'] ?? '0.00';

        $topupsCount = (int) ($details['wallet_topups']['total_count'] ?? 0);
        $topupsTotal = $details['wallet_topups']['total_rupees'] ?? '0.00';
        $cashTopups = $details['wallet_topups']['cash_topups_rupees'] ?? '0.00';
        $digitalTopups = $details['wallet_topups']['digital_topups_rupees'] ?? '0.00';

        $tipsTotal = $details['staff_tips']['total_tips_rupees'] ?? '0.00';

        $drawer = $details['drawer_reconciliation'] ?? [];
        $openingFloat = $drawer['opening_float_rupees'] ?? '0.00';
        $floatIn = $drawer['float_in_rupees'] ?? '0.00';
        $cashDrops = $drawer['cash_drops_rupees'] ?? '0.00';
        $pettyCashOut = $drawer['petty_cash_out_rupees'] ?? '0.00';
        $expectedCash = $drawer['expected_cash_rupees'] ?? '0.00';
        $countedCash = $drawer['counted_cash_rupees'] ?? '—';
        $discrepancy = $drawer['discrepancy_rupees'] ?? '0.00';
        $varianceStatus = strtoupper($drawer['discrepancy_status'] ?? 'BALANCED');
        $notesLine = !empty($drawer['notes']) ? "Remarks:  {$drawer['notes']}\n" : "";

        $pettyCashBlock = '';
        $expensesList = $details['expenses'] ?? collect();
        if (count($expensesList) > 0) {
            $pettyCashBlock .= "------------------------------------------------\n";
            $pettyCashBlock .= "PETTY-CASH EXPENSES PAID FROM TILL:\n";
            foreach ($expensesList as $exp) {
                $expAmt = number_format(($exp->amount_paise ?? 0) / 100, 2);
                $payeeShort = mb_strimwidth((string) $exp->payee, 0, 14, '..', 'UTF-8');
                $pettyCashBlock .= $this->formatRow("  {$exp->expense_number} ({$payeeShort})", "-₹{$expAmt}") . "\n";
            }
        }

        // Perfectly right-aligned 48-column rows
        $billedTurnoverRow = $this->formatRow("Billed Turnover ({$billsCount} Bills):", $this->formatCurrency($netSales));
        $grossSalesRow = $this->formatRow('  Gross Sales:', $this->formatCurrency($grossSales));
        $taxSalesRow = $this->formatRow('  Statutory GST:', $this->formatCurrency($taxSales));

        $cashSalesRow = $this->formatRow('  - Physical Cash Sales:', $this->formatCurrency($cashSales));
        $digitalSalesRow = $this->formatRow('  - Digital UPI / Card Sales:', $this->formatCurrency($digitalSales));
        $prepaidSalesRow = $this->formatRow('  - Prepaid Wallet Redemptions:', $this->formatCurrency($prepaidSales));

        $topupsTotalRow = $this->formatRow("Prepaid Wallet Top-Ups ({$topupsCount}):", $this->formatCurrency($topupsTotal));
        $cashTopupsRow = $this->formatRow('  - Cash Top-Ups:', $this->formatCurrency($cashTopups));
        $digitalTopupsRow = $this->formatRow('  - UPI / Digital Top-Ups:', $this->formatCurrency($digitalTopups));

        $tipsRow = $this->formatRow('Duty Staff Tips Collected:', $this->formatCurrency($tipsTotal));

        $openingFloatRow = $this->formatRow('Starting Cash Float:', $this->formatCurrency($openingFloat));
        $drawerCashSalesRow = $this->formatRow('(+) Cash Sales Collected:', $this->formatCurrency($cashSales, '+'));
        $drawerCashTopupsRow = $this->formatRow('(+) Cash Wallet Top-Ups:', $this->formatCurrency($cashTopups, '+'));
        $drawerFloatInRow = $this->formatRow('(+) Additional Float In:', $this->formatCurrency($floatIn, '+'));
        $drawerCashDropsRow = $this->formatRow('(-) Mid-Shift Cash Drops:', $this->formatCurrency($cashDrops, '-'));
        $drawerPettyCashRow = $this->formatRow('(-) Counter Petty-Cash Expenses:', $this->formatCurrency($pettyCashOut, '-'));

        $expectedCashRow = $this->formatRow('EXPECTED CASH IN TILL:', $this->formatCurrency($expectedCash));
        $countedCashRow = $this->formatRow('ACTUAL COUNTED CASH:', $this->formatCurrency($countedCash));
        $discrepancyRow = $this->formatRow('DRAWER VARIANCE:', $this->formatCurrency($discrepancy));

        $footerLine1 = $this->centerLine('Attach this slip to the physical cash pouch');
        $footerLine2 = $this->centerLine('for the club safe.');

        return <<<TXT
================================================
{$headerClub}
{$headerLoc}
================================================
{$titleLine}
Shift #:  {$shiftNum}
Counter:  {$counterName}
Cashier:  {$cashierName}
Date:     {$dateStr}
Timings:  {$timings}
Status:   {$status}
------------------------------------------------
COLLECTIONS & TURNOVER BREAKDOWN
{$billedTurnoverRow}
{$grossSalesRow}
{$taxSalesRow}

Billed Tender Breakdown:
{$cashSalesRow}
{$digitalSalesRow}
{$prepaidSalesRow}

{$topupsTotalRow}
{$cashTopupsRow}
{$digitalTopupsRow}

{$tipsRow}
------------------------------------------------
PHYSICAL CASH DRAWER RECONCILIATION
{$openingFloatRow}
{$drawerCashSalesRow}
{$drawerCashTopupsRow}
{$drawerFloatInRow}
{$drawerCashDropsRow}
{$drawerPettyCashRow}
------------------------------------------------
{$expectedCashRow}
{$countedCashRow}
{$discrepancyRow}
Result: {$varianceStatus}
{$notesLine}{$pettyCashBlock}------------------------------------------------
HANDOVER & VERIFICATION SIGNATURES

Outgoing Cashier:      _________________________

Relieving Staff / Mgr: _________________________
================================================
{$footerLine1}
{$footerLine2}
================================================
TXT;
    }

    public function getStatus(): array
    {
        return [
            'driver' => 'browser_thermal',
            'label' => 'Standard Thermal 80mm / Browser Print Bridge',
            'configured' => true,
            'is_production_ready' => true,
        ];
    }
}
