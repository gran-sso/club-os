<?php

namespace Tests\Feature;

use App\Domain\Facility\Models\HallBooking;
use App\Domain\Facility\Services\HallBookingService;
use App\Domain\Finance\Services\FinancialReportService;
use App\Domain\Integrations\Adapters\ThermalReceiptPrinter;
use App\Domain\Inventory\Models\InventoryCategory;
use App\Domain\Inventory\Models\InventoryItem;
use App\Domain\Inventory\Models\MeasurementUnit;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Tariff\Models\Department;
use App\Domain\Tariff\Models\Facility;
use App\Domain\Tariff\Models\Tariff;
use App\Domain\Tariff\Models\TaxSlab;
use App\Filament\Pages\CourtSchedulePage;
use App\Filament\Pages\MasterTaxonomiesPage;
use App\Models\User;
use Database\Seeders\ProductionBootstrapSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MasterTaxonomiesAndDynamicConfigTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $manager;
    protected User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->admin = User::where('email', 'admin@malabarclub.local')->firstOrFail();
        $this->manager = User::where('email', 'manager@malabarclub.local')->firstOrFail();
        $this->cashier = User::where('email', 'cashier1@malabarclub.local')->firstOrFail();
    }

    public function test_inventory_categories_are_dynamic_and_drive_excise_register(): void
    {
        $this->actingAs($this->cashier)->get('/admin/inventory-categories')->assertStatus(403);
        $this->actingAs($this->manager)->get('/admin/inventory-categories')->assertStatus(200);

        $category = InventoryCategory::create([
            'code' => 'craft_spirits',
            'name' => 'Craft Spirits & Artisanal Gin',
            'department_code' => 'bar',
            'is_excise_applicable' => true,
            'default_unit' => 'ml',
            'sort_order' => 15,
            'is_active' => true,
        ]);

        $this->assertArrayHasKey('craft_spirits', InventoryCategory::optionsMap());
        $this->assertTrue(InventoryCategory::isExciseCode('craft_spirits'));

        $item = InventoryItem::create([
            'sku' => 'GIN-CRAFT-750',
            'name' => 'Malabar Botanical Craft Gin',
            'department_code' => 'bar',
            'category' => $category->code,
            'excise_category' => 'imfl',
            'base_unit' => 'ml',
            'bottle_size_ml' => 750,
            'current_stock_qty' => 1500,
            'current_avg_cost_paise' => 250,
            'reorder_level' => 750,
            'is_active' => true,
        ]);

        $report = app(FinancialReportService::class)->getKeralaExciseRegister(now()->toDateString(), now()->toDateString());
        $names = collect($report['items'])->pluck('name')->all();
        $this->assertContains('Malabar Botanical Craft Gin', $names);
        $this->assertNotNull($item->id);
    }

    public function test_master_taxonomies_page_manages_departments_units_tax_slabs_and_lists(): void
    {
        $this->actingAs($this->cashier)->get('/admin/master-taxonomies')->assertStatus(403);
        $this->actingAs($this->admin)->get('/admin/master-taxonomies')->assertStatus(200);

        Livewire::actingAs($this->admin)
            ->test(MasterTaxonomiesPage::class)
            ->set('deptCode', 'bakery_cafe')
            ->set('deptName', 'Artisan Bakery & Cafe')
            ->set('deptIsPosMenu', true)
            ->call('saveDepartment')
            ->assertHasNoErrors()
            ->set('activeTab', 'units')
            ->set('unitCode', 'keg_50l')
            ->set('unitName', '50L Draft Kegs')
            ->set('unitSymbol', 'keg')
            ->call('saveUnit')
            ->assertHasNoErrors()
            ->set('activeTab', 'tax_slabs')
            ->set('slabRate', '3.00')
            ->set('slabLabel', '3% (Special Club Levy)')
            ->call('saveTaxSlab')
            ->assertHasNoErrors()
            ->set('activeTab', 'club_lists')
            ->set('checklistItems', ['Change Bed Linen', 'Sanitize Suite', 'Check Mini Bar'])
            ->set('newChecklistItem', 'Inspect AC & Coffee Tray')
            ->call('addListItem', 'checklist')
            ->call('removeListItem', 'checklist', 1)
            ->set('newCommitteeRole', 'Golf Captain')
            ->call('addListItem', 'committee')
            ->set('morningLabel', 'Morning Brunch Slot')
            ->set('morningStart', '08:30')
            ->set('morningEnd', '13:30')
            ->call('saveClubLists')
            ->assertHasNoErrors();

        $this->assertArrayHasKey('bakery_cafe', Department::optionsMap());
        $this->assertContains('bakery_cafe', Department::posMenuCodes());
        $this->assertArrayHasKey('keg_50l', MeasurementUnit::optionsMap());
        $this->assertArrayHasKey('3.00', TaxSlab::optionsMap());
        $this->assertSame(['Change Bed Linen', 'Check Mini Bar', 'Inspect AC & Coffee Tray'], SystemSetting::housekeepingChecklist());
        $this->assertArrayHasKey('Golf Captain', SystemSetting::memberCommitteeRoles());

        $window = app(HallBookingService::class)->resolveSessionWindow(HallBooking::SESSION_MORNING);
        $this->assertSame('08:30:00', $window['start_time']);
        $this->assertSame('13:30:00', $window['end_time']);
    }

    public function test_court_schedule_uses_configured_opening_hours_and_advance_window(): void
    {
        SystemSetting::set('court_opening_time', '07:00', 'facilities');
        SystemSetting::set('court_closing_time', '19:00', 'facilities');
        SystemSetting::set('court_advance_booking_days', '3', 'facilities');

        $slots = Facility::courtHourlySlots();
        $this->assertCount(12, $slots);
        $this->assertSame(['07:00', '08:00'], $slots[0]);
        $this->assertSame(['18:00', '19:00'], $slots[count($slots) - 1]);

        $component = Livewire::actingAs($this->admin)
            ->test(CourtSchedulePage::class);

        $slotsData = $component->get('slotsData');
        $this->assertCount(12, $slotsData);
        $this->assertSame('07:00', $slotsData[0]['start_time']);

        // Date beyond advance limit (4 days out when cap is 3 days) should not open modal
        $component
            ->set('selectedDate', now()->addDays(4)->toDateString())
            ->call('openBookModal', '10:00', '11:00')
            ->assertSet('showBookModal', false);
    }

    public function test_room_rack_label_and_guest_pass_options_are_dynamic(): void
    {
        $this->assertSame('Guest Rooms (101–105)', Facility::roomRackLabel());

        Facility::where('type', 'room')->delete();
        Facility::create(['code' => 'ROOM-201', 'name' => 'Suite 201', 'type' => 'room', 'capacity' => 2, 'is_active' => true]);
        Facility::create(['code' => 'ROOM-208', 'name' => 'Suite 208', 'type' => 'room', 'capacity' => 2, 'is_active' => true]);

        $this->assertSame('Guest Rooms (201–208)', Facility::roomRackLabel());

        $barTariff = Tariff::where('code', 'GUEST-BAR-ENTRY')->firstOrFail();
        $barTariff->update(['rate_paise' => 50000, 'tax_percent' => 18.00]);

        $options = Facility::guestPassOptions();
        $this->assertStringContainsString('590', $options['bar_card_room']);
    }

    public function test_live_club_branding_reflects_across_views_and_printer(): void
    {
        SystemSetting::set('club_name', 'Regency Club', 'identity');
        SystemSetting::set('club_address', 'Residency Road, Thrissur, Kerala', 'identity');

        $this->assertSame('Regency Club', SystemSetting::clubName());
        $this->assertSame('RC', SystemSetting::clubShortName());

        $loginHtml = $this->get('/login')->assertStatus(200)->getContent();
        $this->assertStringContainsString('Regency Club', $loginHtml);

        $adminHtml = $this->actingAs($this->admin)->get('/admin/financial-reports')->assertStatus(200)->getContent();
        $this->assertStringContainsString('Regency Club', $adminHtml);
        $this->assertStringContainsString('Residency Road, Thrissur, Kerala', $adminHtml);

        $ot = app(ThermalReceiptPrinter::class)->render80mmOrderTicket(
            [['name' => 'Filter Coffee', 'quantity' => 2]],
            'Ramesh Menon',
        );
        $this->assertStringContainsString('Regency Club', $ot);
    }
}
