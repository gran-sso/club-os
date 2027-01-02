<?php

namespace App\Livewire\Kitchen;

use App\Domain\Billing\Models\KotPrintJob;
use App\Domain\Billing\Models\PrinterStation;
use App\Domain\Billing\Services\KotPrintService;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class KitchenKotDisplay extends Component
{
    public string $stationFilter = 'kot'; // kot | bot | all
    public bool $autoBrowserPrint = false;
    public ?string $printingSlipText = null;
    public ?string $printingJobNumber = null;

    public function mount(): void
    {
        abort_unless(
            (bool) auth('web')->user()?->hasClubPermission('kitchen.kot_view'),
            403,
            'Access denied. Kitchen KOT monitor requires kitchen.kot_view permission.'
        );
    }

    public function getStationsProperty()
    {
        return PrinterStation::where('is_active', true)->orderBy('id')->get();
    }

    public function getActiveJobsProperty()
    {
        $query = KotPrintJob::with('station')
            ->whereIn('prep_status', ['pending', 'preparing'])
            ->whereDate('created_at', '>=', now()->subDay()->toDateString())
            ->orderBy('created_at');

        if ($this->stationFilter !== 'all') {
            $query->where('ticket_type', $this->stationFilter);
        }

        return $query->take(40)->get();
    }

    public function getRecentReadyJobsProperty()
    {
        $query = KotPrintJob::with('station')
            ->whereIn('prep_status', ['ready', 'served'])
            ->whereDate('created_at', '>=', now()->subDay()->toDateString())
            ->orderByDesc('updated_at');

        if ($this->stationFilter !== 'all') {
            $query->where('ticket_type', $this->stationFilter);
        }

        return $query->take(15)->get();
    }

    public function setPrepStatus(int $jobId, string $status): void
    {
        abort_unless((bool) auth('web')->user()?->hasClubPermission('kitchen.kot_view'), 403);
        $job = KotPrintJob::findOrFail($jobId);
        app(KotPrintService::class)->markPrepStatus($job, $status);
    }

    public function printJobFromBrowser(int $jobId): void
    {
        abort_unless((bool) auth('web')->user()?->hasClubPermission('kitchen.kot_view'), 403);
        $job = KotPrintJob::findOrFail($jobId);
        $this->printingSlipText = $job->rendered_text;
        $this->printingJobNumber = $job->job_number;

        if ($job->print_status !== 'printed') {
            app(KotPrintService::class)->acknowledgeJob($job->id, 'printed');
        }

        $this->dispatch('trigger-kot-browser-print');
    }

    public function pollAutoPrint(): void
    {
        if (! $this->autoBrowserPrint) {
            return;
        }

        $next = KotPrintJob::with('station')
            ->whereIn('print_status', ['queued', 'skipped'])
            ->where('ticket_type', $this->stationFilter === 'all' ? 'kot' : $this->stationFilter)
            ->orderBy('id')
            ->first();

        if ($next && $next->station?->connection_mode === PrinterStation::MODE_BROWSER_KIOSK) {
            $this->printJobFromBrowser($next->id);
        }
    }

    public function render()
    {
        if ($this->autoBrowserPrint) {
            $this->pollAutoPrint();
        }

        return view('livewire.kitchen.kitchen-kot-display');
    }
}
