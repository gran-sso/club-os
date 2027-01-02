<x-filament-panels::page>
    <div class="space-y-6">

        <!-- Top Header & Quick Actions Bar (Matches SystemSettingsPage layout) -->
        <div class="p-5 bg-white border border-slate-200/90 rounded-2xl shadow-xs">
            <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">

                <!-- Left: Icon & Title Hierarchy -->
                <div class="flex items-start sm:items-center gap-3.5">
                    <div class="w-10 h-10 rounded-xl bg-gradient-to-tr from-amber-500 to-yellow-400 flex items-center justify-center font-black text-slate-950 text-base shadow-xs shrink-0 mt-0.5 sm:mt-0">
                        🗂️
                    </div>
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <h2 class="text-base sm:text-lg font-extrabold text-slate-900 tracking-tight truncate">Departments, Taxonomies &amp; Club Lists</h2>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-bold uppercase tracking-wider bg-amber-50 text-amber-800 border border-amber-200 shrink-0">
                                Master
                            </span>
                        </div>
                        <p class="text-xs text-slate-500 mt-0.5 line-clamp-1 sm:line-clamp-none">
                            Configure operating departments, dispense units, GST tax slabs, housekeeping checklists, and member dropdown lists across the club.
                        </p>
                    </div>
                </div>

                <!-- Right: Contextual Actions -->
                <div class="flex items-center gap-2.5 shrink-0 w-full sm:w-auto justify-start sm:justify-end pt-2 sm:pt-0 border-t border-slate-100 sm:border-t-0">
                    <a href="{{ \App\Filament\Resources\InventoryCategories\InventoryCategoryResource::getUrl('index') }}"
                       class="h-10 px-4 inline-flex items-center justify-center gap-2 bg-white hover:bg-slate-50 text-slate-700 hover:text-slate-900 font-bold text-xs rounded-xl border border-slate-300 shadow-2xs transition-all active:scale-98 cursor-pointer shrink-0">
                        <span>🏷️</span>
                        <span>Inventory Categories &rarr;</span>
                    </a>

                    @if ($activeTab === 'club_lists')
                        <button type="button"
                            wire:click="saveClubLists"
                            class="h-10 px-5 inline-flex items-center justify-center gap-2 bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-slate-950 font-bold text-xs rounded-xl border border-amber-500/80 shadow-xs transition-all active:scale-98 cursor-pointer shrink-0">
                            <svg class="w-4 h-4 text-slate-950 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/>
                            </svg>
                            <span>Save Lists &amp; Presets</span>
                        </button>
                    @endif
                </div>

            </div>
        </div>

        <!-- Validation Errors Summary Banner -->
        @if ($errors->any())
            <div class="p-4 bg-rose-50 border border-rose-200 rounded-2xl text-rose-900 text-xs space-y-1.5">
                <div class="font-extrabold flex items-center gap-2">
                    <span>⚠️</span>
                    <span>Please fix the following errors before saving:</span>
                </div>
                <ul class="list-disc list-inside space-y-0.5 text-[11px] font-medium">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <!-- Taxonomy Navigation Tabs -->
        <div class="flex flex-wrap items-center gap-1.5 border-b border-slate-200 pb-2 select-none">
            @foreach ([
                'departments' => ['icon' => '🏛️', 'label' => 'Club Departments'],
                'units' => ['icon' => '⚖️', 'label' => 'Units of Measure'],
                'tax_slabs' => ['icon' => '🧾', 'label' => 'GST Tax Slabs'],
                'club_lists' => ['icon' => '📋', 'label' => 'Checklists, Member Lists & Hall Presets'],
            ] as $key => $tabMeta)
                <button type="button"
                    wire:click="setTab('{{ $key }}')"
                    class="px-4 py-2.5 rounded-2xl text-xs font-bold transition-all cursor-pointer flex items-center gap-2 shrink-0 {{ $activeTab === $key ? 'bg-slate-900 text-amber-400 shadow-xs' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}">
                    <span>{{ $tabMeta['icon'] }}</span>
                    <span>{{ $tabMeta['label'] }}</span>
                </button>
            @endforeach
        </div>

        <!-- ================================================================= -->
        <!-- TAB 1: CLUB DEPARTMENTS                                           -->
        <!-- ================================================================= -->
        @if ($activeTab === 'departments')
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-5 animate-fade-in">
                <!-- Left Form Card -->
                <div class="p-6 bg-white border border-slate-200 rounded-3xl shadow-xs space-y-4 self-start">
                    <div>
                        <h3 class="text-sm font-extrabold text-slate-900">{{ $editDeptId ? 'Edit Department' : 'Add Club Department' }}</h3>
                        <p class="text-xs text-slate-500 mt-0.5">Define operating sections used across tariffs, bills, inventory stores, and waiter menus.</p>
                    </div>

                    <div class="space-y-4 pt-1">
                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1">Department Code</label>
                            <input type="text" wire:model="deptCode" {{ $editDeptId ? 'readonly' : '' }}
                                placeholder="e.g. bakery or poolside_bar"
                                class="w-full px-3.5 py-2.5 border border-slate-300 rounded-xl text-xs font-mono font-bold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none {{ $editDeptId ? 'bg-slate-100 text-slate-500 cursor-not-allowed' : 'bg-slate-50' }}">
                            <span class="text-[10px] text-slate-400 mt-1 block">Lowercase identifier slug (locked once saved).</span>
                            @error('deptCode') <span class="text-rose-600 text-[11px] font-semibold mt-1 block">{{ $message }}</span> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1">Display Name</label>
                            <input type="text" wire:model="deptName" placeholder="e.g. Poolside Lounge & Bakery"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            @error('deptName') <span class="text-rose-600 text-[11px] font-semibold mt-1 block">{{ $message }}</span> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1">Display Sort Order</label>
                            <input type="number" wire:model="deptSortOrder"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs font-mono font-bold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>

                        <div class="p-3.5 rounded-2xl bg-slate-50 border border-slate-200/80 space-y-2.5">
                            <label class="flex items-center gap-2.5 text-xs font-bold text-slate-700 cursor-pointer">
                                <input type="checkbox" wire:model="deptIsPosMenu" class="w-4 h-4 rounded border-slate-300 text-amber-600 focus:ring-amber-500">
                                <span>Show in Waiter Mobile Menu</span>
                            </label>
                            <label class="flex items-center gap-2.5 text-xs font-bold text-slate-700 cursor-pointer">
                                <input type="checkbox" wire:model="deptIsActive" class="w-4 h-4 rounded border-slate-300 text-amber-600 focus:ring-amber-500">
                                <span>Active for Transactions</span>
                            </label>
                        </div>

                        <div class="flex items-center gap-2.5 pt-2">
                            <button type="button" wire:click="saveDepartment"
                                class="flex-1 h-10 px-5 inline-flex items-center justify-center gap-2 bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-slate-950 font-bold text-xs rounded-xl border border-amber-500/80 shadow-xs transition-all active:scale-98 cursor-pointer">
                                <span>{{ $editDeptId ? 'Update Department' : 'Create Department' }}</span>
                            </button>
                            @if ($editDeptId)
                                <button type="button" wire:click="resetDepartmentForm"
                                    class="h-10 px-4 inline-flex items-center justify-center bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs rounded-xl border border-slate-300 shadow-2xs cursor-pointer">
                                    Cancel
                                </button>
                            @endif
                        </div>
                    </div>
                </div>

                <!-- Right Table Card -->
                <div class="lg:col-span-2 bg-white border border-slate-200 rounded-3xl shadow-xs overflow-hidden self-start">
                    <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-extrabold text-slate-900">Active &amp; Historical Club Departments</h3>
                            <p class="text-[11px] text-slate-500">System accounting departments remain protected; display names and waiter menus can be customized.</p>
                        </div>
                        <span class="px-2.5 py-1 rounded-full text-[11px] font-mono font-bold bg-slate-100 text-slate-700 shrink-0">{{ $this->departments->count() }} Depts</span>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-slate-50 border-b border-slate-200 text-[11px] uppercase font-bold text-slate-600">
                                <tr>
                                    <th class="px-4 py-3">Code</th>
                                    <th class="px-4 py-3">Department Name</th>
                                    <th class="px-4 py-3">Waiter App</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($this->departments as $d)
                                    <tr class="hover:bg-slate-50/80 transition-colors">
                                        <td class="px-4 py-3 font-mono font-bold text-slate-700 whitespace-nowrap">{{ $d->code }}</td>
                                        <td class="px-4 py-3 font-bold text-slate-900">{{ $d->name }}</td>
                                        <td class="px-4 py-3">
                                            @if ($d->is_pos_menu)
                                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-200">Waiter Menu</span>
                                            @else
                                                <span class="text-slate-400">—</span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3">
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold {{ $d->is_active ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-slate-100 text-slate-500 border border-slate-200' }}">
                                                {{ $d->is_active ? 'Active' : 'Inactive' }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-right">
                                            <button type="button" wire:click="editDepartment({{ $d->id }})" class="text-xs font-bold text-amber-700 hover:text-amber-900 hover:underline cursor-pointer">
                                                Edit
                                            </button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif

        <!-- ================================================================= -->
        <!-- TAB 2: UNITS OF MEASURE                                           -->
        <!-- ================================================================= -->
        @if ($activeTab === 'units')
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-5 animate-fade-in">
                <div class="p-6 bg-white border border-slate-200 rounded-3xl shadow-xs space-y-4 self-start">
                    <div>
                        <h3 class="text-sm font-extrabold text-slate-900">{{ $editUnitId ? 'Edit Measurement Unit' : 'Add Measurement Unit' }}</h3>
                        <p class="text-xs text-slate-500 mt-0.5">Define stock tracking units for bar pours, kitchen weights, and club supplies.</p>
                    </div>

                    <div class="space-y-4 pt-1">
                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1">Unit Code</label>
                            <input type="text" wire:model="unitCode" {{ $editUnitId ? 'readonly' : '' }}
                                placeholder="e.g. tray, keg, case"
                                class="w-full px-3.5 py-2.5 border border-slate-300 rounded-xl text-xs font-mono font-bold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none {{ $editUnitId ? 'bg-slate-100 text-slate-500 cursor-not-allowed' : 'bg-slate-50' }}">
                            @error('unitCode') <span class="text-rose-600 text-[11px] font-semibold mt-1 block">{{ $message }}</span> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1">Display Label</label>
                            <input type="text" wire:model="unitName" placeholder="e.g. Kegs (50L Draft)"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            @error('unitName') <span class="text-rose-600 text-[11px] font-semibold mt-1 block">{{ $message }}</span> @enderror
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">Short Symbol</label>
                                <input type="text" wire:model="unitSymbol" placeholder="keg"
                                    class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs font-mono font-bold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-700 mb-1">Decimal Places</label>
                                <input type="number" min="0" max="3" wire:model="unitDecimalPlaces"
                                    class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs font-mono font-bold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                        </div>

                        <div class="p-3.5 rounded-2xl bg-slate-50 border border-slate-200/80">
                            <label class="flex items-center gap-2.5 text-xs font-bold text-slate-700 cursor-pointer">
                                <input type="checkbox" wire:model="unitIsActive" class="w-4 h-4 rounded border-slate-300 text-amber-600 focus:ring-amber-500">
                                <span>Active for Inventory &amp; Purchases</span>
                            </label>
                        </div>

                        <div class="flex items-center gap-2.5 pt-2">
                            <button type="button" wire:click="saveUnit"
                                class="flex-1 h-10 px-5 inline-flex items-center justify-center gap-2 bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-slate-950 font-bold text-xs rounded-xl border border-amber-500/80 shadow-xs transition-all active:scale-98 cursor-pointer">
                                <span>{{ $editUnitId ? 'Update Unit' : 'Add Unit' }}</span>
                            </button>
                            @if ($editUnitId)
                                <button type="button" wire:click="resetUnitForm"
                                    class="h-10 px-4 inline-flex items-center justify-center bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs rounded-xl border border-slate-300 shadow-2xs cursor-pointer">
                                    Cancel
                                </button>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="lg:col-span-2 bg-white border border-slate-200 rounded-3xl shadow-xs overflow-hidden self-start">
                    <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-extrabold text-slate-900">Inventory &amp; Dispense Units</h3>
                            <p class="text-[11px] text-slate-500">Units selectable across Inventory Master, Tariffs, and Goods Receipt Notes.</p>
                        </div>
                        <span class="px-2.5 py-1 rounded-full text-[11px] font-mono font-bold bg-slate-100 text-slate-700 shrink-0">{{ $this->measurementUnits->count() }} Units</span>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-slate-50 border-b border-slate-200 text-[11px] uppercase font-bold text-slate-600">
                                <tr>
                                    <th class="px-4 py-3">Code</th>
                                    <th class="px-4 py-3">Display Label</th>
                                    <th class="px-4 py-3">Symbol</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($this->measurementUnits as $u)
                                    <tr class="hover:bg-slate-50/80 transition-colors">
                                        <td class="px-4 py-3 font-mono font-bold text-slate-700">{{ $u->code }}</td>
                                        <td class="px-4 py-3 font-bold text-slate-900">{{ $u->name }}</td>
                                        <td class="px-4 py-3 font-mono text-slate-600">{{ $u->symbol }}</td>
                                        <td class="px-4 py-3">
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold {{ $u->is_active ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-slate-100 text-slate-500 border border-slate-200' }}">
                                                {{ $u->is_active ? 'Active' : 'Inactive' }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-right">
                                            <button type="button" wire:click="editUnit({{ $u->id }})" class="text-xs font-bold text-amber-700 hover:text-amber-900 hover:underline cursor-pointer">Edit</button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif

        <!-- ================================================================= -->
        <!-- TAB 3: GST TAX SLABS                                              -->
        <!-- ================================================================= -->
        @if ($activeTab === 'tax_slabs')
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-5 animate-fade-in">
                <div class="p-6 bg-white border border-slate-200 rounded-3xl shadow-xs space-y-4 self-start">
                    <div>
                        <h3 class="text-sm font-extrabold text-slate-900">{{ $editSlabId ? 'Edit GST Tax Slab' : 'Add GST / Tax Slab' }}</h3>
                        <p class="text-xs text-slate-500 mt-0.5">Configure statutory GST percentages available in Menu Tariffs, Bills, and Purchase Receipts.</p>
                    </div>

                    <div class="space-y-4 pt-1">
                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1">Tax Rate (%)</label>
                            <input type="number" step="0.01" min="0" max="100" wire:model="slabRate" placeholder="e.g. 18.00"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs font-mono font-bold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            @error('slabRate') <span class="text-rose-600 text-[11px] font-semibold mt-1 block">{{ $message }}</span> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1">Display Label</label>
                            <input type="text" wire:model="slabLabel" placeholder="e.g. 18% (Standard Club Services)"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            @error('slabLabel') <span class="text-rose-600 text-[11px] font-semibold mt-1 block">{{ $message }}</span> @enderror
                        </div>

                        <div class="p-3.5 rounded-2xl bg-slate-50 border border-slate-200/80">
                            <label class="flex items-center gap-2.5 text-xs font-bold text-slate-700 cursor-pointer">
                                <input type="checkbox" wire:model="slabIsActive" class="w-4 h-4 rounded border-slate-300 text-amber-600 focus:ring-amber-500">
                                <span>Active in Tax Dropdowns</span>
                            </label>
                        </div>

                        <div class="flex items-center gap-2.5 pt-2">
                            <button type="button" wire:click="saveTaxSlab"
                                class="flex-1 h-10 px-5 inline-flex items-center justify-center gap-2 bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-slate-950 font-bold text-xs rounded-xl border border-amber-500/80 shadow-xs transition-all active:scale-98 cursor-pointer">
                                <span>{{ $editSlabId ? 'Update Slab' : 'Add Tax Slab' }}</span>
                            </button>
                            @if ($editSlabId)
                                <button type="button" wire:click="resetTaxSlabForm"
                                    class="h-10 px-4 inline-flex items-center justify-center bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs rounded-xl border border-slate-300 shadow-2xs cursor-pointer">
                                    Cancel
                                </button>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="lg:col-span-2 bg-white border border-slate-200 rounded-3xl shadow-xs overflow-hidden self-start">
                    <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-extrabold text-slate-900">Configured GST / Tax Slabs</h3>
                            <p class="text-[11px] text-slate-500">Rates automatically split 50:50 into CGST and SGST on invoices and reports.</p>
                        </div>
                        <span class="px-2.5 py-1 rounded-full text-[11px] font-mono font-bold bg-slate-100 text-slate-700 shrink-0">{{ $this->taxSlabs->count() }} Slabs</span>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-slate-50 border-b border-slate-200 text-[11px] uppercase font-bold text-slate-600">
                                <tr>
                                    <th class="px-4 py-3">Rate %</th>
                                    <th class="px-4 py-3">Display Label</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($this->taxSlabs as $s)
                                    <tr class="hover:bg-slate-50/80 transition-colors">
                                        <td class="px-4 py-3 font-mono font-bold text-slate-900">{{ number_format((float) $s->rate_percent, 2) }}%</td>
                                        <td class="px-4 py-3 font-semibold text-slate-800">{{ $s->label }}</td>
                                        <td class="px-4 py-3">
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold {{ $s->is_active ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-slate-100 text-slate-500 border border-slate-200' }}">
                                                {{ $s->is_active ? 'Active' : 'Inactive' }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-right">
                                            <button type="button" wire:click="editTaxSlab({{ $s->id }})" class="text-xs font-bold text-amber-700 hover:text-amber-900 hover:underline cursor-pointer">Edit</button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif

        <!-- ================================================================= -->
        <!-- TAB 4: CHECKLISTS, MEMBER LISTS & HALL PRESETS                    -->
        <!-- ================================================================= -->
        @if ($activeTab === 'club_lists')
            <div class="space-y-5 animate-fade-in">

                <!-- 1. Ordered Operational Lists: Housekeeping Checklist & Committee Roles -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
                    <!-- Housekeeping Checklist Builder Card -->
                    <div class="p-6 bg-white border border-slate-200 rounded-3xl shadow-xs flex flex-col justify-between gap-4">
                        <div class="space-y-4">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <div class="flex items-center gap-2">
                                        <span class="text-base">🧹</span>
                                        <h3 class="text-sm font-extrabold text-slate-900">Housekeeping Inspection Checklist</h3>
                                    </div>
                                    <p class="text-[11px] text-slate-500 mt-0.5">Steps verified when marking a room Clean &amp; Inspected.</p>
                                </div>
                                <div class="flex items-center gap-2 shrink-0">
                                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-mono font-bold bg-amber-50 text-amber-800 border border-amber-200">{{ count($checklistItems) }} Steps</span>
                                    <button type="button" wire:click="resetListDefault('checklist')" class="text-[11px] font-bold text-slate-400 hover:text-slate-700 cursor-pointer">Reset</button>
                                </div>
                            </div>

                            <div class="space-y-1.5">
                                @foreach ($checklistItems as $idx => $step)
                                    <div class="flex items-center justify-between gap-2 px-3 py-2 rounded-xl bg-slate-50 border border-slate-200/80 group hover:border-amber-300 transition-colors">
                                        <div class="flex items-center gap-2.5 min-w-0">
                                            <span class="w-5 h-5 rounded-md bg-white border border-slate-200 text-[10px] font-mono font-bold text-slate-500 flex items-center justify-center shrink-0">{{ $idx + 1 }}</span>
                                            <span class="text-xs font-semibold text-slate-800 truncate">{{ $step }}</span>
                                        </div>
                                        <div class="flex items-center gap-1 shrink-0">
                                            @if ($idx > 0)
                                                <button type="button" wire:click="moveListItem('checklist', {{ $idx }}, -1)" title="Move up"
                                                    class="w-6 h-6 rounded-lg text-[11px] font-bold text-slate-400 hover:text-slate-800 hover:bg-white cursor-pointer">↑</button>
                                            @endif
                                            @if ($idx < count($checklistItems) - 1)
                                                <button type="button" wire:click="moveListItem('checklist', {{ $idx }}, 1)" title="Move down"
                                                    class="w-6 h-6 rounded-lg text-[11px] font-bold text-slate-400 hover:text-slate-800 hover:bg-white cursor-pointer">↓</button>
                                            @endif
                                            <button type="button" wire:click="removeListItem('checklist', {{ $idx }})" title="Remove step"
                                                class="w-6 h-6 rounded-lg text-xs font-bold text-slate-400 hover:text-rose-600 hover:bg-rose-50 cursor-pointer">&times;</button>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        <div class="flex items-center gap-2 pt-2 border-t border-slate-100">
                            <input type="text" wire:model="newChecklistItem" wire:keydown.enter.prevent="addListItem('checklist')"
                                placeholder="Add inspection step (e.g. Balcony & Mini-Bar Checked)..."
                                class="flex-1 px-3.5 py-2 bg-slate-50 border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            <button type="button" wire:click="addListItem('checklist')"
                                class="h-9 px-3.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-amber-400 text-xs font-bold cursor-pointer shrink-0">
                                + Add
                            </button>
                        </div>
                    </div>

                    <!-- Committee Portfolios Builder Card -->
                    <div class="p-6 bg-white border border-slate-200 rounded-3xl shadow-xs flex flex-col justify-between gap-4">
                        <div class="space-y-4">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <div class="flex items-center gap-2">
                                        <span class="text-base">🏛️</span>
                                        <h3 class="text-sm font-extrabold text-slate-900">Managing Committee Portfolios</h3>
                                    </div>
                                    <p class="text-[11px] text-slate-500 mt-0.5">Governance designations selectable on Member profiles.</p>
                                </div>
                                <div class="flex items-center gap-2 shrink-0">
                                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-mono font-bold bg-amber-50 text-amber-800 border border-amber-200">{{ count($committeeRoles) }} Roles</span>
                                    <button type="button" wire:click="resetListDefault('committee')" class="text-[11px] font-bold text-slate-400 hover:text-slate-700 cursor-pointer">Reset</button>
                                </div>
                            </div>

                            <div class="flex flex-wrap gap-2">
                                @foreach ($committeeRoles as $idx => $roleLabel)
                                    <span class="inline-flex items-center gap-1.5 pl-3 pr-1.5 py-1.5 rounded-xl bg-slate-50 border border-slate-200 text-xs font-bold text-slate-800 hover:border-amber-300 transition-colors">
                                        <span>{{ $roleLabel }}</span>
                                        <button type="button" wire:click="removeListItem('committee', {{ $idx }})" title="Remove role"
                                            class="w-5 h-5 rounded-lg inline-flex items-center justify-center text-slate-400 hover:text-rose-600 hover:bg-rose-50 cursor-pointer font-bold">&times;</button>
                                    </span>
                                @endforeach
                            </div>
                        </div>

                        <div class="flex items-center gap-2 pt-2 border-t border-slate-100">
                            <input type="text" wire:model="newCommitteeRole" wire:keydown.enter.prevent="addListItem('committee')"
                                placeholder="Add portfolio (e.g. Billiards Convenor, Library Chair)..."
                                class="flex-1 px-3.5 py-2 bg-slate-50 border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            <button type="button" wire:click="addListItem('committee')"
                                class="h-9 px-3.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-amber-400 text-xs font-bold cursor-pointer shrink-0">
                                + Add
                            </button>
                        </div>
                    </div>
                </div>

                <!-- 2. Short Member Lookup Chips (Titles, KYC ID Types, Dependent Relations) -->
                <div class="grid grid-cols-1 md:grid-cols-3 gap-5">
                    @foreach ([
                        ['key' => 'titles', 'icon' => '🎓', 'title' => 'Member Titles', 'items' => $memberTitles, 'model' => 'newMemberTitle', 'placeholder' => 'e.g. Brig., Rev.'],
                        ['key' => 'id_proofs', 'icon' => '🪪', 'title' => 'Accepted KYC IDs', 'items' => $idProofTypes, 'model' => 'newIdProofType', 'placeholder' => 'e.g. OCI Card'],
                        ['key' => 'relations', 'icon' => '👨‍👩‍👧', 'title' => 'Dependent Relations', 'items' => $dependentRelations, 'model' => 'newDependentRelation', 'placeholder' => 'e.g. Ward, Grandchild'],
                    ] as $chipCard)
                        <div class="p-5 bg-white border border-slate-200 rounded-3xl shadow-xs flex flex-col justify-between gap-4">
                            <div class="space-y-3">
                                <div class="flex items-center justify-between gap-2">
                                    <div class="flex items-center gap-2 min-w-0">
                                        <span>{{ $chipCard['icon'] }}</span>
                                        <h4 class="text-xs font-extrabold text-slate-900 truncate">{{ $chipCard['title'] }}</h4>
                                    </div>
                                    <div class="flex items-center gap-2 shrink-0">
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-mono font-bold bg-slate-100 text-slate-700">{{ count($chipCard['items']) }}</span>
                                        <button type="button" wire:click="resetListDefault('{{ $chipCard['key'] }}')" class="text-[10px] font-bold text-slate-400 hover:text-slate-700 cursor-pointer">Reset</button>
                                    </div>
                                </div>

                                <div class="flex flex-wrap gap-1.5">
                                    @foreach ($chipCard['items'] as $idx => $val)
                                        <span class="inline-flex items-center gap-1 pl-2.5 pr-1 py-1 rounded-lg bg-slate-50 border border-slate-200 text-[11px] font-bold text-slate-800 hover:border-amber-300">
                                            <span>{{ $val }}</span>
                                            <button type="button" wire:click="removeListItem('{{ $chipCard['key'] }}', {{ $idx }})"
                                                class="w-4 h-4 rounded text-slate-400 hover:text-rose-600 hover:bg-rose-50 inline-flex items-center justify-center cursor-pointer">&times;</button>
                                        </span>
                                    @endforeach
                                </div>
                            </div>

                            <div class="flex items-center gap-1.5 pt-2 border-t border-slate-100">
                                <input type="text" wire:model="{{ $chipCard['model'] }}" wire:keydown.enter.prevent="addListItem('{{ $chipCard['key'] }}')"
                                    placeholder="{{ $chipCard['placeholder'] }}"
                                    class="flex-1 min-w-0 px-3 py-1.5 bg-slate-50 border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                <button type="button" wire:click="addListItem('{{ $chipCard['key'] }}')"
                                    class="h-8 px-3 rounded-xl bg-slate-900 hover:bg-slate-800 text-amber-400 text-xs font-bold cursor-pointer shrink-0">
                                    +
                                </button>
                            </div>
                        </div>
                    @endforeach
                </div>

                <!-- 3. Room Rack Title Override & Banquet Hall Presets -->
                <div class="p-6 bg-white border border-slate-200 rounded-3xl shadow-xs space-y-5">
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 border-b border-slate-100 pb-4">
                        <div>
                            <h3 class="text-sm font-extrabold text-slate-900">Accommodation Labels &amp; Banquet Hall Session Presets</h3>
                            <p class="text-xs text-slate-500 mt-0.5">Customize Room Rack naming and default hall time slots shown on the Event Venue calendar.</p>
                        </div>
                        <div class="w-full sm:w-80">
                            <label class="block text-[10px] font-bold uppercase tracking-wider text-slate-500 mb-1">Room Rack Title Override (Optional)</label>
                            <input type="text" wire:model="roomRackLabel"
                                placeholder="Auto-detects from rooms (e.g. Guest Rooms (201–212))"
                                class="w-full px-3.5 py-2 bg-slate-50 border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div class="p-4 rounded-2xl bg-slate-50 border border-slate-200 space-y-3">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-extrabold text-slate-900">☀️ Morning Session</span>
                                <span class="text-[10px] font-mono text-slate-500 uppercase">Preset 1</span>
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-500 mb-1">Session Display Name</label>
                                <input type="text" wire:model="morningLabel"
                                    class="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                            <div class="grid grid-cols-2 gap-2">
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-500 mb-1">Starts At</label>
                                    <input type="time" wire:model="morningStart"
                                        class="w-full px-2.5 py-2 bg-white border border-slate-300 rounded-xl text-xs font-mono font-bold text-slate-900">
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-500 mb-1">Ends At</label>
                                    <input type="time" wire:model="morningEnd"
                                        class="w-full px-2.5 py-2 bg-white border border-slate-300 rounded-xl text-xs font-mono font-bold text-slate-900">
                                </div>
                            </div>
                        </div>

                        <div class="p-4 rounded-2xl bg-slate-50 border border-slate-200 space-y-3">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-extrabold text-slate-900">🌆 Evening Session</span>
                                <span class="text-[10px] font-mono text-slate-500 uppercase">Preset 2</span>
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-500 mb-1">Session Display Name</label>
                                <input type="text" wire:model="eveningLabel"
                                    class="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                            <div class="grid grid-cols-2 gap-2">
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-500 mb-1">Starts At</label>
                                    <input type="time" wire:model="eveningStart"
                                        class="w-full px-2.5 py-2 bg-white border border-slate-300 rounded-xl text-xs font-mono font-bold text-slate-900">
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-500 mb-1">Ends At</label>
                                    <input type="time" wire:model="eveningEnd"
                                        class="w-full px-2.5 py-2 bg-white border border-slate-300 rounded-xl text-xs font-mono font-bold text-slate-900">
                                </div>
                            </div>
                        </div>

                        <div class="p-4 rounded-2xl bg-slate-50 border border-slate-200 space-y-3">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-extrabold text-slate-900">🗓️ Full-Day Session</span>
                                <span class="text-[10px] font-mono text-slate-500 uppercase">Preset 3</span>
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-500 mb-1">Session Display Name</label>
                                <input type="text" wire:model="fullDayLabel"
                                    class="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                            <div class="grid grid-cols-2 gap-2">
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-500 mb-1">Starts At</label>
                                    <input type="time" wire:model="fullDayStart"
                                        class="w-full px-2.5 py-2 bg-white border border-slate-300 rounded-xl text-xs font-mono font-bold text-slate-900">
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-500 mb-1">Ends At</label>
                                    <input type="time" wire:model="fullDayEnd"
                                        class="w-full px-2.5 py-2 bg-white border border-slate-300 rounded-xl text-xs font-mono font-bold text-slate-900">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center justify-between pt-2 border-t border-slate-100">
                        <span class="text-[11px] text-slate-500">Remember to click <strong>Save Lists &amp; Presets</strong> after adding or removing chips.</span>
                        <button type="button" wire:click="saveClubLists"
                            class="h-10 px-5 inline-flex items-center justify-center gap-2 bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-slate-950 font-bold text-xs rounded-xl border border-amber-500/80 shadow-xs transition-all active:scale-98 cursor-pointer shrink-0">
                            <svg class="w-4 h-4 text-slate-950 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/>
                            </svg>
                            <span>Save Lists &amp; Presets</span>
                        </button>
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
