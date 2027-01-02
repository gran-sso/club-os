<div class="max-w-3xl mx-auto px-3 sm:px-5 py-4 space-y-4">
    <!-- Header Bar -->
    <div class="bg-white rounded-2xl border border-slate-200 p-3.5 shadow-xs flex flex-wrap items-center justify-between gap-3">
        <div>
            <div class="flex items-center gap-2">
                <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-black bg-amber-500 text-slate-950 uppercase tracking-wider">Waiter OT</span>
                <h1 class="text-base sm:text-lg font-extrabold text-slate-900">Mobile Table Orders</h1>
            </div>
            <p class="text-xs text-slate-500 mt-0.5">
                @if ($this->activeShift)
                    Sending Order Tickets to <span class="font-semibold text-slate-800">{{ $this->activeShift->counter?->name ?? 'Counter' }}</span> (Shift #{{ $this->activeShift->shift_number }})
                @else
                    No active counter shift open yet
                @endif
            </p>
        </div>

        <div class="flex items-center gap-2">
            @if ($this->openShifts->count() > 1)
                <select wire:model.live="selectedShiftId" class="text-xs font-semibold rounded-xl border-slate-300 bg-slate-50 text-slate-800 py-1.5 px-2.5">
                    @foreach ($this->openShifts as $shift)
                        <option value="{{ $shift->id }}">{{ $shift->counter?->name ?? $shift->shift_number }}</option>
                    @endforeach
                </select>
            @endif

            @if ($viewStep !== 'tables')
                <button type="button" wire:click="backToTables" class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-xs font-bold text-slate-700">
                    ← All Tables
                </button>
            @endif
        </div>
    </div>

    <!-- Flash Alerts -->
    @if ($errorMessage)
        <div class="rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm font-semibold text-red-700">
            {{ $errorMessage }}
        </div>
    @endif
    @if ($successMessage)
        <div class="rounded-xl bg-emerald-50 border border-emerald-200 px-4 py-3 text-sm font-semibold text-emerald-700">
            {{ $successMessage }}
        </div>
    @endif

    @if (! $this->activeShift)
        <div class="bg-amber-50 border border-amber-200 rounded-2xl p-6 text-center space-y-2">
            <p class="text-lg font-extrabold text-amber-900">Counter Shift Not Open</p>
            <p class="text-sm text-amber-800">Ask the Bar or Restaurant Cashier to open a shift on Counter POS before waiters can send table Order Tickets.</p>
        </div>
    @elseif ($viewStep === 'tables')
        <!-- Step 1: Table Floor Plan & Active Open Tabs -->
        <div class="bg-white rounded-2xl border border-slate-200 p-4 shadow-xs space-y-4">
            <div class="flex items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-extrabold uppercase tracking-wider text-slate-800">Select Table or Room Order</h2>
                    <p class="text-xs text-slate-500">Tap an occupied table to add another round, or tap a free table to start.</p>
                </div>
                <button type="button" wire:click="startCustomOrder" class="px-3 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold">
                    + Room / Lounge Tab
                </button>
            </div>

            @php
                $openTabsByTable = $this->openTabs->keyBy(fn ($t) => mb_strtolower(trim((string) $t->table_identifier)));
            @endphp

            <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-2.5">
                @foreach ($this->configuredTables as $tableLabel)
                    @php
                        $tab = $openTabsByTable->get(mb_strtolower(trim($tableLabel)));
                    @endphp
                    <button
                        type="button"
                        wire:click="selectTable(@js($tableLabel))"
                        class="text-left p-3 rounded-2xl border transition-all active:scale-[0.98] {{ $tab ? 'bg-amber-50 border-amber-300 hover:border-amber-500' : 'bg-slate-50 border-slate-200 hover:border-slate-400' }}"
                    >
                        <div class="flex items-center justify-between gap-1">
                            <span class="font-extrabold text-sm text-slate-900">{{ $tableLabel }}</span>
                            <span class="text-[10px] font-black px-1.5 py-0.5 rounded {{ $tab ? 'bg-amber-500 text-slate-950' : 'bg-emerald-100 text-emerald-700' }}">
                                {{ $tab ? 'OPEN' : 'FREE' }}
                            </span>
                        </div>
                        @if ($tab)
                            <div class="mt-1.5 text-xs font-semibold text-slate-700 truncate">{{ $tab->customer_name }}</div>
                            <div class="mt-1 flex items-center justify-between text-[11px] font-mono text-slate-600">
                                <span>{{ $tab->item_count }} items • OT #{{ $tab->ot_round_count }}</span>
                                <span class="font-bold text-slate-900">{{ $tab->formatted_net_amount }}</span>
                            </div>
                        @else
                            <div class="mt-2 text-[11px] text-slate-400">Tap to open order</div>
                        @endif
                    </button>
                @endforeach
            </div>

            @if ($this->openTabs->isNotEmpty())
                <div class="pt-3 border-t border-slate-100 space-y-2">
                    <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-500">All Open Tabs on This Shift</h3>
                    <div class="space-y-1.5">
                        @foreach ($this->openTabs as $tab)
                            <button
                                type="button"
                                wire:click="loadTab({{ $tab->id }})"
                                class="w-full flex items-center justify-between px-3 py-2.5 rounded-xl bg-slate-50 hover:bg-amber-50 border border-slate-200 text-left"
                            >
                                <div class="min-w-0">
                                    <div class="text-xs font-extrabold text-slate-900">
                                        {{ $tab->table_identifier ?: $tab->tab_number }} • {{ $tab->customer_name }}
                                    </div>
                                    <div class="text-[11px] text-slate-500">
                                        {{ $tab->tab_number }} • OT Round #{{ $tab->ot_round_count }} • {{ $tab->item_count }} items
                                    </div>
                                </div>
                                <span class="font-mono text-sm font-black text-slate-900 shrink-0">{{ $tab->formatted_net_amount }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>
    @elseif ($viewStep === 'ticket')
        <!-- Step 3: Order Ticket Sent Confirmation -->
        <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-xs space-y-4">
            <div class="text-center space-y-1">
                <div class="inline-flex w-12 h-12 rounded-2xl bg-emerald-100 text-emerald-700 items-center justify-center text-2xl font-bold">✓</div>
                <h2 class="text-lg font-extrabold text-slate-900">Order Ticket #{{ $lastOtRound }} Sent</h2>
                <p class="text-xs text-slate-600">
                    Tab <span class="font-mono font-bold">{{ $lastTabNumber }}</span> is queued at Counter POS for cashier billing / Room Folio posting.
                </p>
            </div>

            @if ($lastOrderTicketText)
                <pre class="bg-slate-950 text-emerald-300 font-mono text-[11px] leading-relaxed p-4 rounded-xl overflow-x-auto whitespace-pre">{{ $lastOrderTicketText }}</pre>
            @endif

            <div class="grid grid-cols-2 gap-2.5">
                <button type="button" wire:click="$set('viewStep', 'order')" class="py-3 px-4 rounded-xl bg-amber-500 hover:bg-amber-600 text-slate-950 font-extrabold text-sm">
                    + Add More Items
                </button>
                <button type="button" wire:click="backToTables" class="py-3 px-4 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-extrabold text-sm">
                    Done / Tables
                </button>
            </div>
        </div>
    @else
        <!-- Step 2: Customer Assignment + Menu + Cart -->
        <div class="bg-white rounded-2xl border border-slate-200 p-4 shadow-xs space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <span class="px-2.5 py-1 rounded-lg bg-slate-900 text-white text-xs font-extrabold">
                        {{ $selectedTable ?: ($activeHeldTabId ? 'Active Tab' : 'Room / Lounge Order') }}
                    </span>
                    @if ($selectedCustomerName)
                        <span class="text-sm font-bold text-slate-900">{{ $selectedCustomerName }}</span>
                        <span class="text-xs font-mono text-slate-500">({{ $selectedCustomerIdentifier }})</span>
                    @endif
                </div>

                <div class="flex items-center gap-2">
                    @if ($selectedCustomerName && ! $activeHeldTabId)
                        <button type="button" wire:click="clearCustomer" class="text-xs font-bold text-red-600 hover:underline">Change</button>
                    @endif
                    <select wire:model="selectedWaiterId" class="text-xs font-semibold rounded-xl border-slate-300 py-1.5 px-2.5">
                        <option value="">Select Bearer</option>
                        @foreach ($this->waiters as $w)
                            <option value="{{ $w->id }}">{{ $w->display_name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            @if (! $selectedCustomerName)
                <div class="space-y-2.5 pt-2 border-t border-slate-100">
                    @if ($this->checkedInRooms->isNotEmpty())
                        <div>
                            <div class="text-[11px] font-extrabold uppercase tracking-wider text-slate-500 mb-1.5">Checked-In Room Guests</div>
                            <div class="flex flex-wrap gap-1.5">
                                @foreach ($this->checkedInRooms as $roomRes)
                                    <button
                                        type="button"
                                        wire:click="selectRoomGuest({{ $roomRes->id }})"
                                        class="px-2.5 py-1.5 rounded-xl bg-blue-50 hover:bg-blue-100 border border-blue-200 text-xs font-bold text-blue-900"
                                    >
                                        🛏️ {{ $roomRes->facility->name }} — {{ $roomRes->guest?->name ?? $roomRes->sponsorMember?->name ?? 'Guest' }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    <div>
                        <input
                            type="text"
                            wire:model.live.debounce.200ms="customerSearch"
                            placeholder="Search Member name, membership #, phone, or Guest..."
                            class="w-full rounded-xl border-slate-300 text-sm px-3.5 py-2.5 focus:border-amber-500 focus:ring-amber-500"
                        />
                        @if (! empty($this->customerSearchResults))
                            <div class="mt-1.5 rounded-xl border border-slate-200 divide-y divide-slate-100 overflow-hidden">
                                @foreach ($this->customerSearchResults as $cust)
                                    <button
                                        type="button"
                                        wire:click="{{ $cust['type'] === 'member' ? 'selectMember(' . $cust['id'] . ')' : 'selectGuest(' . $cust['id'] . ')' }}"
                                        class="w-full flex items-center justify-between px-3 py-2 bg-white hover:bg-amber-50 text-left"
                                    >
                                        <div>
                                            <div class="text-sm font-bold text-slate-900">{{ $cust['label'] }}</div>
                                            <div class="text-xs text-slate-500">{{ $cust['sub'] }}</div>
                                        </div>
                                        <span class="text-[11px] font-bold uppercase px-2 py-0.5 rounded {{ $cust['status'] === 'active' ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700' }}">
                                            {{ $cust['status'] }}
                                        </span>
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>
            @endif
        </div>

        <!-- Menu Browser -->
        <div class="bg-white rounded-2xl border border-slate-200 p-4 shadow-xs space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-1.5">
                    @foreach (['all' => 'All', 'food' => 'Kitchen / Food', 'bar' => 'Bar / Drinks'] as $fKey => $fLabel)
                        <button
                            type="button"
                            wire:click="$set('menuFilter', @js($fKey))"
                            class="px-3 py-1.5 rounded-xl text-xs font-extrabold {{ $menuFilter === $fKey ? 'bg-amber-500 text-slate-950' : 'bg-slate-100 text-slate-700 hover:bg-slate-200' }}"
                        >
                            {{ $fLabel }}
                        </button>
                    @endforeach
                </div>
                <input
                    type="text"
                    wire:model.live.debounce.150ms="menuSearch"
                    placeholder="Filter menu item..."
                    class="w-full sm:w-56 rounded-xl border-slate-300 text-xs px-3 py-2"
                />
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 max-h-80 overflow-y-auto pr-1">
                @foreach ($this->menuCatalog as $item)
                    <button
                        type="button"
                        wire:click="{{ $item['multi_serving'] ? 'openServingOptions(' . $item['inventory_item_id'] . ')' : 'addItemToCart(' . $item['tariff_id'] . ')' }}"
                        class="text-left p-2.5 rounded-xl border border-slate-200 hover:border-amber-400 hover:bg-amber-50/50 transition-all active:scale-[0.98]"
                    >
                        <div class="flex items-center justify-between gap-1">
                            <span class="text-[10px] font-black uppercase px-1.5 py-0.5 rounded {{ $item['department_code'] === 'food' ? 'bg-orange-100 text-orange-800' : 'bg-indigo-100 text-indigo-800' }}">
                                {{ $item['department_code'] === 'food' ? 'Kitchen' : 'Bar' }}
                            </span>
                            <span class="font-mono text-xs font-extrabold text-slate-900">{{ $item['rate_display'] }}</span>
                        </div>
                        <div class="mt-1.5 text-xs font-bold text-slate-900 line-clamp-2">{{ $item['name'] }}</div>
                        @if ($item['multi_serving'])
                            <div class="mt-1 text-[10px] font-semibold text-amber-700">{{ $item['serving_count'] }} serving sizes ▾</div>
                        @endif
                    </button>
                @endforeach
            </div>
        </div>

        <!-- Cart & Send OT -->
        <div class="bg-white rounded-2xl border border-slate-200 p-4 shadow-xs space-y-3">
            <div class="flex items-center justify-between">
                <h3 class="text-sm font-extrabold text-slate-900">Current Table Order ({{ $this->cartTotals['total_qty'] }} items)</h3>
                <span class="font-mono text-base font-black text-slate-900">₹{{ number_format($this->cartTotals['net_paise'] / 100, 2) }}</span>
            </div>

            @if (empty($cart))
                <p class="text-xs text-slate-500 py-3 text-center">Tap items above to build the Order Ticket.</p>
            @else
                <div class="divide-y divide-slate-100">
                    @foreach ($cart as $idx => $line)
                        @php
                            $lineKey = ($line['tariff_id'] ?? $line['code'] ?? 'item') . '|' . ($line['serving_name'] ?? '');
                            $sentQty = (float) ($otPrintedMap[$lineKey] ?? 0);
                            $currQty = (int) ($line['quantity'] ?? 1);
                            $newDelta = max(0, $currQty - $sentQty);
                        @endphp
                        <div class="py-2 flex items-center justify-between gap-2">
                            <div class="min-w-0">
                                <div class="text-xs font-bold text-slate-900 truncate">{{ $line['name'] }}</div>
                                <div class="text-[11px] text-slate-500">
                                    {{ $line['serving_name'] ?? 'Unit' }} • ₹{{ number_format(($line['unit_price_paise'] ?? 0) / 100, 2) }}
                                    @if ($sentQty > 0)
                                        <span class="ml-1 text-emerald-700 font-semibold">(Sent: {{ $sentQty }})</span>
                                    @endif
                                    @if ($newDelta > 0 && $sentQty > 0)
                                        <span class="ml-1 text-amber-700 font-extrabold">(+{{ $newDelta }} NEW)</span>
                                    @endif
                                </div>
                            </div>

                            <div class="flex items-center gap-1.5 shrink-0">
                                <button type="button" wire:click="updateQuantity({{ $idx }}, -1)" class="w-7 h-7 rounded-lg bg-slate-100 hover:bg-slate-200 font-bold text-slate-800">−</button>
                                <span class="w-6 text-center font-mono text-xs font-extrabold">{{ $currQty }}</span>
                                <button type="button" wire:click="updateQuantity({{ $idx }}, 1)" class="w-7 h-7 rounded-lg bg-slate-100 hover:bg-slate-200 font-bold text-slate-800">+</button>
                                @if ($sentQty == 0)
                                    <button type="button" wire:click="removeFromCart({{ $idx }})" class="ml-1 text-xs text-red-500 font-bold px-1">✕</button>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>

                <div>
                    <input
                        type="text"
                        wire:model="notes"
                        placeholder="Kitchen / Bar prep instructions (optional: e.g. Less spicy, No ice)..."
                        class="w-full rounded-xl border-slate-300 text-xs px-3 py-2"
                    />
                </div>

                <button
                    type="button"
                    wire:click="sendOrderTicket"
                    class="w-full py-3.5 rounded-2xl bg-amber-500 hover:bg-amber-600 text-slate-950 font-black text-sm shadow-sm active:scale-[0.99]"
                >
                    Send Order Ticket (OT) to Kitchen / Bar →
                </button>
                <p class="text-[11px] text-center text-slate-500">
                    Cashier settles the bill or posts to Room Folio on Counter POS.
                </p>
            @endif
        </div>
    @endif

    <!-- Multi-Serving Modal -->
    @if ($showServingPicker)
        <div class="fixed inset-0 z-50 bg-slate-950/60 flex items-end sm:items-center justify-center p-3">
            <div class="bg-white rounded-2xl max-w-md w-full p-4 space-y-3 shadow-xl">
                <div class="flex items-start justify-between">
                    <div>
                        <h3 class="text-base font-extrabold text-slate-900">{{ $servingItemTitle }}</h3>
                        <p class="text-xs text-slate-500">{{ $servingStockHint }}</p>
                    </div>
                    <button type="button" wire:click="closeServingOptions" class="text-slate-400 hover:text-slate-700 font-bold">✕</button>
                </div>
                <div class="space-y-2">
                    @foreach ($servingOptions as $opt)
                        <button
                            type="button"
                            wire:click="addItemToCart({{ $opt['tariff_id'] }}, true)"
                            class="w-full flex items-center justify-between p-3 rounded-xl bg-slate-50 hover:bg-amber-50 border border-slate-200"
                        >
                            <span class="font-bold text-sm text-slate-900">{{ $opt['serving_name'] }}</span>
                            <span class="font-mono font-extrabold text-sm text-slate-900">₹{{ $opt['net_rupees'] }}</span>
                        </button>
                    @endforeach
                </div>
            </div>
        </div>
    @endif
</div>
