<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\KotPrintJob;
use App\Domain\Billing\Models\PrinterStation;
use App\Domain\Integrations\Contracts\ReceiptPrinterInterface;
use App\Domain\Shared\Models\SystemSetting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class KotPrintService
{
    public function __construct(
        protected ReceiptPrinterInterface $printer
    ) {}

    /**
     * Split incoming Order Ticket delta items by department into Kitchen KOT (`food`)
     * and Bar BOT (`bar` / other) print jobs with idempotency protection.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return Collection<int, KotPrintJob>
     */
    public function dispatchOrderTicketJobs(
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
        ?int $posHeldTabId = null,
        ?int $shiftId = null,
        ?int $waiterId = null,
        ?int $userId = null
    ): Collection {
        if (empty($items)) {
            return collect();
        }

        $kitchenItems = [];
        $barItems = [];

        foreach ($items as $item) {
            $dept = strtolower(trim((string) ($item['department_code'] ?? 'bar')));
            if ($dept === 'food') {
                $kitchenItems[] = $item;
            } else {
                $barItems[] = $item;
            }
        }

        $created = collect();

        if (! empty($kitchenItems)) {
            $station = $this->resolveStation('kot', 'food');
            if ($station && $station->is_active) {
                $created->push($this->createIdempotentJob(
                    ticketType: 'kot',
                    station: $station,
                    items: $kitchenItems,
                    customerName: $customerName,
                    customerIdentifier: $customerIdentifier,
                    tableNumber: $tableNumber,
                    waiterName: $waiterName,
                    counterName: $counterName,
                    roundNumber: $roundNumber,
                    tabNumber: $tabNumber,
                    accompanyingGuestName: $accompanyingGuestName,
                    notes: $notes,
                    posHeldTabId: $posHeldTabId,
                    shiftId: $shiftId,
                    waiterId: $waiterId,
                    userId: $userId
                ));
            }
        }

        if (! empty($barItems)) {
            $station = $this->resolveStation('bot', 'bar');
            if ($station && $station->is_active) {
                $created->push($this->createIdempotentJob(
                    ticketType: 'bot',
                    station: $station,
                    items: $barItems,
                    customerName: $customerName,
                    customerIdentifier: $customerIdentifier,
                    tableNumber: $tableNumber,
                    waiterName: $waiterName,
                    counterName: $counterName,
                    roundNumber: $roundNumber,
                    tabNumber: $tabNumber,
                    accompanyingGuestName: $accompanyingGuestName,
                    notes: $notes,
                    posHeldTabId: $posHeldTabId,
                    shiftId: $shiftId,
                    waiterId: $waiterId,
                    userId: $userId
                ));
            }
        }

        return $created;
    }

    /**
     * Queue a sample KOT/BOT print job to verify LAN IP:9100 or USB spooler connectivity.
     */
    public function sendTestPrint(PrinterStation $station, ?int $userId = null): KotPrintJob
    {
        $ticketType = $station->station_type === 'bot' ? 'bot' : 'kot';
        $testItems = [
            [
                'name' => $ticketType === 'kot' ? 'Club Malabar Biryani (TEST)' : 'Fresh Lime Soda (TEST)',
                'serving_name' => $ticketType === 'kot' ? 'Full Plate' : 'Tall Glass',
                'quantity' => 1,
                'department_code' => $ticketType === 'kot' ? 'food' : 'bar',
            ],
        ];

        return $this->createJobRecord(
            ticketType: $ticketType,
            station: $station,
            items: $testItems,
            customerName: 'Printer Test',
            customerIdentifier: 'TEST-PRINT',
            tableNumber: 'Test Station',
            waiterName: auth()->user()?->name ?? 'System Technician',
            counterName: $station->name,
            roundNumber: 1,
            tabNumber: 'TEST-' . now()->format('His'),
            accompanyingGuestName: null,
            notes: "Connection mode: {$station->connection_mode}",
            posHeldTabId: null,
            shiftId: null,
            waiterId: null,
            userId: $userId ?? auth()->id(),
            idempotencyKey: 'test_' . $station->id . '_' . now()->format('YmdHis') . '_' . Str::random(6)
        );
    }

    /**
     * Pull pending jobs for the Counter PC Local Print Relay (LAN IP:9100 / USB OS Spooler).
     */
    public function pullPendingJobsForRelay(int $limit = 20, ?string $stationCode = null): array
    {
        return DB::transaction(function () use ($limit, $stationCode) {
            $stationQuery = PrinterStation::where('is_active', true)
                ->whereIn('connection_mode', [PrinterStation::MODE_LAN_ESCPOS, PrinterStation::MODE_OS_SPOOLER]);

            if ($stationCode) {
                $stationQuery->where('code', $stationCode);
            }

            $stations = $stationQuery->get();
            foreach ($stations as $station) {
                $station->update(['last_heartbeat_at' => now()]);
            }

            $stationIds = $stations->pluck('id')->all();
            if (empty($stationIds)) {
                return ['jobs' => []];
            }

            $staleThreshold = now()->subSeconds(20);
            $jobs = KotPrintJob::with('station')
                ->whereIn('printer_station_id', $stationIds)
                ->where(function ($q) use ($staleThreshold) {
                    $q->where('print_status', 'queued')
                        ->orWhere(function ($q2) use ($staleThreshold) {
                            $q2->where('print_status', 'dispatched')
                                ->where('attempts', '<', 5)
                                ->where('dispatched_at', '<=', $staleThreshold);
                        });
                })
                ->orderBy('id')
                ->limit(max(1, min(50, $limit)))
                ->lockForUpdate()
                ->get();

            $payloadJobs = [];
            foreach ($jobs as $job) {
                $job->update([
                    'print_status' => 'dispatched',
                    'attempts' => (int) $job->attempts + 1,
                    'dispatched_at' => now(),
                ]);

                $station = $job->station;
                $payloadJobs[] = [
                    'job_id' => $job->id,
                    'job_number' => $job->job_number,
                    'ticket_type' => $job->ticket_type,
                    'station_code' => $station?->code,
                    'station_name' => $station?->name,
                    'connection_mode' => $station?->connection_mode,
                    'printer_ip' => $station?->printer_ip,
                    'printer_port' => (int) ($station?->printer_port ?? 9100),
                    'os_printer_name' => $station?->os_printer_name,
                    'copies' => max(1, (int) ($station?->copies ?? 1)),
                    'rendered_text' => $job->rendered_text,
                    'escpos_base64' => $job->escpos_base64,
                ];
            }

            return [
                'pulled_at' => now()->toIso8601String(),
                'jobs' => $payloadJobs,
            ];
        });
    }

    public function acknowledgeJob(int $jobId, string $status, ?string $errorMessage = null): KotPrintJob
    {
        return DB::transaction(function () use ($jobId, $status, $errorMessage) {
            /** @var KotPrintJob $job */
            $job = KotPrintJob::with('station')->where('id', $jobId)->lockForUpdate()->firstOrFail();

            if ($status === 'printed') {
                $job->update([
                    'print_status' => 'printed',
                    'printed_at' => now(),
                    'last_error' => null,
                ]);
                if ($job->station) {
                    $job->station->update(['last_heartbeat_at' => now(), 'last_error' => null]);
                }
            } else {
                $shouldRetryLater = ((int) $job->attempts) < 3;
                $job->update([
                    'print_status' => $shouldRetryLater ? 'queued' : 'failed',
                    'last_error' => $errorMessage ? mb_strimwidth($errorMessage, 0, 240, '...') : 'Printer error',
                ]);
                if ($job->station) {
                    $job->station->update([
                        'last_heartbeat_at' => now(),
                        'last_error' => $job->last_error,
                    ]);
                }
            }

            return $job->fresh();
        });
    }

    public function recordHeartbeat(?string $stationCode = null): array
    {
        $query = PrinterStation::where('is_active', true);
        if ($stationCode) {
            $query->where('code', $stationCode);
        }
        $count = $query->update(['last_heartbeat_at' => now()]);

        return ['ok' => true, 'updated_stations' => $count, 'timestamp' => now()->toIso8601String()];
    }

    public function markPrepStatus(KotPrintJob $job, string $prepStatus): KotPrintJob
    {
        $updates = ['prep_status' => $prepStatus];
        if (in_array($prepStatus, ['ready', 'served'], true) && $job->prepared_at === null) {
            $updates['prepared_at'] = now();
        }
        $job->update($updates);

        return $job->fresh();
    }

    public function verifyRelayToken(?string $token): bool
    {
        $expected = trim((string) (SystemSetting::get('print_relay_token') ?: config('club.printing.relay_token', '')));
        if ($expected === '' || $token === null || trim($token) === '') {
            return false;
        }

        return hash_equals($expected, trim($token));
    }

    public function getOrCreateRelayToken(): string
    {
        $existing = trim((string) (SystemSetting::get('print_relay_token') ?: ''));
        if ($existing !== '') {
            return $existing;
        }

        $generated = 'prn_' . Str::random(40);
        SystemSetting::set('print_relay_token', $generated, 'hardware', 'string');

        return $generated;
    }

    public function regenerateRelayToken(): string
    {
        $generated = 'prn_' . Str::random(40);
        SystemSetting::set('print_relay_token', $generated, 'hardware', 'string');

        return $generated;
    }

    protected function resolveStation(string $type, string $departmentCode): ?PrinterStation
    {
        $stations = PrinterStation::where('is_active', true)
            ->orderByRaw("CASE WHEN station_type = ? THEN 0 ELSE 1 END", [$type])
            ->get();

        foreach ($stations as $st) {
            $depts = is_array($st->department_codes) ? $st->department_codes : [];
            if (in_array($departmentCode, $depts, true)) {
                return $st;
            }
        }

        return $stations->firstWhere('station_type', $type);
    }

    protected function createIdempotentJob(
        string $ticketType,
        PrinterStation $station,
        array $items,
        string $customerName,
        ?string $customerIdentifier,
        ?string $tableNumber,
        ?string $waiterName,
        ?string $counterName,
        int $roundNumber,
        ?string $tabNumber,
        ?string $accompanyingGuestName,
        ?string $notes,
        ?int $posHeldTabId,
        ?int $shiftId,
        ?int $waiterId,
        ?int $userId
    ): KotPrintJob {
        $key = $posHeldTabId
            ? "tab:{$posHeldTabId}:round:{$roundNumber}:type:{$ticketType}:station:{$station->id}"
            : 'ot:' . $station->id . ':' . now()->format('YmdHis') . ':' . Str::random(8);

        $existing = KotPrintJob::where('idempotency_key', $key)->first();
        if ($existing) {
            return $existing;
        }

        return $this->createJobRecord(
            ticketType: $ticketType,
            station: $station,
            items: $items,
            customerName: $customerName,
            customerIdentifier: $customerIdentifier,
            tableNumber: $tableNumber,
            waiterName: $waiterName,
            counterName: $counterName,
            roundNumber: $roundNumber,
            tabNumber: $tabNumber,
            accompanyingGuestName: $accompanyingGuestName,
            notes: $notes,
            posHeldTabId: $posHeldTabId,
            shiftId: $shiftId,
            waiterId: $waiterId,
            userId: $userId,
            idempotencyKey: $key
        );
    }

    protected function createJobRecord(
        string $ticketType,
        PrinterStation $station,
        array $items,
        string $customerName,
        ?string $customerIdentifier,
        ?string $tableNumber,
        ?string $waiterName,
        ?string $counterName,
        int $roundNumber,
        ?string $tabNumber,
        ?string $accompanyingGuestName,
        ?string $notes,
        ?int $posHeldTabId,
        ?int $shiftId,
        ?int $waiterId,
        ?int $userId,
        string $idempotencyKey
    ): KotPrintJob {
        $prefix = $ticketType === 'kot' ? 'KOT' : 'BOT';
        $ym = now()->format('Ym');
        $seq = KotPrintJob::where('job_number', 'LIKE', "{$prefix}-{$ym}-%")->count() + 1;
        $jobNumber = sprintf('%s-%s-%05d', $prefix, $ym, $seq);

        $title = $ticketType === 'kot' ? 'KITCHEN ORDER TICKET (KOT)' : 'BAR ORDER TICKET (BOT)';
        $text = $this->printer->render80mmOrderTicket(
            items: $items,
            customerName: $customerName,
            customerIdentifier: $customerIdentifier,
            tableNumber: $tableNumber,
            waiterName: $waiterName,
            counterName: $counterName,
            roundNumber: $roundNumber,
            tabNumber: $tabNumber,
            accompanyingGuestName: $accompanyingGuestName,
            notes: $notes,
            ticketTitle: $title
        );

        $escposBase64 = $this->buildEscPosBase64($text, $title, $station);

        $initialPrintStatus = $station->usesRelayAgent() ? 'queued' : 'skipped';

        return KotPrintJob::create([
            'job_number' => $jobNumber,
            'ticket_type' => $ticketType,
            'printer_station_id' => $station->id,
            'pos_held_tab_id' => $posHeldTabId,
            'shift_id' => $shiftId,
            'waiter_id' => $waiterId,
            'round_number' => $roundNumber,
            'table_identifier' => $tableNumber,
            'customer_name' => $customerName,
            'customer_identifier' => $customerIdentifier,
            'waiter_name' => $waiterName,
            'counter_name' => $counterName,
            'notes' => $notes,
            'items' => $items,
            'rendered_text' => $text,
            'escpos_base64' => $escposBase64,
            'prep_status' => 'pending',
            'print_status' => $initialPrintStatus,
            'idempotency_key' => $idempotencyKey,
            'created_by_user_id' => $userId ?? auth()->id(),
        ]);
    }

    /**
     * Build standard raw ESC/POS bytes for 58mm/80mm thermal printers cleanly (init, bold banner, body, optional beep, cut).
     */
    protected function buildEscPosBase64(string $plainText, string $banner, PrinterStation $station): string
    {
        $esc = "\x1B";
        $gs = "\x1D";

        $buf = "{$esc}@"; // Initialize printer
        if ($station->beep_on_print) {
            $buf .= "{$esc}B\x02\x02"; // 2 short beeps on buzzer-equipped kitchen printers
        }
        $buf .= "{$esc}a\x01"; // Center align
        $buf .= "{$esc}E\x01"; // Bold ON
        $buf .= "{$gs}!\x11";  // Double height & width
        $buf .= $banner . "\n";
        $buf .= "{$gs}!\x00";  // Normal size
        $buf .= "{$esc}E\x00"; // Bold OFF
        $buf .= "{$esc}a\x00"; // Left align
        $buf .= str_replace("\r\n", "\n", $plainText) . "\n\n\n";
        if ($station->auto_cut) {
            $buf .= "{$gs}V\x42\x00"; // Partial paper cut
        }

        return base64_encode($buf);
    }
}
