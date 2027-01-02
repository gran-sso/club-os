<x-filament-panels::page>
    <div class="space-y-6">
        @php
            $rooms = $this->rooms;
            $dirtyCount = $rooms->where('housekeeping_status', 'dirty')->count();
            $cleanCount = $rooms->where('housekeeping_status', 'clean')->count();
        @endphp

        <!-- Summary KPI Bar -->
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
            <div class="p-4 rounded-2xl bg-amber-50 border border-amber-200">
                <div class="text-[11px] font-extrabold uppercase tracking-wider text-amber-800">Dirty / Turnaround Queue</div>
                <div class="text-2xl font-black text-amber-950 mt-1">{{ $dirtyCount }}</div>
            </div>
            <div class="p-4 rounded-2xl bg-emerald-50 border border-emerald-200">
                <div class="text-[11px] font-extrabold uppercase tracking-wider text-emerald-800">Clean &amp; Inspected</div>
                <div class="text-2xl font-black text-emerald-950 mt-1">{{ $cleanCount }}</div>
            </div>
            <div class="p-4 rounded-2xl bg-slate-50 border border-slate-200">
                <div class="text-[11px] font-extrabold uppercase tracking-wider text-slate-600">Total Guest Rooms</div>
                <div class="text-2xl font-black text-slate-900 mt-1">{{ $rooms->count() }}</div>
            </div>
            <div class="p-4 rounded-2xl bg-indigo-50 border border-indigo-200">
                <div class="text-[11px] font-extrabold uppercase tracking-wider text-indigo-800">Recent Consumable Issues</div>
                <div class="text-2xl font-black text-indigo-950 mt-1">{{ $this->recentConsumableIssues->count() }}</div>
            </div>
        </div>

        <!-- Room Readiness & Turnaround Cards -->
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
            <div class="lg:col-span-2 bg-white rounded-2xl border border-slate-200 p-5 space-y-4">
                <div class="flex items-center justify-between">
                    <div>
                        <h2 class="text-base font-extrabold text-slate-900">Guest Room Cleaning &amp; Readiness Board</h2>
                        <p class="text-xs text-slate-500">Checked-out rooms enter Dirty status automatically until cleared here.</p>
                    </div>
                </div>

                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 space-y-2">
                    <div class="text-[11px] font-extrabold uppercase tracking-wider text-slate-600">Inspection Checklist Included on Clean</div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-1.5 text-xs">
                        @foreach ([
                            'Bed Linen & Pillowcases Changed',
                            'Bathroom Sanitized & Disinfected',
                            'Towels, Soap & Toiletries Restocked',
                            'AC, Lights & Amenities Inspected',
                        ] as $item)
                            <label class="inline-flex items-center gap-2 text-slate-700">
                                <input type="checkbox" wire:model="selectedChecklist" value="{{ $item }}" class="rounded border-slate-300 text-emerald-600">
                                <span>{{ $item }}</span>
                            </label>
                        @endforeach
                    </div>
                    <input type="text" wire:model="cleaningNotes" placeholder="Optional housekeeping remark..."
                        class="w-full rounded-xl border-slate-300 text-xs px-3 py-1.5 bg-white">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    @foreach ($rooms as $room)
                        @php $isDirty = $room->housekeeping_status === 'dirty'; @endphp
                        <div class="p-4 rounded-2xl border {{ $isDirty ? 'bg-amber-50/70 border-amber-300' : 'bg-emerald-50/50 border-emerald-200' }} flex flex-col justify-between gap-3">
                            <div>
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-extrabold text-sm text-slate-900">{{ $room->name }}</span>
                                    <span class="text-[10px] font-black uppercase px-2 py-0.5 rounded {{ $isDirty ? 'bg-amber-500 text-slate-950' : 'bg-emerald-600 text-white' }}">
                                        {{ strtoupper($room->housekeeping_status ?? 'clean') }}
                                    </span>
                                </div>
                                <div class="text-[11px] text-slate-500 mt-1">
                                    @if ($room->last_cleaned_at)
                                        Last cleaned {{ $room->last_cleaned_at->format('d M, h:i A') }}
                                        @if ($room->lastCleanedBy)
                                            by {{ $room->lastCleanedBy->name }}
                                        @endif
                                    @else
                                        No recent housekeeping log recorded
                                    @endif
                                </div>
                            </div>

                            <div class="flex items-center gap-2">
                                @if ($isDirty)
                                    <button type="button" wire:click="markRoomClean({{ $room->id }})"
                                        class="flex-1 py-2 px-3 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-extrabold cursor-pointer">
                                        ✓ Mark Clean &amp; Inspected
                                    </button>
                                @else
                                    <button type="button" wire:click="markRoomDirty({{ $room->id }})"
                                        class="py-1.5 px-3 rounded-xl bg-white hover:bg-amber-50 border border-slate-300 text-slate-700 text-xs font-bold cursor-pointer">
                                        Flag Dirty
                                    </button>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            <!-- Internal Consumables Stock Issue Widget -->
            <div class="bg-white rounded-2xl border border-slate-200 p-5 space-y-3">
                <div>
                    <h2 class="text-base font-extrabold text-slate-900">Issue Internal Consumables</h2>
                    <p class="text-xs text-slate-500">Issue stock to Rooms, Badminton Courts, Banquet Halls, or Kitchen (COGS 5025).</p>
                </div>

                <div class="space-y-3 text-xs">
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Inventory Stock Item</label>
                        <select wire:model="consumableItemId" class="w-full rounded-xl border-slate-300 text-xs py-2">
                            <option value="">Select stock item...</option>
                            @foreach ($this->consumableItems as $inv)
                                <option value="{{ $inv->id }}">{{ $inv->name }} (Avail: {{ number_format((float) $inv->current_stock_qty, 2) }} {{ $inv->base_unit }})</option>
                            @endforeach
                        </select>
                        @error('consumableItemId') <span class="text-rose-600 text-[11px]">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Department Cost Center</label>
                        <select wire:model="consumableDepartment" class="w-full rounded-xl border-slate-300 text-xs py-2">
                            <option value="accommodation">Rooms &amp; Housekeeping</option>
                            <option value="sports">Badminton &amp; Sports Courts</option>
                            <option value="hall">Banquet Halls &amp; Events</option>
                            <option value="food">In-House Kitchen</option>
                            <option value="card_room">Card Room</option>
                            <option value="admin">General / Clubhouse</option>
                        </select>
                    </div>

                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Specific Room / Court / Hall (Optional)</label>
                        <select wire:model="consumableFacilityId" class="w-full rounded-xl border-slate-300 text-xs py-2">
                            <option value="">Department Pool (No specific room/court)</option>
                            @foreach ($this->allFacilities as $fac)
                                <option value="{{ $fac->id }}">{{ $fac->name }} ({{ ucfirst($fac->type) }})</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Quantity Issued</label>
                        <input type="number" step="0.01" min="0.01" wire:model="consumableQty"
                            class="w-full rounded-xl border-slate-300 text-xs py-2 font-mono font-bold">
                        @error('consumableQty') <span class="text-rose-600 text-[11px]">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Issue Purpose / Remarks</label>
                        <input type="text" wire:model="consumableReason"
                            class="w-full rounded-xl border-slate-300 text-xs py-2">
                        @error('consumableReason') <span class="text-rose-600 text-[11px]">{{ $message }}</span> @enderror
                    </div>

                    <button type="button" wire:click="issueConsumable"
                        class="w-full py-2.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-extrabold text-xs cursor-pointer">
                        Record Consumable Issue →
                    </button>
                </div>
            </div>
        </div>

        <!-- Activity Tables -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
            <div class="bg-white rounded-2xl border border-slate-200 p-5 space-y-3">
                <h3 class="text-sm font-extrabold text-slate-900">Recent Room Cleaning Logs</h3>
                <div class="divide-y divide-slate-100 text-xs">
                    @forelse ($this->recentLogs as $log)
                        <div class="py-2 flex items-start justify-between gap-2">
                            <div>
                                <div class="font-bold text-slate-900">{{ $log->facility?->name ?? 'Room' }} — {{ strtoupper($log->action) }}</div>
                                <div class="text-[11px] text-slate-500">{{ $log->notes ?: 'Checklist verified' }} • {{ $log->performedBy?->name ?? 'Staff' }}</div>
                            </div>
                            <span class="font-mono text-[11px] text-slate-500 shrink-0">{{ $log->performed_at?->format('d M, h:i A') }}</span>
                        </div>
                    @empty
                        <p class="text-xs text-slate-500 py-2">No housekeeping activity recorded yet.</p>
                    @endforelse
                </div>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200 p-5 space-y-3">
                <h3 class="text-sm font-extrabold text-slate-900">Recent Internal Consumable Issues</h3>
                <div class="divide-y divide-slate-100 text-xs">
                    @forelse ($this->recentConsumableIssues as $mv)
                        <div class="py-2 flex items-start justify-between gap-2">
                            <div>
                                <div class="font-bold text-slate-900">
                                    {{ $mv->item?->name }} ({{ number_format((float) $mv->quantity, 2) }} {{ $mv->item?->base_unit }})
                                </div>
                                <div class="text-[11px] text-slate-500">
                                    Dept: {{ strtoupper((string) $mv->department_code) }}
                                    @if ($mv->facility) • {{ $mv->facility->name }} @endif
                                    • {{ $mv->notes }}
                                </div>
                            </div>
                            <span class="font-mono text-[11px] font-bold text-slate-700 shrink-0">
                                ₹{{ number_format(((float) $mv->quantity * (int) $mv->unit_cost_paise) / 100, 2) }}
                            </span>
                        </div>
                    @empty
                        <p class="text-xs text-slate-500 py-2">No internal consumable stock issues recorded yet.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>
