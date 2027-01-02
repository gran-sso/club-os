<div class="max-w-[1440px] mx-auto px-3 sm:px-5 py-4 space-y-4" wire:poll.4s>
    <!-- Header Bar -->
    <div class="bg-white rounded-2xl border border-slate-200 p-4 shadow-xs flex flex-wrap items-center justify-between gap-3 print:hidden">
        <div>
            <div class="flex items-center gap-2">
                <span class="px-2 py-0.5 rounded bg-orange-500 text-white text-[11px] font-black uppercase">Live KOT</span>
                <h1 class="text-lg font-extrabold text-slate-900">Kitchen &amp; Bar Order Ticket Monitor</h1>
            </div>
            <p class="text-xs text-slate-500 mt-0.5">Auto-refreshes every 4 seconds. Supports Chrome Silent Kiosk auto-print or Counter PC LAN/USB Print Relay.</p>
        </div>

        <div class="flex flex-wrap items-center gap-2 text-xs">
            @foreach (['kot' => '🍳 Kitchen KOT', 'bot' => '🍹 Bar BOT', 'all' => 'All Tickets'] as $fKey => $fLabel)
                <button type="button" wire:click="$set('stationFilter', @js($fKey))"
                    class="px-3 py-1.5 rounded-xl font-bold cursor-pointer {{ $stationFilter === $fKey ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200' }}">
                    {{ $fLabel }}
                </button>
            @endforeach

            <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-950 font-bold cursor-pointer">
                <input type="checkbox" wire:model.live="autoBrowserPrint" class="rounded border-amber-400 text-amber-600">
                <span>Chrome Kiosk Auto-Print</span>
            </label>
        </div>
    </div>

    <!-- Printer Relay Status Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5 print:hidden">
        @foreach ($this->stations as $station)
            @php $online = $station->isRelayOnline(); @endphp
            <div class="p-3 rounded-2xl bg-white border border-slate-200 flex items-center justify-between text-xs">
                <div>
                    <div class="font-extrabold text-slate-900">{{ $station->name }}</div>
                    <div class="text-[11px] text-slate-500">
                        @if ($station->connection_mode === 'lan_escpos')
                            LAN {{ $station->printer_ip }}:{{ $station->printer_port }}
                        @elseif ($station->connection_mode === 'os_spooler')
                            USB/OS Printer: {{ $station->os_printer_name }}
                        @else
                            Live Screen / Browser Kiosk
                        @endif
                    </div>
                    @if ($station->last_error)
                        <div class="text-[10px] text-rose-600 font-semibold mt-0.5">{{ $station->last_error }}</div>
                    @endif
                </div>
                <span class="px-2.5 py-1 rounded-full text-[10px] font-black uppercase {{ $online ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800' }}">
                    @if (! $station->usesRelayAgent())
                        SCREEN ACTIVE
                    @elseif ($online)
                        RELAY ONLINE
                    @else
                        RELAY OFFLINE
                    @endif
                </span>
            </div>
        @endforeach
    </div>

    <!-- Pending & Preparing Cards -->
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 print:hidden">
        @forelse ($this->activeJobs as $job)
            @php $isPreparing = $job->prep_status === 'preparing'; @endphp
            <div class="bg-white rounded-2xl border-2 {{ $isPreparing ? 'border-amber-400' : 'border-slate-900' }} p-4 shadow-xs flex flex-col justify-between gap-3">
                <div class="space-y-2">
                    <div class="flex items-start justify-between gap-2 border-b border-slate-100 pb-2">
                        <div>
                            <div class="flex items-center gap-1.5">
                                <span class="px-2 py-0.5 rounded text-[10px] font-black uppercase {{ $job->ticket_type === 'kot' ? 'bg-orange-100 text-orange-800' : 'bg-indigo-100 text-indigo-800' }}">
                                    {{ strtoupper($job->ticket_type) }} • Round #{{ $job->round_number }}
                                </span>
                                <span class="font-mono text-xs font-extrabold text-slate-900">{{ $job->job_number }}</span>
                            </div>
                            <div class="text-sm font-black text-slate-900 mt-1">
                                {{ $job->table_identifier ?: ($job->tab?->tab_number ?: 'Counter Order') }}
                            </div>
                            <div class="text-[11px] text-slate-500">
                                {{ $job->customer_name }} {{ $job->waiter_name ? "• Bearer: {$job->waiter_name}" : '' }}
                            </div>
                        </div>
                        <div class="text-right">
                            <div class="font-mono text-[11px] font-bold text-slate-700">{{ $job->created_at->format('h:i A') }}</div>
                            <div class="text-[10px] font-bold {{ $job->print_status === 'printed' ? 'text-emerald-600' : ($job->print_status === 'failed' ? 'text-rose-600' : 'text-amber-600') }}">
                                Print: {{ strtoupper($job->print_status) }}
                            </div>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        @foreach ($job->items ?? [] as $line)
                            <div class="flex items-center justify-between text-sm bg-slate-50 px-3 py-1.5 rounded-xl">
                                <span class="font-bold text-slate-900">
                                    {{ $line['name'] ?? 'Item' }}
                                    @if (! empty($line['serving_name']))
                                        <span class="text-xs font-normal text-slate-500">({{ $line['serving_name'] }})</span>
                                    @endif
                                </span>
                                <span class="font-mono font-black text-base text-slate-950">× {{ $line['quantity'] ?? 1 }}</span>
                            </div>
                        @endforeach
                    </div>

                    @if ($job->notes)
                        <div class="p-2 rounded-xl bg-amber-50 border border-amber-200 text-xs font-bold text-amber-950">
                            Note: {{ $job->notes }}
                        </div>
                    @endif
                </div>

                <div class="flex items-center gap-2 pt-2 border-t border-slate-100 text-xs">
                    @if (! $isPreparing)
                        <button type="button" wire:click="setPrepStatus({{ $job->id }}, 'preparing')"
                            class="flex-1 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-slate-950 font-extrabold cursor-pointer">
                            Start Preparing
                        </button>
                    @endif
                    <button type="button" wire:click="setPrepStatus({{ $job->id }}, 'ready')"
                        class="flex-1 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold cursor-pointer">
                        ✓ Mark Ready
                    </button>
                    <button type="button" wire:click="printJobFromBrowser({{ $job->id }})"
                        class="px-3 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold cursor-pointer">
                        🖨️ Print
                    </button>
                </div>
            </div>
        @empty
            <div class="col-span-full bg-white rounded-2xl border border-slate-200 p-8 text-center text-sm text-slate-500">
                No pending Order Tickets right now. New waiter &amp; counter orders appear here automatically.
            </div>
        @endforelse
    </div>

    <!-- Recently Ready / Completed Tickets -->
    @if ($this->recentReadyJobs->isNotEmpty())
        <div class="bg-white rounded-2xl border border-slate-200 p-4 space-y-2 print:hidden">
            <h2 class="text-xs font-extrabold uppercase tracking-wider text-slate-500">Recently Completed / Ready Tickets</h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2 text-xs">
                @foreach ($this->recentReadyJobs as $rJob)
                    <div class="p-2.5 rounded-xl bg-emerald-50/60 border border-emerald-200 flex items-center justify-between gap-2">
                        <div>
                            <div class="font-bold text-slate-900">{{ $rJob->job_number }} • {{ $rJob->table_identifier ?: 'Tab' }}</div>
                            <div class="text-[11px] text-slate-500">{{ count($rJob->items ?? []) }} items • Ready {{ $rJob->prepared_at?->format('h:i A') }}</div>
                        </div>
                        <button type="button" wire:click="printJobFromBrowser({{ $rJob->id }})" class="px-2 py-1 rounded bg-white border border-slate-300 text-[11px] font-bold cursor-pointer">
                            Reprint
                        </button>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- Print-Only Slip Block -->
    @if ($printingSlipText)
        <div class="hidden print:block font-mono text-xs whitespace-pre leading-snug p-2">{{ $printingSlipText }}</div>
    @endif
</div>

<script>
    window.addEventListener('trigger-kot-browser-print', () => {
        setTimeout(() => window.print(), 120);
    });
</script>
