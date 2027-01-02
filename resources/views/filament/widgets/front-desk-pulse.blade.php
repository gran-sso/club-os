@php
    $hasLodging = \App\Domain\Shared\Services\LicenseManager::isActive('lodging')
        && (bool) auth()->user()?->hasAnyClubPermission(['rooms.view_rack', 'rooms.manage_reservations']);
    $hasSports = \App\Domain\Shared\Services\LicenseManager::isActive('sports')
        && (bool) auth()->user()?->hasAnyClubPermission(['courts.view_schedule', 'courts.manage_bookings']);
@endphp

<x-filament-widgets::widget>
    <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-5 shadow-xs space-y-5">
        <!-- Header -->
        <div class="flex items-center justify-between pb-3 border-b border-slate-100 dark:border-slate-800">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20 flex items-center justify-center font-bold text-lg">
                    {{ $hasLodging ? '🏨' : '🏸' }}
                </div>
                <div>
                    <h3 class="text-sm font-bold text-slate-900 dark:text-white tracking-tight">Front-Desk &amp; Facilities Pulse</h3>
                    <p class="text-[11px] text-slate-500">
                        @if($hasLodging && $hasSports)
                            Live accommodation &amp; court bookings
                        @elseif($hasLodging)
                            Live guest room occupancy &amp; housekeeping
                        @else
                            Live court schedule &amp; bookings
                        @endif
                    </p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                @if ($hasLodging)
                    <a href="{{ url('/admin/room-rack') }}" class="text-xs font-semibold text-amber-600 dark:text-amber-400 hover:underline flex items-center gap-1">
                        <span>{{ \App\Domain\Tariff\Models\Facility::roomRackLabel() }}</span>
                        <span>&rarr;</span>
                    </a>
                @elseif ($hasSports)
                    <a href="{{ url('/admin/court-schedule') }}" class="text-xs font-semibold text-amber-600 dark:text-amber-400 hover:underline flex items-center gap-1">
                        <span>Court Schedule</span>
                        <span>&rarr;</span>
                    </a>
                @endif
            </div>
        </div>

        @if ($hasLodging)
        <!-- Section 1: Accommodation Rooms 101-105 -->
        <div class="space-y-2.5">
            <div class="flex items-center justify-between text-xs">
                <span class="font-bold uppercase tracking-wider text-slate-500 text-[10px]">Guest Rooms ({{ str_replace('ROOM-', '', $roomStatuses->first()['code'] ?? '101') }}–{{ str_replace('ROOM-', '', $roomStatuses->last()['code'] ?? '105') }})</span>
                <span class="text-[11px] font-mono text-slate-500">{{ $roomStatuses->count() }} Deluxe {{ \Illuminate\Support\Str::plural('Room', $roomStatuses->count()) }}</span>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-5 gap-3">
                @foreach ($roomStatuses as $room)
                    @php
                        $badgeStyle = match ($room['status']) {
                            'occupied' => 'bg-blue-500/10 border-blue-500/30 text-blue-700 dark:text-blue-400 hover:border-blue-500 hover:shadow-sm',
                            'reserved_today' => 'bg-purple-500/10 border-purple-500/30 text-purple-700 dark:text-purple-400 hover:border-purple-500 hover:shadow-sm',
                            'cleaning' => 'bg-amber-500/10 border-amber-500/30 text-amber-700 dark:text-amber-400 hover:border-amber-500 hover:shadow-sm',
                            'maintenance' => 'bg-rose-500/10 border-rose-500/30 text-rose-700 dark:text-rose-400 hover:border-rose-500 hover:shadow-sm',
                            default => 'bg-emerald-500/10 border-emerald-500/30 text-emerald-700 dark:text-emerald-400 hover:border-emerald-500 hover:shadow-sm',
                        };

                        $statusLabel = match ($room['status']) {
                            'occupied' => 'Occupied',
                            'reserved_today' => 'Reserved',
                            'cleaning' => 'Cleaning',
                            'maintenance' => 'Maint.',
                            default => 'Vacant',
                        };

                        $actionBtnStyle = match ($room['status']) {
                            'occupied' => 'bg-blue-600 hover:bg-blue-500 text-white',
                            'reserved_today' => 'bg-purple-600 hover:bg-purple-500 text-white',
                            'cleaning' => 'bg-amber-600 hover:bg-amber-500 text-white',
                            'maintenance' => 'bg-rose-600 hover:bg-rose-500 text-white',
                            default => 'bg-emerald-600 hover:bg-emerald-500 text-white',
                        };
                    @endphp

                    <a href="{{ $room['action_url'] }}" class="p-3 rounded-xl border {{ $badgeStyle }} flex flex-col justify-between text-left min-h-[96px] transition group no-underline">
                        <div>
                            <div class="flex items-center justify-between gap-1">
                                <span class="text-sm font-extrabold tracking-tight">{{ $room['code'] }}</span>
                                <span class="text-[10px] font-bold uppercase tracking-wider px-2 py-0.5 rounded-md bg-white/70 dark:bg-slate-900/70 shadow-xs">
                                    {{ $statusLabel }}
                                </span>
                            </div>
                            <div class="mt-1.5 truncate text-[11px] text-slate-700 dark:text-slate-300 font-medium" title="{{ $room['occupant'] ?? 'Ready for guest check-in' }}">
                                {{ $room['occupant'] ?? 'Ready for check-in' }}
                            </div>
                        </div>
                        <div class="mt-2.5 pt-2 border-t border-slate-200/50 dark:border-slate-800/50 flex items-center justify-between">
                            <span class="text-[10px] font-semibold text-slate-500 group-hover:text-slate-900 dark:group-hover:text-white transition">
                                {{ $room['name'] }}
                            </span>
                            <span class="px-2 py-0.5 rounded-md text-[10px] font-bold shadow-xs transition {{ $actionBtnStyle }}">
                                {{ $room['action_label'] }} &rarr;
                            </span>
                        </div>
                    </a>
                @endforeach
            </div>
        </div>
        @endif

        @if ($hasSports)
        <!-- Section 2: Badminton Wooden Court -->
        <div class="{{ $hasLodging ? 'pt-3 border-t border-slate-100 dark:border-slate-800/80' : '' }} space-y-3">
            <div class="flex items-center justify-between text-xs">
                <div class="flex items-center gap-1.5">
                    <span>🏸</span>
                    <span class="font-bold text-slate-800 dark:text-slate-200">Indoor Badminton Court &bull; {{ $court?->name ?? 'Wooden Court' }}</span>
                </div>
                <div class="flex items-center gap-2">
                    <a href="{{ url('/admin/court-bookings/create') }}" class="px-2.5 py-1 rounded-lg text-[11px] font-bold bg-amber-600 hover:bg-amber-500 text-white transition shadow-xs">
                        + Book Slot
                    </a>
                    <a href="{{ url('/admin/court-schedule') }}" class="text-[11px] font-semibold text-amber-600 dark:text-amber-400 hover:underline flex items-center gap-0.5">
                        <span>Schedule</span>
                        <span>&rarr;</span>
                    </a>
                </div>
            </div>

            <!-- Capacity Bar & Next Booking in 2 columns on wide screens -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 items-center">
                <div class="space-y-1.5">
                    <div class="flex justify-between text-[11px] text-slate-500 font-mono">
                        <span>Today's Bookings: <strong class="text-slate-900 dark:text-white">{{ $bookedSlots }} / {{ $totalDailySlots }}</strong> slots</span>
                        <span class="font-bold text-amber-600 dark:text-amber-400">{{ $utilizationPct }}% Capacity</span>
                    </div>
                    <div class="w-full bg-slate-100 dark:bg-slate-800 rounded-full h-2.5 overflow-hidden">
                        <div class="bg-gradient-to-r from-amber-500 to-emerald-500 h-2.5 rounded-full transition-all duration-500"
                            style="width: {{ min(100, max(5, $utilizationPct)) }}%"></div>
                    </div>
                </div>

                <a href="{{ $nextBooking ? url('/admin/court-bookings/' . $nextBooking->id . '/edit') : url('/admin/court-bookings/create') }}" class="p-3 bg-slate-50 hover:bg-slate-100 dark:bg-slate-950/60 dark:hover:bg-slate-900/80 rounded-xl border border-slate-100 hover:border-slate-300 dark:border-slate-800/70 dark:hover:border-slate-700 text-xs flex items-center justify-between transition no-underline group">
                    @if ($nextBooking)
                        <div class="truncate">
                            <span class="text-slate-500 text-[11px]">Next Slot:</span>
                            <span class="font-mono font-bold text-slate-900 dark:text-white ml-1">{{ date('g:i A', strtotime($nextBooking->start_time)) }}</span>
                            <span class="text-slate-500 dark:text-slate-400 text-[11px] ml-1">({{ $nextBooking->member?->name ?? 'Member' }})</span>
                        </div>
                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20 shrink-0 group-hover:bg-amber-500 group-hover:text-white transition">
                            View Slot &rarr;
                        </span>
                    @else
                        <div class="text-slate-500 text-[11px]">
                            No remaining reservations scheduled for today.
                        </div>
                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20 shrink-0 group-hover:bg-emerald-500 group-hover:text-white transition">
                            + Book Now
                        </span>
                    @endif
                </a>
            </div>
        </div>
        @endif
    </div>
</x-filament-widgets::widget>
