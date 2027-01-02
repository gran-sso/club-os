<?php

namespace App\Filament\Pages;

use App\Domain\Billing\Models\PrinterStation;
use App\Domain\Billing\Services\KotPrintService;
use App\Domain\Integrations\Adapters\TallyPrimeHttpConnector;
use App\Domain\Shared\Models\AuditLog;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Shared\Services\AuditLogService;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

class SystemSettingsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|\UnitEnum|null $navigationGroup = 'System & Access Control';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'System Settings';

    protected static ?string $title = 'System & Clubhouse Settings';

    protected static ?string $slug = 'settings';

    protected string $view = 'filament.pages.system-settings';

    public string $activeTab = 'identity'; // 'identity', 'billing', 'facilities', 'tally', 'hardware', 'audit'

    // Tab 1: Club Identity & Invoicing
    public string $clubName = '';
    public string $clubTagline = '';
    public string $clubAddress = '';
    public string $clubPhone = '';
    public string $clubEmail = '';
    public string $clubGstin = '';
    public string $clubPan = '';
    public string $clubUpiId = '';
    public bool $printUpiQrOnReceipts = true;
    public string $receiptFooterNote = '';

    // Tab 2: Billing & Cashier Policies
    public float $defaultOpeningFloat = 2000.00;
    public float $minWalletRecharge = 500.00;
    public float $maxWalletRecharge = 50000.00;
    public float $lostCardFee = 150.00;
    public bool $allowSplitTender = true;
    public bool $allowZeroStockSales = false;
    public bool $posShowQuickItems = false;
    public string|int $posMaxHeldTabs = 50;

    // Tab 3: Front Desk & Facilities
    public string $checkInTime = '14:00';
    public string $checkOutTime = '12:00';
    public string $courtOpeningTime = '06:00';
    public string $courtClosingTime = '21:00';
    public int $courtAdvanceBookingDays = 7;
    public string $poolOpeningTime = '06:00';
    public string $poolClosingTime = '20:00';
    public float $guestBarEntryFee = 200.00;
    public float $guestBadmintonEntryFee = 100.00;
    public float $guestPoolEntryFee = 200.00;
    public float $guestGymEntryFee = 150.00;
    public int $financialYearStartMonth = 4;
    public string $subscriptionStartMode = 'purchase_date';
    public string $subscriptionEndMode = 'fixed_tenure';
    public string $membershipCycleMode = 'rolling';
    public int $hallMinAdvancePercent = 25;
    public float $hallDefaultTaxPercent = 18.0;

    // Tab 4: Tally Prime & Local Integrations
    public string $tallyDriver = 'simulator';
    public string $tallyHost = '127.0.0.1';
    public int $tallyPort = 9000;
    public string $tallyCompany = 'Malabar Club';
    public bool $tallyIncludeCostCentres = false;
    public bool $tallyAutoSync = false;
    public ?string $tallyTestResult = null;
    public ?string $tallyTestError = null;

    // Tab 5: Receipt Printing & Hardware
    public string $receiptPaperWidth = '80mm';
    public bool $autoPrintReceipt = false;
    public bool $printWalletBalanceOnReceipt = true;
    public bool $printGstBreakdownOnReceipt = true;
    public bool $enableTurnstileGate = false;
    public string $entranceAccessMode = 'reception';
    public string $guestPassVerificationMode = 'reception';
    public string $accessBridgeDriver = 'simulator';
    public int $accessBridgeMaxOfflineMinutes = 240;
    public int $facilityRescanCooldownSeconds = 15;
    public string $printRelayToken = '';
    public array $printerStations = [];

    // Tab 6: Audit Trail & Security
    public int $auditLogRetentionDays = 30;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return (bool) ($user && $user->hasClubPermission('settings.manage'));
    }

    private function sanitizeTallyHost(string $rawHost): string
    {
        $cleanHost = trim((string) preg_replace('#^https?://#i', '', trim($rawHost)), '/');
        if (str_contains($cleanHost, '/')) {
            $cleanHost = explode('/', $cleanHost, 2)[0];
        }
        if (! str_starts_with($cleanHost, '[') && substr_count($cleanHost, ':') === 1) {
            [$hostPart] = explode(':', $cleanHost, 2);
            if ($hostPart !== '') {
                $cleanHost = $hostPart;
            }
        }

        return $cleanHost !== '' ? $cleanHost : '127.0.0.1';
    }

    public function mount(): void
    {
        // Tab 1
        $this->clubName = (string) SystemSetting::get('club_name', 'Malabar Club, Vadakkencherry');
        $this->clubTagline = (string) SystemSetting::get('club_tagline', 'Members Club & Social Recreation Center');
        $this->clubAddress = (string) SystemSetting::get('club_address', 'Main Road, Vadakkencherry, Palakkad, Kerala - 678683');
        $this->clubPhone = (string) SystemSetting::get('club_phone', '+91 4922 255123');
        $this->clubEmail = (string) SystemSetting::get('club_email', 'office@malabarclub.com');
        $this->clubGstin = (string) SystemSetting::get('club_gstin', '32AABCM1234F1Z5');
        $this->clubPan = (string) SystemSetting::get('club_pan', 'AABCM1234F');
        $this->clubUpiId = (string) SystemSetting::get('club_upi_id', '');
        $this->printUpiQrOnReceipts = SystemSetting::getBool('print_upi_qr_on_receipts', true);
        $this->receiptFooterNote = (string) SystemSetting::get('receipt_footer_note', 'Thank you for visiting Malabar Club. Alcohol consumption is injurious to health.');

        // Tab 2
        $this->defaultOpeningFloat = (float) SystemSetting::get('default_opening_float', 2000.00);
        $this->minWalletRecharge = (float) SystemSetting::get('min_wallet_recharge', 500.00);
        $this->maxWalletRecharge = (float) SystemSetting::get('max_wallet_recharge', 50000.00);
        $this->lostCardFee = (float) SystemSetting::get('lost_card_fee', 150.00);
        $this->allowSplitTender = SystemSetting::getBool('allow_split_tender', true);
        $this->allowZeroStockSales = SystemSetting::getBool('allow_zero_stock_sales', false);
        $this->posShowQuickItems = SystemSetting::getBool('pos_show_quick_items', false);
        $this->posMaxHeldTabs = (int) SystemSetting::get('pos_max_held_tabs', config('club.pos.max_held_tabs', 50));

        // Tab 3
        $this->checkInTime = (string) SystemSetting::get('check_in_time', '14:00');
        $this->checkOutTime = (string) SystemSetting::get('check_out_time', '12:00');
        $this->courtOpeningTime = (string) SystemSetting::get('court_opening_time', '06:00');
        $this->courtClosingTime = (string) SystemSetting::get('court_closing_time', '21:00');
        $this->courtAdvanceBookingDays = (int) SystemSetting::get('court_advance_booking_days', 7);
        $this->poolOpeningTime = (string) SystemSetting::get('pool_opening_time', '06:00');
        $this->poolClosingTime = (string) SystemSetting::get('pool_closing_time', '20:00');
        $this->guestBarEntryFee = (float) SystemSetting::get('guest_bar_entry_fee', 200.00);
        $this->guestBadmintonEntryFee = (float) SystemSetting::get('guest_badminton_entry_fee', 100.00);
        $this->guestPoolEntryFee = (float) SystemSetting::get('guest_pool_entry_fee', 200.00);
        $this->guestGymEntryFee = (float) SystemSetting::get('guest_gym_entry_fee', 150.00);
        $this->financialYearStartMonth = (int) SystemSetting::get('financial_year_start_month', 4);
        $this->subscriptionStartMode = (string) SystemSetting::get('subscription_start_mode', 'purchase_date');
        $this->subscriptionEndMode = (string) SystemSetting::get('subscription_end_mode', 'fixed_tenure');
        $this->membershipCycleMode = (string) SystemSetting::get('membership_cycle_mode', 'rolling');
        $this->hallMinAdvancePercent = (int) SystemSetting::get('hall_min_advance_percent', 25);
        $this->hallDefaultTaxPercent = (float) SystemSetting::get('hall_default_tax_percent', 18.0);

        // Tab 4
        $this->tallyDriver = (string) SystemSetting::get('tally_driver', config('services.tally.driver', 'simulator'));
        $this->tallyHost = (string) SystemSetting::get('tally_host', config('services.tally.host', '127.0.0.1'));
        $this->tallyPort = (int) SystemSetting::get('tally_port', config('services.tally.port', 9000));
        $this->tallyCompany = (string) (SystemSetting::get('tally_company')
            ?: SystemSetting::get('tally_company_name', config('services.tally.company', 'Malabar Club')));
        $this->tallyIncludeCostCentres = SystemSetting::getBool('tally_include_cost_centres', (bool) config('services.tally.include_cost_centres', false));
        $this->tallyAutoSync = SystemSetting::getBool('tally_auto_sync', (bool) config('services.tally.auto_sync', false));

        // Tab 5
        $this->receiptPaperWidth = (string) SystemSetting::get('receipt_paper_width', '80mm');
        $this->autoPrintReceipt = SystemSetting::getBool('auto_print_receipt', false);
        $this->printWalletBalanceOnReceipt = SystemSetting::getBool('print_wallet_balance_on_receipt', true);
        $this->printGstBreakdownOnReceipt = SystemSetting::getBool('print_gst_breakdown_on_receipt', true);
        $this->enableTurnstileGate = SystemSetting::getBool('enable_turnstile_gate', false);
        $this->entranceAccessMode = (string) SystemSetting::get('entrance_access_mode', 'reception');
        $this->guestPassVerificationMode = (string) SystemSetting::get('guest_pass_verification_mode', 'reception');
        $this->accessBridgeDriver = (string) SystemSetting::get('access_bridge_driver', app()->environment('production') ? 'http_lan_bridge' : 'simulator');
        $this->accessBridgeMaxOfflineMinutes = (int) SystemSetting::get('access_bridge_max_offline_minutes', 240);
        $this->facilityRescanCooldownSeconds = (int) SystemSetting::get('facility_rescan_cooldown_seconds', 15);
        $this->loadPrinterStations();

        // Tab 6
        $this->auditLogRetentionDays = (int) SystemSetting::get('audit_log_retention_days', 30);
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['identity', 'billing', 'facilities', 'tally', 'hardware', 'audit'])) {
            $this->activeTab = $tab;
        }
    }

    public function saveSettings(): void
    {
        try {
            $this->validate([
                'clubName' => 'required|string|max:150',
                'clubAddress' => 'required|string|max:255',
                'clubGstin' => 'nullable|string|max:20',
                'clubPan' => 'nullable|string|max:15',
                'clubUpiId' => 'nullable|string|max:100',
                'defaultOpeningFloat' => 'required|numeric|min:0',
                'minWalletRecharge' => 'required|numeric|min:1',
                'maxWalletRecharge' => 'required|numeric|min:1000',
                'lostCardFee' => 'required|numeric|min:0',
                'posMaxHeldTabs' => 'required|integer|min:1|max:500',
                'financialYearStartMonth' => 'required|integer|min:1|max:12',
                'subscriptionStartMode' => 'required|in:purchase_date,fy_start',
                'subscriptionEndMode' => 'required|in:fixed_tenure,fy_end,tenure_capped_at_fy_end',
                'membershipCycleMode' => 'required|in:rolling,financial_year',
                'accessBridgeDriver' => 'required|in:simulator,http_lan_bridge',
                'accessBridgeMaxOfflineMinutes' => 'required|integer|min:1|max:1440',
                'facilityRescanCooldownSeconds' => 'required|integer|min:0|max:300',
                'tallyHost' => 'required|string',
                'tallyPort' => 'required|numeric|min:1|max:65535',
                'tallyCompany' => 'required|string',
                'tallyIncludeCostCentres' => 'boolean',
                'tallyAutoSync' => 'boolean',
                'auditLogRetentionDays' => 'required|integer|min:7|max:365',
            ]);
        } catch (ValidationException $e) {
            $firstErrorField = array_key_first($e->errors());
            $tabByField = [
                'clubName' => 'identity',
                'clubAddress' => 'identity',
                'clubGstin' => 'identity',
                'clubPan' => 'identity',
                'defaultOpeningFloat' => 'billing',
                'minWalletRecharge' => 'billing',
                'maxWalletRecharge' => 'billing',
                'lostCardFee' => 'billing',
                'posMaxHeldTabs' => 'billing',
                'tallyHost' => 'tally',
                'tallyPort' => 'tally',
                'tallyCompany' => 'tally',
                'auditLogRetentionDays' => 'audit',
            ];
            if ($firstErrorField && isset($tabByField[$firstErrorField])) {
                $this->activeTab = $tabByField[$firstErrorField];
            }

            Notification::make()
                ->title('Cannot Save Settings')
                ->body(implode(' ', $e->validator->errors()->all()))
                ->danger()
                ->send();

            throw $e;
        }

        // Save Tab 1
        SystemSetting::set('club_name', $this->clubName, 'identity');
        SystemSetting::set('club_tagline', $this->clubTagline, 'identity');
        SystemSetting::set('club_address', $this->clubAddress, 'identity');
        SystemSetting::set('club_phone', $this->clubPhone, 'identity');
        SystemSetting::set('club_email', $this->clubEmail, 'identity');
        SystemSetting::set('club_gstin', strtoupper(trim($this->clubGstin)), 'identity');
        SystemSetting::set('club_pan', strtoupper(trim($this->clubPan)), 'identity');
        SystemSetting::set('club_upi_id', trim($this->clubUpiId), 'identity');
        SystemSetting::set('print_upi_qr_on_receipts', $this->printUpiQrOnReceipts ? '1' : '0', 'identity');
        SystemSetting::set('receipt_footer_note', $this->receiptFooterNote, 'identity');

        // Save Tab 2
        SystemSetting::set('default_opening_float', $this->defaultOpeningFloat, 'billing');
        SystemSetting::set('min_wallet_recharge', $this->minWalletRecharge, 'billing');
        SystemSetting::set('max_wallet_recharge', $this->maxWalletRecharge, 'billing');
        SystemSetting::set('lost_card_fee', $this->lostCardFee, 'billing');
        SystemSetting::set('allow_split_tender', $this->allowSplitTender ? '1' : '0', 'billing');
        SystemSetting::set('allow_zero_stock_sales', $this->allowZeroStockSales ? '1' : '0', 'billing');
        SystemSetting::set('pos_show_quick_items', $this->posShowQuickItems ? '1' : '0', 'billing');
        SystemSetting::set('pos_max_held_tabs', (int) $this->posMaxHeldTabs, 'billing');

        // Save Tab 3
        SystemSetting::set('check_in_time', $this->checkInTime, 'facilities');
        SystemSetting::set('check_out_time', $this->checkOutTime, 'facilities');
        SystemSetting::set('court_opening_time', $this->courtOpeningTime, 'facilities');
        SystemSetting::set('court_closing_time', $this->courtClosingTime, 'facilities');
        SystemSetting::set('court_advance_booking_days', $this->courtAdvanceBookingDays, 'facilities');
        SystemSetting::set('pool_opening_time', $this->poolOpeningTime, 'facilities');
        SystemSetting::set('pool_closing_time', $this->poolClosingTime, 'facilities');
        SystemSetting::set('guest_bar_entry_fee', $this->guestBarEntryFee, 'facilities');
        SystemSetting::set('guest_badminton_entry_fee', $this->guestBadmintonEntryFee, 'facilities');
        SystemSetting::set('guest_pool_entry_fee', $this->guestPoolEntryFee, 'facilities');
        SystemSetting::set('guest_gym_entry_fee', $this->guestGymEntryFee, 'facilities');
        SystemSetting::set('financial_year_start_month', (int) $this->financialYearStartMonth, 'facilities');
        SystemSetting::set('subscription_start_mode', $this->subscriptionStartMode, 'facilities');
        SystemSetting::set('subscription_end_mode', $this->subscriptionEndMode, 'facilities');
        SystemSetting::set('membership_cycle_mode', $this->membershipCycleMode, 'facilities');
        SystemSetting::set('hall_min_advance_percent', max(1, min(100, (int) $this->hallMinAdvancePercent)), 'facilities');
        SystemSetting::set('hall_default_tax_percent', max(0, (float) $this->hallDefaultTaxPercent), 'facilities');

        $cleanHost = $this->sanitizeTallyHost($this->tallyHost);
        $this->tallyHost = $cleanHost;

        $cleanCompany = trim($this->tallyCompany) !== '' ? trim($this->tallyCompany) : 'Malabar Club';
        $this->tallyCompany = $cleanCompany;
        $port = (int) $this->tallyPort;

        // Save Tab 4
        SystemSetting::set('tally_driver', $this->tallyDriver, 'tally');
        SystemSetting::set('tally_host', $cleanHost, 'tally');
        SystemSetting::set('tally_port', $port, 'tally');
        SystemSetting::set('tally_url', "http://{$cleanHost}:{$port}", 'tally');
        SystemSetting::set('tally_company', $cleanCompany, 'tally');
        SystemSetting::set('tally_company_name', $cleanCompany, 'tally');
        SystemSetting::set('tally_include_cost_centres', $this->tallyIncludeCostCentres, 'tally');
        SystemSetting::set('tally_auto_sync', $this->tallyAutoSync, 'tally');

        // Save Tab 5
        SystemSetting::set('receipt_paper_width', $this->receiptPaperWidth, 'hardware');
        SystemSetting::set('auto_print_receipt', $this->autoPrintReceipt ? '1' : '0', 'hardware');
        SystemSetting::set('print_wallet_balance_on_receipt', $this->printWalletBalanceOnReceipt ? '1' : '0', 'hardware');
        SystemSetting::set('print_gst_breakdown_on_receipt', $this->printGstBreakdownOnReceipt ? '1' : '0', 'hardware');
        SystemSetting::set('enable_turnstile_gate', $this->enableTurnstileGate ? '1' : '0', 'hardware');
        SystemSetting::set('entrance_access_mode', $this->enableTurnstileGate ? 'automated_turnstile' : 'reception', 'hardware');
        SystemSetting::set('guest_pass_verification_mode', $this->guestPassVerificationMode, 'hardware');
        SystemSetting::set('access_bridge_driver', $this->accessBridgeDriver, 'hardware');
        SystemSetting::set('access_bridge_max_offline_minutes', (int) $this->accessBridgeMaxOfflineMinutes, 'hardware');
        SystemSetting::set('facility_rescan_cooldown_seconds', (int) $this->facilityRescanCooldownSeconds, 'hardware');
        $this->savePrinterStations();

        // Save Tab 6
        SystemSetting::set('audit_log_retention_days', (int) $this->auditLogRetentionDays, 'security');

        app(AuditLogService::class)->logSettingsChange(
            changedKeys: ['club_name', 'audit_log_retention_days', 'tally_company', 'min_wallet_recharge'],
            newValues: [
                'audit_log_retention_days' => $this->auditLogRetentionDays,
                'min_wallet_recharge' => $this->minWalletRecharge,
                'max_wallet_recharge' => $this->maxWalletRecharge,
            ]
        );

        Notification::make()
            ->title('Settings Saved Successfully')
            ->body('Club configuration updated. All billing, receipting, and front-desk modules will immediately reflect these parameters.')
            ->success()
            ->send();
    }

    public function pruneAuditLogsNow(): void
    {
        $count = app(AuditLogService::class)->pruneExpired((int) $this->auditLogRetentionDays);
        Notification::make()
            ->title('Audit Logs Pruned')
            ->body("Deleted {$count} log entries older than {$this->auditLogRetentionDays} days.")
            ->success()
            ->send();
    }

    public function loadPrinterStations(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('printer_stations')) {
            $this->printerStations = [];
            return;
        }

        $this->printRelayToken = app(KotPrintService::class)->getOrCreateRelayToken();
        $this->printerStations = PrinterStation::orderBy('id')->get()->map(fn (PrinterStation $s) => [
            'id' => $s->id,
            'code' => $s->code,
            'name' => $s->name,
            'station_type' => $s->station_type,
            'connection_mode' => $s->connection_mode,
            'printer_ip' => $s->printer_ip ?? '192.168.1.50',
            'printer_port' => (int) ($s->printer_port ?? 9100),
            'os_printer_name' => $s->os_printer_name ?? '',
            'copies' => (int) ($s->copies ?? 1),
            'beep_on_print' => (bool) $s->beep_on_print,
            'auto_cut' => (bool) $s->auto_cut,
            'is_active' => (bool) $s->is_active,
            'is_online' => $s->isRelayOnline(),
            'last_heartbeat' => $s->last_heartbeat_at?->diffForHumans() ?? 'Never connected',
            'last_error' => $s->last_error,
        ])->all();
    }

    protected function savePrinterStations(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('printer_stations')) {
            return;
        }

        foreach ($this->printerStations as $row) {
            $station = PrinterStation::find($row['id'] ?? 0);
            if (! $station) {
                continue;
            }
            $station->update([
                'name' => trim((string) ($row['name'] ?? $station->name)),
                'connection_mode' => $row['connection_mode'] ?? PrinterStation::MODE_BROWSER_KIOSK,
                'printer_ip' => trim((string) ($row['printer_ip'] ?? '')) ?: null,
                'printer_port' => max(1, min(65535, (int) ($row['printer_port'] ?? 9100))),
                'os_printer_name' => trim((string) ($row['os_printer_name'] ?? '')) ?: null,
                'copies' => max(1, min(3, (int) ($row['copies'] ?? 1))),
                'beep_on_print' => (bool) ($row['beep_on_print'] ?? true),
                'auto_cut' => (bool) ($row['auto_cut'] ?? true),
                'is_active' => (bool) ($row['is_active'] ?? true),
            ]);
        }

        $this->loadPrinterStations();
    }

    public function sendPrinterTestPrint(int $stationId): void
    {
        $this->savePrinterStations();
        $station = PrinterStation::findOrFail($stationId);
        $job = app(KotPrintService::class)->sendTestPrint($station, auth()->id());

        Notification::make()
            ->title('Test Print Queued')
            ->body("Queued {$job->job_number} for {$station->name} ({$station->connection_mode}).")
            ->success()
            ->send();
    }

    public function regeneratePrintRelayToken(): void
    {
        $this->printRelayToken = app(KotPrintService::class)->regenerateRelayToken();
        Notification::make()
            ->title('Print Relay Token Regenerated')
            ->body('Update your Counter PC relay config with the new token.')
            ->warning()
            ->send();
    }

    public function testTallyConnection(): void
    {
        $this->tallyTestResult = null;
        $this->tallyTestError = null;

        $probe = TallyPrimeHttpConnector::testConnection(
            host: $this->sanitizeTallyHost($this->tallyHost),
            port: (int) $this->tallyPort,
            timeout: 3,
            companyName: trim($this->tallyCompany) !== '' ? trim($this->tallyCompany) : null
        );

        if ($probe['success']) {
            $this->tallyTestResult = $probe['message'];
            Notification::make()
                ->title('Tally Prime Connected')
                ->body($probe['message'])
                ->success()
                ->send();
        } else {
            $this->tallyTestError = $probe['message'];
            Notification::make()
                ->title('Tally Prime Connection Failed')
                ->body($probe['message'])
                ->danger()
                ->send();
        }
    }

    public function resetToDefaults(): void
    {
        $this->clubName = 'Malabar Club, Vadakkencherry';
        $this->clubTagline = 'Members Club & Social Recreation Center';
        $this->clubAddress = 'Main Road, Vadakkencherry, Palakkad, Kerala - 678683';
        $this->clubPhone = '+91 4922 255123';
        $this->clubEmail = 'office@malabarclub.com';
        $this->clubGstin = '32AABCM1234F1Z5';
        $this->clubPan = 'AABCM1234F';
        $this->receiptFooterNote = 'Thank you for visiting Malabar Club. Alcohol consumption is injurious to health.';

        $this->defaultOpeningFloat = 2000.00;
        $this->minWalletRecharge = 500.00;
        $this->maxWalletRecharge = 50000.00;
        $this->lostCardFee = 150.00;
        $this->allowSplitTender = true;
        $this->allowZeroStockSales = false;
        $this->posShowQuickItems = false;
        $this->posMaxHeldTabs = (int) config('club.pos.max_held_tabs', 50);

        $this->checkInTime = '14:00';
        $this->checkOutTime = '12:00';
        $this->courtOpeningTime = '06:00';
        $this->courtClosingTime = '21:00';
        $this->courtAdvanceBookingDays = 7;
        $this->poolOpeningTime = '06:00';
        $this->poolClosingTime = '20:00';
        $this->guestBarEntryFee = 200.00;
        $this->guestBadmintonEntryFee = 100.00;
        $this->guestPoolEntryFee = 200.00;
        $this->guestGymEntryFee = 150.00;
        $this->financialYearStartMonth = 4;
        $this->subscriptionStartMode = 'purchase_date';
        $this->subscriptionEndMode = 'fixed_tenure';
        $this->membershipCycleMode = 'rolling';

        $this->receiptPaperWidth = '80mm';
        $this->autoPrintReceipt = false;
        $this->printWalletBalanceOnReceipt = true;
        $this->printGstBreakdownOnReceipt = true;
        $this->enableTurnstileGate = false;
        $this->entranceAccessMode = 'reception';
        $this->guestPassVerificationMode = 'reception';
        $this->accessBridgeDriver = app()->environment('production') ? 'http_lan_bridge' : 'simulator';
        $this->accessBridgeMaxOfflineMinutes = 240;
        $this->facilityRescanCooldownSeconds = 15;

        $this->auditLogRetentionDays = 30;

        $this->saveSettings();
    }
}

