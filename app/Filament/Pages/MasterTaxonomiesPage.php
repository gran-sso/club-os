<?php

namespace App\Filament\Pages;

use App\Domain\Inventory\Models\MeasurementUnit;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Tariff\Models\Department;
use App\Domain\Tariff\Models\TaxSlab;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

class MasterTaxonomiesPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|\UnitEnum|null $navigationGroup = 'Club Master Setup';

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationLabel = 'Departments & Taxonomies';

    protected static ?string $title = 'Departments, Units, Tax Slabs & Club Lists';

    protected static ?string $slug = 'master-taxonomies';

    protected string $view = 'filament.pages.master-taxonomies';

    public string $activeTab = 'departments';

    // Department form
    public ?int $editDeptId = null;
    public string $deptCode = '';
    public string $deptName = '';
    public int $deptSortOrder = 20;
    public bool $deptIsPosMenu = false;
    public bool $deptIsActive = true;

    // Measurement Unit form
    public ?int $editUnitId = null;
    public string $unitCode = '';
    public string $unitName = '';
    public string $unitSymbol = '';
    public int $unitDecimalPlaces = 2;
    public int $unitSortOrder = 20;
    public bool $unitIsActive = true;

    // Tax Slab form
    public ?int $editSlabId = null;
    public string $slabRate = '';
    public string $slabLabel = '';
    public int $slabSortOrder = 20;
    public bool $slabIsActive = true;

    // Dynamic Operational Lists & Presets (Interactive Item/Chip Builders)
    public array $checklistItems = [];
    public string $newChecklistItem = '';

    public array $committeeRoles = [];
    public string $newCommitteeRole = '';

    public array $memberTitles = [];
    public string $newMemberTitle = '';

    public array $idProofTypes = [];
    public string $newIdProofType = '';

    public array $dependentRelations = [];
    public string $newDependentRelation = '';

    public string $roomRackLabel = '';

    // Hall Session Presets
    public string $morningLabel = 'Morning Function';
    public string $morningStart = '09:00';
    public string $morningEnd = '14:00';
    public string $eveningLabel = 'Evening Reception';
    public string $eveningStart = '16:00';
    public string $eveningEnd = '22:00';
    public string $fullDayLabel = 'Full-Day Banquet';
    public string $fullDayStart = '09:00';
    public string $fullDayEnd = '22:00';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return (bool) ($user && $user->hasAnyClubPermission(['settings.manage', 'tariffs.manage', 'stock.manage']));
    }

    public function mount(): void
    {
        $this->loadLists();
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['departments', 'units', 'tax_slabs', 'club_lists'], true)) {
            $this->activeTab = $tab;
        }
    }

    public function getDepartmentsProperty()
    {
        return Department::orderBy('sort_order')->orderBy('name')->get();
    }

    public function getMeasurementUnitsProperty()
    {
        return MeasurementUnit::orderBy('sort_order')->orderBy('name')->get();
    }

    public function getTaxSlabsProperty()
    {
        return TaxSlab::orderBy('sort_order')->orderBy('rate_percent')->get();
    }

    public function editDepartment(int $id): void
    {
        $dept = Department::findOrFail($id);
        $this->editDeptId = $dept->id;
        $this->deptCode = $dept->code;
        $this->deptName = $dept->name;
        $this->deptSortOrder = (int) ($dept->sort_order ?? 10);
        $this->deptIsPosMenu = (bool) ($dept->is_pos_menu ?? false);
        $this->deptIsActive = (bool) $dept->is_active;
    }

    public function resetDepartmentForm(): void
    {
        $this->editDeptId = null;
        $this->deptCode = '';
        $this->deptName = '';
        $this->deptSortOrder = 20;
        $this->deptIsPosMenu = false;
        $this->deptIsActive = true;
    }

    public function saveDepartment(): void
    {
        $cleanCode = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9_]+/', '_', $this->deptCode), '_'));
        $this->deptCode = $cleanCode;

        $this->validate([
            'deptCode' => 'required|string|max:32',
            'deptName' => 'required|string|max:100',
            'deptSortOrder' => 'required|integer|min:0|max:999',
        ]);

        if ($this->editDeptId) {
            $dept = Department::findOrFail($this->editDeptId);
            $dept->update([
                'code' => $dept->is_system ? $dept->code : $cleanCode,
                'name' => trim($this->deptName),
                'sort_order' => $this->deptSortOrder,
                'is_pos_menu' => $this->deptIsPosMenu,
                'is_active' => $dept->is_system ? true : $this->deptIsActive,
            ]);
            Notification::make()->title('Department Updated')->success()->send();
        } else {
            if (Department::where('code', $cleanCode)->exists()) {
                $this->addError('deptCode', "Department code '{$cleanCode}' already exists.");
                return;
            }
            Department::create([
                'code' => $cleanCode,
                'name' => trim($this->deptName),
                'sort_order' => $this->deptSortOrder,
                'is_pos_menu' => $this->deptIsPosMenu,
                'is_active' => $this->deptIsActive,
                'is_system' => false,
            ]);
            Notification::make()->title('Department Created')->success()->send();
        }

        $this->resetDepartmentForm();
    }

    public function editUnit(int $id): void
    {
        $unit = MeasurementUnit::findOrFail($id);
        $this->editUnitId = $unit->id;
        $this->unitCode = $unit->code;
        $this->unitName = $unit->name;
        $this->unitSymbol = (string) ($unit->symbol ?? $unit->code);
        $this->unitDecimalPlaces = (int) $unit->decimal_places;
        $this->unitSortOrder = (int) $unit->sort_order;
        $this->unitIsActive = (bool) $unit->is_active;
    }

    public function resetUnitForm(): void
    {
        $this->editUnitId = null;
        $this->unitCode = '';
        $this->unitName = '';
        $this->unitSymbol = '';
        $this->unitDecimalPlaces = 2;
        $this->unitSortOrder = 20;
        $this->unitIsActive = true;
    }

    public function saveUnit(): void
    {
        $cleanCode = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9_]+/', '_', $this->unitCode), '_'));
        $this->unitCode = $cleanCode;

        $this->validate([
            'unitCode' => 'required|string|max:24',
            'unitName' => 'required|string|max:80',
            'unitSymbol' => 'nullable|string|max:20',
            'unitDecimalPlaces' => 'required|integer|min:0|max:3',
            'unitSortOrder' => 'required|integer|min:0|max:999',
        ]);

        if ($this->editUnitId) {
            $unit = MeasurementUnit::findOrFail($this->editUnitId);
            $unit->update([
                'name' => trim($this->unitName),
                'symbol' => trim($this->unitSymbol) !== '' ? trim($this->unitSymbol) : $unit->code,
                'decimal_places' => $this->unitDecimalPlaces,
                'sort_order' => $this->unitSortOrder,
                'is_active' => $this->unitIsActive,
            ]);
            Notification::make()->title('Measurement Unit Updated')->success()->send();
        } else {
            if (MeasurementUnit::where('code', $cleanCode)->exists()) {
                $this->addError('unitCode', "Unit code '{$cleanCode}' already exists.");
                return;
            }
            MeasurementUnit::create([
                'code' => $cleanCode,
                'name' => trim($this->unitName),
                'symbol' => trim($this->unitSymbol) !== '' ? trim($this->unitSymbol) : $cleanCode,
                'decimal_places' => $this->unitDecimalPlaces,
                'sort_order' => $this->unitSortOrder,
                'is_active' => $this->unitIsActive,
            ]);
            Notification::make()->title('Measurement Unit Added')->success()->send();
        }

        $this->resetUnitForm();
    }

    public function editTaxSlab(int $id): void
    {
        $slab = TaxSlab::findOrFail($id);
        $this->editSlabId = $slab->id;
        $this->slabRate = number_format((float) $slab->rate_percent, 2, '.', '');
        $this->slabLabel = $slab->label;
        $this->slabSortOrder = (int) $slab->sort_order;
        $this->slabIsActive = (bool) $slab->is_active;
    }

    public function resetTaxSlabForm(): void
    {
        $this->editSlabId = null;
        $this->slabRate = '';
        $this->slabLabel = '';
        $this->slabSortOrder = 20;
        $this->slabIsActive = true;
    }

    public function saveTaxSlab(): void
    {
        $this->validate([
            'slabRate' => 'required|numeric|min:0|max:100',
            'slabLabel' => 'required|string|max:120',
            'slabSortOrder' => 'required|integer|min:0|max:999',
        ]);

        $rate = round((float) $this->slabRate, 2);

        if ($this->editSlabId) {
            $slab = TaxSlab::findOrFail($this->editSlabId);
            $slab->update([
                'rate_percent' => $rate,
                'label' => trim($this->slabLabel),
                'sort_order' => $this->slabSortOrder,
                'is_active' => $this->slabIsActive,
            ]);
            Notification::make()->title('GST Slab Updated')->success()->send();
        } else {
            if (TaxSlab::where('rate_percent', $rate)->exists()) {
                $this->addError('slabRate', "GST rate {$rate}% already exists.");
                return;
            }
            TaxSlab::create([
                'rate_percent' => $rate,
                'label' => trim($this->slabLabel),
                'sort_order' => $this->slabSortOrder,
                'is_active' => $this->slabIsActive,
            ]);
            Notification::make()->title('GST Slab Added')->success()->send();
        }

        $this->resetTaxSlabForm();
    }

    /**
     * @return array<string, array{prop: string, input: string, label: string, defaults: callable}>
     */
    private function listRegistry(): array
    {
        return [
            'checklist' => [
                'prop' => 'checklistItems',
                'input' => 'newChecklistItem',
                'label' => 'Housekeeping Inspection Checklist',
                'defaults' => fn (): array => [
                    'Bed Linen & Pillowcases Changed',
                    'Bathroom Sanitized & Disinfected',
                    'Towels, Soap & Toiletries Restocked',
                    'AC, Lights & Amenities Inspected',
                ],
            ],
            'committee' => [
                'prop' => 'committeeRoles',
                'input' => 'newCommitteeRole',
                'label' => 'Managing Committee Portfolios',
                'defaults' => fn (): array => [
                    'President',
                    'Vice President',
                    'Hon. Secretary',
                    'Treasurer',
                    'Managing Committee Member',
                    'Sports Committee Convenor',
                    'Bar Committee Convenor',
                    'Entertainment Committee Convenor',
                    'Past President',
                ],
            ],
            'titles' => [
                'prop' => 'memberTitles',
                'input' => 'newMemberTitle',
                'label' => 'Member Salutations / Titles',
                'defaults' => fn (): array => ['Dr.', 'Adv.', 'Justice', 'Er.', 'Col.', 'Prof.', 'Capt.', 'Shri.', 'Smt.', 'Ms.', 'Mr.'],
            ],
            'id_proofs' => [
                'prop' => 'idProofTypes',
                'input' => 'newIdProofType',
                'label' => 'Accepted KYC ID Proof Types',
                'defaults' => fn (): array => ['Aadhaar Card', 'Passport', 'Driving Licence', 'Voter ID Card', 'PAN Card'],
            ],
            'relations' => [
                'prop' => 'dependentRelations',
                'input' => 'newDependentRelation',
                'label' => 'Dependent Relationship Types',
                'defaults' => fn (): array => ['Spouse', 'Child', 'Parent'],
            ],
        ];
    }

    public function addListItem(string $listKey): void
    {
        $meta = $this->listRegistry()[$listKey] ?? null;
        if (! $meta) {
            return;
        }

        $inputProp = $meta['input'];
        $arrayProp = $meta['prop'];
        $value = trim((string) $this->{$inputProp});

        if ($value === '') {
            return;
        }

        $items = $this->{$arrayProp};
        $exists = collect($items)->contains(fn ($v) => mb_strtolower((string) $v) === mb_strtolower($value));
        if (! $exists) {
            $items[] = $value;
            $this->{$arrayProp} = array_values($items);
        }

        $this->{$inputProp} = '';
    }

    public function removeListItem(string $listKey, int $index): void
    {
        $meta = $this->listRegistry()[$listKey] ?? null;
        if (! $meta) {
            return;
        }

        $arrayProp = $meta['prop'];
        $items = $this->{$arrayProp};
        if (count($items) <= 1) {
            Notification::make()
                ->title('Cannot Remove Last Item')
                ->body("{$meta['label']} must keep at least one item.")
                ->warning()
                ->send();

            return;
        }

        unset($items[$index]);
        $this->{$arrayProp} = array_values($items);
    }

    public function moveListItem(string $listKey, int $index, int $direction): void
    {
        $meta = $this->listRegistry()[$listKey] ?? null;
        if (! $meta) {
            return;
        }

        $arrayProp = $meta['prop'];
        $items = array_values($this->{$arrayProp});
        $targetIndex = $index + $direction;

        if (! isset($items[$index]) || ! isset($items[$targetIndex])) {
            return;
        }

        [$items[$index], $items[$targetIndex]] = [$items[$targetIndex], $items[$index]];
        $this->{$arrayProp} = $items;
    }

    public function resetListDefault(string $listKey): void
    {
        $meta = $this->listRegistry()[$listKey] ?? null;
        if (! $meta) {
            return;
        }

        $this->{$meta['prop']} = ($meta['defaults'])();
    }

    public function loadLists(): void
    {
        $this->checklistItems = SystemSetting::housekeepingChecklist();
        $this->committeeRoles = array_values(SystemSetting::memberCommitteeRoles());
        $this->memberTitles = array_values(SystemSetting::memberTitles());
        $this->idProofTypes = array_values(SystemSetting::memberIdProofTypes());
        $this->dependentRelations = array_values(SystemSetting::dependentRelations());
        $this->roomRackLabel = (string) SystemSetting::get('room_rack_label', '');

        $presets = SystemSetting::hallSessionPresets();
        $this->morningLabel = $presets['morning']['label'];
        $this->morningStart = $presets['morning']['start_time'];
        $this->morningEnd = $presets['morning']['end_time'];
        $this->eveningLabel = $presets['evening']['label'];
        $this->eveningStart = $presets['evening']['start_time'];
        $this->eveningEnd = $presets['evening']['end_time'];
        $this->fullDayLabel = $presets['full_day']['label'];
        $this->fullDayStart = $presets['full_day']['start_time'];
        $this->fullDayEnd = $presets['full_day']['end_time'];
    }

    public function saveClubLists(): void
    {
        $cleanList = fn (array $items): array => array_values(array_unique(array_filter(
            array_map(fn ($v) => trim((string) $v), $items),
            fn ($v) => $v !== ''
        )));

        $checklist = $cleanList($this->checklistItems);
        $committees = $cleanList($this->committeeRoles);
        $titles = $cleanList($this->memberTitles);
        $idProofs = $cleanList($this->idProofTypes);
        $relations = $cleanList($this->dependentRelations);

        if (empty($checklist) || empty($committees) || empty($titles) || empty($idProofs) || empty($relations)) {
            Notification::make()
                ->title('Invalid List')
                ->body('Each operational list must contain at least one item.')
                ->danger()
                ->send();

            return;
        }

        $this->checklistItems = $checklist;
        $this->committeeRoles = $committees;
        $this->memberTitles = $titles;
        $this->idProofTypes = $idProofs;
        $this->dependentRelations = $relations;

        SystemSetting::setJsonList('housekeeping_checklist_items', $checklist, 'taxonomies');
        SystemSetting::setJsonList('member_committee_roles', $committees, 'taxonomies');
        SystemSetting::setJsonList('member_titles', $titles, 'taxonomies');
        SystemSetting::setJsonList('member_id_proof_types', $idProofs, 'taxonomies');
        SystemSetting::setJsonList('dependent_relation_types', $relations, 'taxonomies');
        SystemSetting::set('room_rack_label', trim($this->roomRackLabel) !== '' ? trim($this->roomRackLabel) : null, 'taxonomies');

        $presets = [
            'morning' => [
                'label' => Str::limit(trim($this->morningLabel) ?: 'Morning Function', 60, ''),
                'start_time' => $this->morningStart ?: '09:00',
                'end_time' => $this->morningEnd ?: '14:00',
            ],
            'evening' => [
                'label' => Str::limit(trim($this->eveningLabel) ?: 'Evening Reception', 60, ''),
                'start_time' => $this->eveningStart ?: '16:00',
                'end_time' => $this->eveningEnd ?: '22:00',
            ],
            'full_day' => [
                'label' => Str::limit(trim($this->fullDayLabel) ?: 'Full-Day Banquet', 60, ''),
                'start_time' => $this->fullDayStart ?: '09:00',
                'end_time' => $this->fullDayEnd ?: '22:00',
            ],
        ];
        SystemSetting::set('hall_session_presets', json_encode($presets, JSON_UNESCAPED_UNICODE), 'taxonomies');

        Notification::make()
            ->title('Club Taxonomies & Operational Lists Saved')
            ->body('Housekeeping checklists, member dropdowns, room labels, and hall session presets are now live.')
            ->success()
            ->send();
    }
}
