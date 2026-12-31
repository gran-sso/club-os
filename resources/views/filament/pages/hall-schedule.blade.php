<x-filament-panels::page>
    <div class="space-y-6">
        @if (! $selectedHall)
            <div class="p-6 bg-white border border-slate-200 rounded-2xl text-sm text-slate-600">
                No active Event Hall facilities configured yet. Create a facility with classification <strong>Hall / Event Venue</strong> under Operations &rarr; Facilities.
            </div>
        @else
            <div class="p-5 bg-white border border-slate-200 rounded-2xl shadow-xs space-y-4">
                <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                    <div>
                        <h2 class="text-base font-extrabold text-slate-900">{{ $selectedHall->name }} ({{ $selectedHall->code }})</h2>
                        <p class="text-xs text-slate-500">
                            Capacity: {{ $selectedHall->capacity }} guests &bull; Mode: {{ $selectedHall->billingModeLabel() }} &bull; Min Advance: {{ $minAdvancePct }}%
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2.5">
                        <select wire:model.live="selectedHallId" class="px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 text-xs font-bold text-slate-900">
                            @foreach ($halls as $hallOption)
                                <option value="{{ $hallOption->id }}">{{ $hallOption->name }} ({{ $hallOption->code }})</option>
                            @endforeach
                        </select>
                        <input type="date" wire:model.live="selectedDate" class="px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 text-xs font-mono font-bold text-slate-900" />
                        <button type="button" wire:click="openBookModal('custom')" class="px-3.5 py-2 rounded-xl bg-slate-900 text-white text-xs font-bold cursor-pointer">
                            + Custom Slot
                        </button>
                        @if ($maintenanceBlock)
                            <button type="button" wire:click="saveMaintenanceBlock(false)" class="px-3.5 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold cursor-pointer">
                                Clear Maintenance
                            </button>
                        @else
                            <button type="button" wire:click="openMaintenanceModal" class="px-3.5 py-2 rounded-xl border border-amber-300 bg-amber-50 text-amber-900 text-xs font-bold cursor-pointer">
                                Maintenance Block
                            </button>
                        @endif
                    </div>
                </div>

                @if ($maintenanceBlock)
                    <div class="p-3.5 rounded-xl bg-rose-50 border border-rose-300 text-xs text-rose-900 font-semibold">
                        Hall under maintenance until {{ $maintenanceBlock->end_date->format('d M Y') }}: {{ $maintenanceBlock->reason }}
                    </div>
                @endif

                <div class="space-y-2 pt-1">
                    <div class="flex items-center justify-between gap-2 text-[11px]">
                        <span class="font-bold text-slate-600 uppercase tracking-wider">7-Day Availability</span>
                        <div class="flex items-center gap-1.5">
                            <button type="button" wire:click="previousWeek" class="px-2.5 py-1 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 font-bold text-slate-700 cursor-pointer">
                                &larr; Prev 7d
                            </button>
                            <button type="button" wire:click="todayWindow" class="px-2.5 py-1 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 font-bold text-slate-700 cursor-pointer">
                                Today
                            </button>
                            <button type="button" wire:click="nextWeek" class="px-2.5 py-1 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 font-bold text-slate-700 cursor-pointer">
                                Next 7d &rarr;
                            </button>
                        </div>
                    </div>
                    <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-2">
                        @foreach ($weekForecast as $day)
                            <button type="button" wire:click="selectStripDate('{{ $day['date'] }}')"
                                class="p-2.5 rounded-xl border text-left transition cursor-pointer {{ $selectedDate === $day['date'] ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-800' }}">
                                <div class="text-[11px] font-bold">{{ $day['label'] }}</div>
                                <div class="text-[10px] uppercase font-extrabold mt-0.5 {{ $selectedDate === $day['date'] ? 'text-amber-300' : ($day['status'] === 'open' ? 'text-emerald-700' : ($day['status'] === 'maintenance' ? 'text-rose-700' : 'text-amber-700')) }}">
                                    {{ $day['status'] === 'booked' ? "{$day['count']} Event(s)" : strtoupper($day['status']) }}
                                </div>
                            </button>
                        @endforeach
                    </div>
                </div>
            </div>

            <!-- Selected Date Session Cards -->
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                @foreach ($sessions as $slot)
                    @php $b = $slot['booking']; @endphp
                    <div class="p-5 bg-white border {{ $b ? 'border-amber-300' : 'border-slate-200' }} rounded-2xl shadow-xs flex flex-col justify-between space-y-4">
                        <div class="space-y-2">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-xs font-extrabold text-slate-900">{{ $slot['label'] }}</span>
                                @if ($b)
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase {{ $b->status === 'completed' ? 'bg-emerald-100 text-emerald-800' : ($b->checked_in_at ? 'bg-blue-100 text-blue-800' : 'bg-amber-100 text-amber-900') }}">
                                        {{ $b->checked_in_at && $b->status === 'confirmed' ? 'IN EVENT' : strtoupper($b->status) }}
                                    </span>
                                @elseif ($maintenanceBlock)
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase bg-rose-100 text-rose-800">MAINTENANCE</span>
                                @elseif ($slot['is_past'])
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase bg-slate-100 text-slate-500">ELAPSED</span>
                                @else
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase bg-emerald-100 text-emerald-800">AVAILABLE</span>
                                @endif
                            </div>

                            @if ($b)
                                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 space-y-1 text-xs">
                                    <div class="font-bold text-slate-900">{{ $b->event_title }}</div>
                                    <div class="text-[11px] text-slate-600 font-mono">{{ $b->booking_number }} &bull; {{ $b->customerDisplayName() }} ({{ $b->tariffTierLabel() }})</div>
                                    <div class="text-[11px] text-slate-500">Session: {{ $b->sessionLabel() }} &bull; Guests: {{ $b->expected_guests }}</div>
                                    <div class="pt-1 border-t border-slate-200 flex justify-between font-mono text-[11px]">
                                        <span>Total: ₹{{ number_format($b->total_charge_paise / 100, 2) }}</span>
                                        <span class="{{ $b->isFullyPaid() ? 'text-emerald-700 font-bold' : 'text-rose-700 font-bold' }}">
                                            {{ $b->isFullyPaid() ? 'PAID IN FULL' : 'Due: ₹' . number_format($b->remainingBalancePaise() / 100, 2) }}
                                        </span>
                                    </div>
                                </div>
                            @else
                                <p class="text-xs text-slate-500">Slot open for birthdays, weddings, AGM, or club events.</p>
                            @endif
                        </div>

                        <div class="flex flex-wrap gap-2 pt-2 border-t border-slate-100">
                            @if ($b && $b->status === 'confirmed')
                                @if (! $b->isFullyPaid())
                                    <button type="button" wire:click="openBalanceModal({{ $b->id }})" class="px-3 py-1.5 rounded-lg bg-amber-600 text-white text-[11px] font-bold cursor-pointer">
                                        Collect Balance
                                    </button>
                                @endif
                                @if (! $b->checked_in_at)
                                    <button type="button" wire:click="startHallEvent({{ $b->id }})" class="px-3 py-1.5 rounded-lg bg-emerald-600 text-white text-[11px] font-bold cursor-pointer">
                                        Handover Hall
                                    </button>
                                    <button type="button" wire:click="openCancelModal({{ $b->id }})" class="px-3 py-1.5 rounded-lg border border-rose-300 text-rose-700 text-[11px] font-bold cursor-pointer">
                                        Cancel
                                    </button>
                                    <button type="button" wire:click="markHallNoShow({{ $b->id }})" class="px-3 py-1.5 rounded-lg border border-slate-300 text-slate-700 text-[11px] font-bold cursor-pointer">
                                        No-Show
                                    </button>
                                @else
                                    <button type="button" wire:click="completeHallEvent({{ $b->id }})" class="px-3 py-1.5 rounded-lg bg-slate-900 text-white text-[11px] font-bold cursor-pointer">
                                        Complete Event
                                    </button>
                                @endif
                            @elseif (! $b && ! $maintenanceBlock && ! $slot['is_past'])
                                <button type="button" wire:click="openBookModal('{{ $slot['type'] }}')" class="w-full py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold cursor-pointer">
                                    Book {{ ucwords(str_replace('_', ' ', $slot['type'])) }}
                                </button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>

            <!-- Upcoming Events List -->
            <div class="p-5 bg-white border border-slate-200 rounded-2xl shadow-xs space-y-3">
                <h3 class="text-sm font-extrabold text-slate-900">Upcoming Confirmed Hall Events</h3>
                @if ($upcomingBookings->isEmpty())
                    <p class="text-xs text-slate-500">No upcoming hall events scheduled.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-slate-50 text-[10px] uppercase font-bold text-slate-600">
                                <tr>
                                    <th class="px-3 py-2">Booking #</th>
                                    <th class="px-3 py-2">Date &amp; Session</th>
                                    <th class="px-3 py-2">Event</th>
                                    <th class="px-3 py-2">Host</th>
                                    <th class="px-3 py-2 text-right">Total</th>
                                    <th class="px-3 py-2 text-right">Paid</th>
                                    <th class="px-3 py-2 text-right">Balance</th>
                                    <th class="px-3 py-2 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($upcomingBookings as $u)
                                    <tr>
                                        <td class="px-3 py-2 font-mono font-bold">{{ $u->booking_number }}</td>
                                        <td class="px-3 py-2">{{ $u->event_date->format('d M Y') }} &bull; {{ $u->sessionLabel() }}</td>
                                        <td class="px-3 py-2 font-semibold">{{ $u->event_title }}</td>
                                        <td class="px-3 py-2">{{ $u->customerDisplayName() }} <span class="text-[10px] text-slate-500">({{ $u->tariffTierLabel() }})</span></td>
                                        <td class="px-3 py-2 text-right font-mono">₹{{ number_format($u->total_charge_paise / 100, 2) }}</td>
                                        <td class="px-3 py-2 text-right font-mono text-emerald-700">₹{{ number_format($u->paid_amount_paise / 100, 2) }}</td>
                                        <td class="px-3 py-2 text-right font-mono font-bold {{ $u->isFullyPaid() ? 'text-emerald-700' : 'text-rose-700' }}">₹{{ number_format($u->remainingBalancePaise() / 100, 2) }}</td>
                                        <td class="px-3 py-2 text-right space-x-1">
                                            @if (! $u->isFullyPaid())
                                                <button type="button" wire:click="openBalanceModal({{ $u->id }})" class="px-2 py-1 rounded bg-amber-600 text-white text-[10px] font-bold cursor-pointer">Balance</button>
                                            @endif
                                            @if (! $u->checked_in_at)
                                                <button type="button" wire:click="openCancelModal({{ $u->id }})" class="px-2 py-1 rounded border border-rose-300 text-rose-700 text-[10px] font-bold cursor-pointer">Cancel</button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        @endif
    </div>

    <!-- Book Hall Modal -->
    @if ($showBookModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-xs">
            <div class="bg-white rounded-2xl border border-slate-200 shadow-2xl w-full max-w-lg p-5 space-y-4 max-h-[90vh] overflow-y-auto text-xs">
                <div class="flex items-center justify-between border-b border-slate-100 pb-2.5">
                    <h3 class="text-sm font-extrabold text-slate-900">Reserve Banquet / Event Hall ({{ \Carbon\Carbon::parse($selectedDate)->format('d M Y') }})</h3>
                    <button type="button" wire:click="$set('showBookModal', false)" class="text-slate-400 hover:text-slate-700 cursor-pointer">&times;</button>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Booking Party &amp; Tariff Tier</label>
                        <select wire:model.live="customerMode" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 font-semibold">
                            <option value="member">Club Member</option>
                            <option value="affiliated_member">Affiliated Club Member</option>
                            <option value="guest">Sponsored External Guest</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Session</label>
                        <select wire:model.live="bookSessionType" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 font-semibold">
                            <option value="full_day">Full Day (09:00–22:00)</option>
                            <option value="morning">Morning (09:00–14:00)</option>
                            <option value="evening">Evening (16:00–22:00)</option>
                            <option value="custom">Custom Timing</option>
                        </select>
                    </div>
                </div>

                @if ($bookSessionType === 'custom')
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Start Time</label>
                            <input type="time" wire:model="bookStartTime" class="w-full px-3 py-2 rounded-xl border border-slate-300 font-mono" />
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">End Time</label>
                            <input type="time" wire:model="bookEndTime" class="w-full px-3 py-2 rounded-xl border border-slate-300 font-mono" />
                        </div>
                    </div>
                @endif

                @if ($customerMode === 'member')
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Club Member *</label>
                        <select wire:model="bookMemberId" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 font-semibold">
                            <option value="">-- Select Active Member --</option>
                            @foreach ($members as $m)
                                <option value="{{ $m->id }}">{{ $m->membership_number }} — {{ $m->name }} (Wallet ₹{{ number_format(($m->wallet?->balance_paise ?? 0) / 100, 2) }})</option>
                            @endforeach
                        </select>
                    </div>
                @elseif ($customerMode === 'affiliated_member')
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Verified Affiliated Club Member *</label>
                        <select wire:model="bookAffiliatedMemberId" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 font-semibold">
                            <option value="">-- Select Affiliated Member --</option>
                            @foreach ($affiliatedMembers as $a)
                                <option value="{{ $a->id }}">{{ $a->home_membership_number }} — {{ $a->name }} ({{ $a->club?->name ?? 'Affiliated Club' }})</option>
                            @endforeach
                        </select>
                    </div>
                @else
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Guest *</label>
                            <select wire:model="bookGuestId" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 font-semibold">
                                <option value="">-- Select Guest --</option>
                                @foreach ($guests as $g)
                                    <option value="{{ $g->id }}">{{ $g->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Sponsoring Member *</label>
                            <select wire:model="bookSponsorMemberId" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 font-semibold">
                                <option value="">-- Sponsor Member --</option>
                                @foreach ($members as $m)
                                    <option value="{{ $m->id }}">{{ $m->membership_number }} — {{ $m->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                @endif

                <div class="grid grid-cols-3 gap-3">
                    <div class="col-span-2">
                        <label class="block font-bold text-slate-700 mb-1">Event Title *</label>
                        <input type="text" wire:model="bookEventTitle" placeholder="e.g., Golden Jubilee Birthday Party" class="w-full px-3 py-2 rounded-xl border border-slate-300" />
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Guests *</label>
                        <input type="number" wire:model="bookExpectedGuests" min="1" class="w-full px-3 py-2 rounded-xl border border-slate-300 font-mono" />
                    </div>
                </div>

                <div class="grid grid-cols-3 gap-3">
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Hall Tariff (₹) <span class="text-[10px] text-amber-800">({{ $resolvedTierLabel }})</span></label>
                        <input type="number" wire:model.live="bookBaseRupees" min="0" @if(! $canOverrideTariff) readonly @endif
                            class="w-full px-3 py-2 rounded-xl border border-slate-300 font-mono font-bold {{ ! $canOverrideTariff ? 'bg-slate-100 text-slate-600' : '' }}" />
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Add-Ons Label</label>
                        <input type="text" wire:model="bookExtraLabel" placeholder="AC / AV / Stage" class="w-full px-3 py-2 rounded-xl border border-slate-300" />
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Add-Ons (₹)</label>
                        <input type="number" wire:model.live="bookExtraRupees" min="0" class="w-full px-3 py-2 rounded-xl border border-slate-300 font-mono font-bold" />
                    </div>
                </div>

                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 flex items-center justify-between">
                    <span>Total Incl. {{ $bookTaxPercent }}% GST{{ $resolvedTariffName ? " ({$resolvedTariffName})" : '' }}:</span>
                    <span class="font-mono font-extrabold text-sm text-slate-900">₹{{ number_format($totalInclTaxRupees, 2) }}</span>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Advance Paid Now (₹, min {{ $minAdvancePct }}% = ₹{{ $minAdvanceRupees }})</label>
                        <input type="number" wire:model="bookDepositRupees" min="0" class="w-full px-3 py-2 rounded-xl border border-slate-300 font-mono font-bold" />
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Payment Tender</label>
                        <select wire:model="bookTenderType" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 font-semibold">
                            @if ($customerMode !== 'affiliated_member')
                                <option value="prepaid">Prepaid Member Wallet</option>
                            @endif
                            <option value="cash">Cash (Open Shift)</option>
                            <option value="digital">Digital / UPI (Open Shift)</option>
                        </select>
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" wire:click="$set('showBookModal', false)" class="px-4 py-2 rounded-xl border border-slate-300 font-bold cursor-pointer">Cancel</button>
                    <button type="button" wire:click="confirmBooking" class="px-4 py-2 rounded-xl bg-slate-900 text-white font-bold cursor-pointer">Confirm &amp; Collect Deposit</button>
                </div>
            </div>
        </div>
    @endif

    <!-- Collect Balance Modal -->
    @if ($showBalanceModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-xs">
            <div class="bg-white rounded-2xl border border-slate-200 shadow-2xl w-full max-w-sm p-5 space-y-4 text-xs">
                <h3 class="text-sm font-extrabold text-slate-900">Collect Hall Booking Balance</h3>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Amount (₹)</label>
                    <input type="number" wire:model="balancePayRupees" min="1" class="w-full px-3 py-2 rounded-xl border border-slate-300 font-mono font-bold" />
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Tender</label>
                    <select wire:model="balanceTenderType" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 font-semibold">
                        <option value="prepaid">Prepaid Member Wallet</option>
                        <option value="cash">Cash</option>
                        <option value="digital">Digital / UPI</option>
                    </select>
                </div>
                <div class="flex justify-end gap-2">
                    <button type="button" wire:click="$set('showBalanceModal', false)" class="px-3.5 py-1.5 rounded-xl border border-slate-300 font-bold cursor-pointer">Close</button>
                    <button type="button" wire:click="confirmCollectBalance" class="px-3.5 py-1.5 rounded-xl bg-emerald-600 text-white font-bold cursor-pointer">Settle Balance</button>
                </div>
            </div>
        </div>
    @endif

    <!-- Cancel Modal -->
    @if ($showCancelModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-xs">
            <div class="bg-white rounded-2xl border border-slate-200 shadow-2xl w-full max-w-sm p-5 space-y-4 text-xs">
                <h3 class="text-sm font-extrabold text-slate-900">Cancel Hall Booking {{ $cancelBookingNumber }}</h3>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Cancellation Reason</label>
                    <input type="text" wire:model="cancelReason" class="w-full px-3 py-2 rounded-xl border border-slate-300" />
                </div>
                <label class="flex items-center gap-2 font-semibold text-slate-700 cursor-pointer">
                    <input type="checkbox" wire:model="cancelIssueRefund" class="rounded border-slate-300" />
                    Refund paid amount (requires refunds.approve &amp; before event start)
                </label>
                <div class="flex justify-end gap-2">
                    <button type="button" wire:click="$set('showCancelModal', false)" class="px-3.5 py-1.5 rounded-xl border border-slate-300 font-bold cursor-pointer">Back</button>
                    <button type="button" wire:click="confirmCancel" class="px-3.5 py-1.5 rounded-xl bg-rose-600 text-white font-bold cursor-pointer">Confirm Cancel</button>
                </div>
            </div>
        </div>
    @endif

    <!-- Maintenance Modal -->
    @if ($showMaintenanceModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-xs">
            <div class="bg-white rounded-2xl border border-slate-200 shadow-2xl w-full max-w-sm p-5 space-y-4 text-xs">
                <h3 class="text-sm font-extrabold text-slate-900">Block Hall for Maintenance</h3>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Block Until Date (Exclusive)</label>
                    <input type="date" wire:model="maintenanceEndDate" class="w-full px-3 py-2 rounded-xl border border-slate-300 font-mono" />
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Reason</label>
                    <input type="text" wire:model="maintenanceReason" class="w-full px-3 py-2 rounded-xl border border-slate-300" />
                </div>
                <div class="flex justify-end gap-2">
                    <button type="button" wire:click="$set('showMaintenanceModal', false)" class="px-3.5 py-1.5 rounded-xl border border-slate-300 font-bold cursor-pointer">Close</button>
                    <button type="button" wire:click="saveMaintenanceBlock(true)" class="px-3.5 py-1.5 rounded-xl bg-amber-600 text-white font-bold cursor-pointer">Block Hall Dates</button>
                </div>
            </div>
        </div>
    @endif
</x-filament-panels::page>
