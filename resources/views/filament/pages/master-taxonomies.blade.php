<x-filament-panels::page>
    <div class="space-y-6">
        <!-- Tab Bar -->
        <div class="flex flex-wrap items-center gap-2 border-b border-slate-200 pb-3">
            @foreach ([
                'departments' => 'Club Departments',
                'units' => 'Units of Measure',
                'tax_slabs' => 'GST Tax Slabs',
                'club_lists' => 'Checklists, Member Lists & Hall Presets',
            ] as $key => $label)
                <button type="button" wire:click="setTab('{{ $key }}')"
                    class="px-4 py-2 rounded-xl text-xs font-extrabold transition cursor-pointer {{ $activeTab === $key ? 'bg-amber-600 text-white shadow-sm' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50' }}">
                    {{ $label }}
                </button>
            @endforeach

            <a href="{{ \App\Filament\Resources\InventoryCategories\InventoryCategoryResource::getUrl('index') }}"
               class="ml-auto px-3.5 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold">
                Manage Inventory Categories &rarr;
            </a>
        </div>

        <!-- TAB 1: DEPARTMENTS -->
        @if ($activeTab === 'departments')
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
                <div class="bg-white rounded-2xl border border-slate-200 p-5 space-y-3">
                    <h3 class="text-sm font-extrabold text-slate-900">{{ $editDeptId ? 'Edit Department' : 'Add Club Department' }}</h3>
                    <div class="space-y-3 text-xs">
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Department Code</label>
                            <input type="text" wire:model="deptCode" {{ $editDeptId ? 'readonly' : '' }}
                                placeholder="e.g. bakery or poolside_bar"
                                class="w-full rounded-xl border-slate-300 text-xs font-mono {{ $editDeptId ? 'bg-slate-100' : '' }}">
                            @error('deptCode') <span class="text-rose-600 text-[11px]">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Display Name</label>
                            <input type="text" wire:model="deptName" placeholder="e.g. Poolside Lounge & Bakery"
                                class="w-full rounded-xl border-slate-300 text-xs">
                            @error('deptName') <span class="text-rose-600 text-[11px]">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Display Order</label>
                            <input type="number" wire:model="deptSortOrder" class="w-full rounded-xl border-slate-300 text-xs font-mono">
                        </div>
                        <label class="flex items-center gap-2 text-slate-700 font-semibold">
                            <input type="checkbox" wire:model="deptIsPosMenu" class="rounded border-slate-300 text-amber-600">
                            <span>Show in Waiter Mobile Menu</span>
                        </label>
                        <label class="flex items-center gap-2 text-slate-700 font-semibold">
                            <input type="checkbox" wire:model="deptIsActive" class="rounded border-slate-300 text-amber-600">
                            <span>Active</span>
                        </label>
                        <div class="flex gap-2 pt-2">
                            <button type="button" wire:click="saveDepartment"
                                class="flex-1 py-2 px-3 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-extrabold cursor-pointer">
                                {{ $editDeptId ? 'Update Department' : 'Create Department' }}
                            </button>
                            @if ($editDeptId)
                                <button type="button" wire:click="resetDepartmentForm"
                                    class="py-2 px-3 rounded-xl bg-slate-100 text-slate-700 font-bold cursor-pointer">
                                    Cancel
                                </button>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="lg:col-span-2 bg-white rounded-2xl border border-slate-200 p-5">
                    <h3 class="text-sm font-extrabold text-slate-900 mb-3">Active &amp; Historical Club Departments</h3>
                    <div class="overflow-x-auto">
                        <table class="w-full text-xs text-left">
                            <thead class="border-b border-slate-200 text-slate-500 uppercase text-[10px]">
                                <tr>
                                    <th class="py-2 pr-3">Code</th>
                                    <th class="py-2 pr-3">Name</th>
                                    <th class="py-2 pr-3">Waiter Menu</th>
                                    <th class="py-2 pr-3">Status</th>
                                    <th class="py-2 text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($this->departments as $d)
                                    <tr>
                                        <td class="py-2.5 pr-3 font-mono font-bold text-slate-700">{{ $d->code }}</td>
                                        <td class="py-2.5 pr-3 font-semibold text-slate-900">{{ $d->name }}</td>
                                        <td class="py-2.5 pr-3">{{ $d->is_pos_menu ? 'Yes' : '—' }}</td>
                                        <td class="py-2.5 pr-3">
                                            <span class="px-2 py-0.5 rounded font-bold text-[10px] {{ $d->is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-500' }}">
                                                {{ $d->is_active ? 'Active' : 'Inactive' }}
                                            </span>
                                        </td>
                                        <td class="py-2.5 text-right">
                                            <button type="button" wire:click="editDepartment({{ $d->id }})" class="text-amber-700 font-bold hover:underline cursor-pointer">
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

        <!-- TAB 2: UNITS OF MEASURE -->
        @if ($activeTab === 'units')
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
                <div class="bg-white rounded-2xl border border-slate-200 p-5 space-y-3">
                    <h3 class="text-sm font-extrabold text-slate-900">{{ $editUnitId ? 'Edit Unit' : 'Add Measurement Unit' }}</h3>
                    <div class="space-y-3 text-xs">
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Unit Code</label>
                            <input type="text" wire:model="unitCode" {{ $editUnitId ? 'readonly' : '' }}
                                placeholder="e.g. tray, keg, case"
                                class="w-full rounded-xl border-slate-300 text-xs font-mono {{ $editUnitId ? 'bg-slate-100' : '' }}">
                            @error('unitCode') <span class="text-rose-600 text-[11px]">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Display Name</label>
                            <input type="text" wire:model="unitName" placeholder="e.g. Kegs (50L Draft)"
                                class="w-full rounded-xl border-slate-300 text-xs">
                            @error('unitName') <span class="text-rose-600 text-[11px]">{{ $message }}</span> @enderror
                        </div>
                        <div class="grid grid-cols-2 gap-2">
                            <div>
                                <label class="block font-bold text-slate-700 mb-1">Short Symbol</label>
                                <input type="text" wire:model="unitSymbol" placeholder="keg" class="w-full rounded-xl border-slate-300 text-xs">
                            </div>
                            <div>
                                <label class="block font-bold text-slate-700 mb-1">Decimal Places</label>
                                <input type="number" min="0" max="3" wire:model="unitDecimalPlaces" class="w-full rounded-xl border-slate-300 text-xs font-mono">
                            </div>
                        </div>
                        <label class="flex items-center gap-2 text-slate-700 font-semibold">
                            <input type="checkbox" wire:model="unitIsActive" class="rounded border-slate-300 text-amber-600">
                            <span>Active</span>
                        </label>
                        <div class="flex gap-2 pt-2">
                            <button type="button" wire:click="saveUnit"
                                class="flex-1 py-2 px-3 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-extrabold cursor-pointer">
                                {{ $editUnitId ? 'Update Unit' : 'Add Unit' }}
                            </button>
                            @if ($editUnitId)
                                <button type="button" wire:click="resetUnitForm"
                                    class="py-2 px-3 rounded-xl bg-slate-100 text-slate-700 font-bold cursor-pointer">
                                    Cancel
                                </button>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="lg:col-span-2 bg-white rounded-2xl border border-slate-200 p-5">
                    <h3 class="text-sm font-extrabold text-slate-900 mb-3">Inventory &amp; Dispense Units</h3>
                    <table class="w-full text-xs text-left">
                        <thead class="border-b border-slate-200 text-slate-500 uppercase text-[10px]">
                            <tr>
                                <th class="py-2 pr-3">Code</th>
                                <th class="py-2 pr-3">Name</th>
                                <th class="py-2 pr-3">Symbol</th>
                                <th class="py-2 pr-3">Status</th>
                                <th class="py-2 text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($this->measurementUnits as $u)
                                <tr>
                                    <td class="py-2.5 pr-3 font-mono font-bold">{{ $u->code }}</td>
                                    <td class="py-2.5 pr-3 font-semibold">{{ $u->name }}</td>
                                    <td class="py-2.5 pr-3 font-mono">{{ $u->symbol }}</td>
                                    <td class="py-2.5 pr-3">{{ $u->is_active ? 'Active' : 'Inactive' }}</td>
                                    <td class="py-2.5 text-right">
                                        <button type="button" wire:click="editUnit({{ $u->id }})" class="text-amber-700 font-bold hover:underline cursor-pointer">Edit</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <!-- TAB 3: GST TAX SLABS -->
        @if ($activeTab === 'tax_slabs')
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
                <div class="bg-white rounded-2xl border border-slate-200 p-5 space-y-3">
                    <h3 class="text-sm font-extrabold text-slate-900">{{ $editSlabId ? 'Edit Tax Slab' : 'Add GST / Tax Slab' }}</h3>
                    <div class="space-y-3 text-xs">
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Tax Rate (%)</label>
                            <input type="number" step="0.01" min="0" max="100" wire:model="slabRate" placeholder="e.g. 18.00"
                                class="w-full rounded-xl border-slate-300 text-xs font-mono">
                            @error('slabRate') <span class="text-rose-600 text-[11px]">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Display Label</label>
                            <input type="text" wire:model="slabLabel" placeholder="e.g. 18% (Standard Club Services)"
                                class="w-full rounded-xl border-slate-300 text-xs">
                            @error('slabLabel') <span class="text-rose-600 text-[11px]">{{ $message }}</span> @enderror
                        </div>
                        <label class="flex items-center gap-2 text-slate-700 font-semibold">
                            <input type="checkbox" wire:model="slabIsActive" class="rounded border-slate-300 text-amber-600">
                            <span>Active</span>
                        </label>
                        <div class="flex gap-2 pt-2">
                            <button type="button" wire:click="saveTaxSlab"
                                class="flex-1 py-2 px-3 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-extrabold cursor-pointer">
                                {{ $editSlabId ? 'Update Slab' : 'Add Tax Slab' }}
                            </button>
                            @if ($editSlabId)
                                <button type="button" wire:click="resetTaxSlabForm"
                                    class="py-2 px-3 rounded-xl bg-slate-100 text-slate-700 font-bold cursor-pointer">
                                    Cancel
                                </button>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="lg:col-span-2 bg-white rounded-2xl border border-slate-200 p-5">
                    <h3 class="text-sm font-extrabold text-slate-900 mb-3">Configured GST / Tax Slabs</h3>
                    <table class="w-full text-xs text-left">
                        <thead class="border-b border-slate-200 text-slate-500 uppercase text-[10px]">
                            <tr>
                                <th class="py-2 pr-3">Rate %</th>
                                <th class="py-2 pr-3">Label</th>
                                <th class="py-2 pr-3">Status</th>
                                <th class="py-2 text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($this->taxSlabs as $s)
                                <tr>
                                    <td class="py-2.5 pr-3 font-mono font-bold">{{ number_format((float) $s->rate_percent, 2) }}%</td>
                                    <td class="py-2.5 pr-3 font-semibold">{{ $s->label }}</td>
                                    <td class="py-2.5 pr-3">{{ $s->is_active ? 'Active' : 'Inactive' }}</td>
                                    <td class="py-2.5 text-right">
                                        <button type="button" wire:click="editTaxSlab({{ $s->id }})" class="text-amber-700 font-bold hover:underline cursor-pointer">Edit</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <!-- TAB 4: CHECKLISTS, MEMBER LISTS & HALL PRESETS -->
        @if ($activeTab === 'club_lists')
            <div class="bg-white rounded-2xl border border-slate-200 p-6 space-y-6">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-5 text-xs">
                    <div>
                        <label class="block font-extrabold text-slate-800 mb-1">Housekeeping Inspection Checklist (1 item per line)</label>
                        <textarea rows="5" wire:model="housekeepingChecklistText" class="w-full rounded-xl border-slate-300 text-xs"></textarea>
                    </div>
                    <div>
                        <label class="block font-extrabold text-slate-800 mb-1">Managing Committee Portfolios (1 role per line)</label>
                        <textarea rows="5" wire:model="committeeRolesText" class="w-full rounded-xl border-slate-300 text-xs"></textarea>
                    </div>
                    <div>
                        <label class="block font-extrabold text-slate-800 mb-1">Member Salutations / Titles (1 per line)</label>
                        <textarea rows="4" wire:model="memberTitlesText" class="w-full rounded-xl border-slate-300 text-xs"></textarea>
                    </div>
                    <div>
                        <label class="block font-extrabold text-slate-800 mb-1">Accepted KYC ID Proof Types (1 per line)</label>
                        <textarea rows="4" wire:model="idProofTypesText" class="w-full rounded-xl border-slate-300 text-xs"></textarea>
                    </div>
                    <div>
                        <label class="block font-extrabold text-slate-800 mb-1">Dependent Relationship Types (1 per line)</label>
                        <textarea rows="3" wire:model="dependentRelationsText" class="w-full rounded-xl border-slate-300 text-xs"></textarea>
                    </div>
                    <div>
                        <label class="block font-extrabold text-slate-800 mb-1">Accommodation / Room Rack Title Override (Optional)</label>
                        <input type="text" wire:model="roomRackLabel" placeholder="Leave blank to auto-detect from active rooms (e.g. Guest Rooms (201–212))"
                            class="w-full rounded-xl border-slate-300 text-xs">
                        <p class="text-[11px] text-slate-500 mt-1">Auto-detects room codes when left empty.</p>
                    </div>
                </div>

                <div class="border-t border-slate-200 pt-5 space-y-3 text-xs">
                    <h4 class="font-extrabold text-slate-900">Banquet Hall Standard Session Timings</h4>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 space-y-2">
                            <div class="font-bold text-slate-700">Morning Session</div>
                            <input type="text" wire:model="morningLabel" class="w-full rounded-lg border-slate-300 text-xs">
                            <div class="grid grid-cols-2 gap-2">
                                <input type="time" wire:model="morningStart" class="rounded-lg border-slate-300 text-xs font-mono">
                                <input type="time" wire:model="morningEnd" class="rounded-lg border-slate-300 text-xs font-mono">
                            </div>
                        </div>
                        <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 space-y-2">
                            <div class="font-bold text-slate-700">Evening Session</div>
                            <input type="text" wire:model="eveningLabel" class="w-full rounded-lg border-slate-300 text-xs">
                            <div class="grid grid-cols-2 gap-2">
                                <input type="time" wire:model="eveningStart" class="rounded-lg border-slate-300 text-xs font-mono">
                                <input type="time" wire:model="eveningEnd" class="rounded-lg border-slate-300 text-xs font-mono">
                            </div>
                        </div>
                        <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 space-y-2">
                            <div class="font-bold text-slate-700">Full-Day Session</div>
                            <input type="text" wire:model="fullDayLabel" class="w-full rounded-lg border-slate-300 text-xs">
                            <div class="grid grid-cols-2 gap-2">
                                <input type="time" wire:model="fullDayStart" class="rounded-lg border-slate-300 text-xs font-mono">
                                <input type="time" wire:model="fullDayEnd" class="rounded-lg border-slate-300 text-xs font-mono">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="flex justify-end">
                    <button type="button" wire:click="saveClubLists"
                        class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-extrabold cursor-pointer">
                        Save Club Lists &amp; Presets
                    </button>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
