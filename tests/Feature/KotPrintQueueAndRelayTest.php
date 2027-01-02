<?php

namespace Tests\Feature;

use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Models\KotPrintJob;
use App\Domain\Billing\Models\PrinterStation;
use App\Domain\Billing\Services\KotPrintService;
use App\Domain\Billing\Services\ShiftService;
use App\Domain\Membership\Models\Member;
use App\Domain\Tariff\Models\Tariff;
use App\Filament\Pages\SystemSettingsPage;
use App\Livewire\Kitchen\KitchenKotDisplay;
use App\Livewire\Waiter\WaiterOrderApp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class KotPrintQueueAndRelayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_mixed_food_and_bar_order_splits_into_kitchen_kot_and_bar_bot_with_escpos_and_relay_api(): void
    {
        $admin = User::where('email', 'admin@malabarclub.local')->firstOrFail();
        $cashier = User::where('email', 'cashier1@malabarclub.com')->firstOrFail();
        $barCounter = Counter::where('code', 'COUNTER-2')->firstOrFail();
        app(ShiftService::class)->openShift($barCounter->id, $cashier->id, 200000, 'Bar Table Shift');

        // Configure Kitchen as LAN IP:9100 and Bar as USB/OS Spooler via SystemSettingsPage
        $kitchenStation = PrinterStation::where('code', 'kitchen_kot')->firstOrFail();
        $barStation = PrinterStation::where('code', 'bar_bot')->firstOrFail();

        $kitchenStation->update([
            'connection_mode' => PrinterStation::MODE_LAN_ESCPOS,
            'printer_ip' => '192.168.1.50',
            'printer_port' => 9100,
        ]);
        $barStation->update([
            'connection_mode' => PrinterStation::MODE_OS_SPOOLER,
            'os_printer_name' => 'BAR_USB_TM82',
        ]);

        $token = app(KotPrintService::class)->getOrCreateRelayToken();

        $waiterUser = User::create([
            'name' => 'Arjun Steward',
            'email' => 'waiter.kot@malabarclub.com',
            'password' => Hash::make('Waiter@123'),
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $waiterUser->assignRole('waiter');

        $foodTariff = Tariff::firstOrCreate(
            ['code' => 'FOOD-KOT-ROAST'],
            [
                'department_code' => 'food',
                'name' => 'Chicken Pepper Roast',
                'rate_paise' => 32000,
                'tax_percent' => 5.00,
                'effective_from' => now()->toDateString(),
                'is_active' => true,
            ]
        );
        $barTariff = Tariff::firstOrCreate(
            ['code' => 'BAR-BOT-LAGER'],
            [
                'department_code' => 'bar',
                'name' => 'Kingfisher Pint',
                'rate_paise' => 25000,
                'tax_percent' => 0.00,
                'effective_from' => now()->toDateString(),
                'is_active' => true,
            ]
        );

        $member = Member::firstOrFail();

        // Waiter sends mixed Food + Bar Order Ticket
        Livewire::actingAs($waiterUser)
            ->test(WaiterOrderApp::class)
            ->call('selectTable', 'Table 5')
            ->call('selectMember', $member->id)
            ->call('addItemToCart', $foodTariff->id)
            ->call('addItemToCart', $barTariff->id)
            ->call('sendOrderTicket')
            ->assertSet('lastOtRound', 1);

        $kotJob = KotPrintJob::where('ticket_type', 'kot')->first();
        $botJob = KotPrintJob::where('ticket_type', 'bot')->first();

        $this->assertNotNull($kotJob);
        $this->assertNotNull($botJob);
        $this->assertEquals('queued', $kotJob->print_status);
        $this->assertEquals('queued', $botJob->print_status);
        $this->assertCount(1, $kotJob->items);
        $this->assertEquals('Chicken Pepper Roast', $kotJob->items[0]['name']);
        $this->assertCount(1, $botJob->items);
        $this->assertEquals('Kingfisher Pint', $botJob->items[0]['name']);

        // Verify ESC/POS binary bytes contain init & cut sequences
        $escposBytes = base64_decode((string) $kotJob->escpos_base64, true);
        $this->assertNotFalse($escposBytes);
        $this->assertStringContainsString("\x1B@", $escposBytes);
        $this->assertStringContainsString("\x1DV\x42\x00", $escposBytes);
        $this->assertStringContainsString('KITCHEN ORDER TICKET (KOT)', $escposBytes);

        // Unauthorized relay call is blocked (401)
        $this->getJson('/api/integrations/print-relay/pending')->assertUnauthorized();

        // Counter PC Relay pulls pending jobs
        $pull = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/integrations/print-relay/pending')
            ->assertOk()
            ->json();

        $this->assertCount(2, $pull['jobs']);
        $this->assertNotNull($kitchenStation->fresh()->last_heartbeat_at);
        $this->assertTrue($kitchenStation->fresh()->isRelayOnline());

        // Ack Kitchen KOT printed, fail Bar BOT once (retries back to queued)
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/integrations/print-relay/ack', [
                'job_id' => $kotJob->id,
                'status' => 'printed',
            ])
            ->assertOk()
            ->assertJsonPath('print_status', 'printed');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/integrations/print-relay/ack', [
                'job_id' => $botJob->id,
                'status' => 'failed',
                'error_message' => 'USB cable disconnected',
            ])
            ->assertOk()
            ->assertJsonPath('print_status', 'queued');

        $this->assertEquals('printed', $kotJob->fresh()->print_status);
        $this->assertNotNull($kotJob->fresh()->printed_at);
        $this->assertEquals('USB cable disconnected', $barStation->fresh()->last_error);

        // Test Printer test job & token regeneration in SystemSettingsPage
        $this->actingAs($admin, 'web');
        Livewire::test(SystemSettingsPage::class)
            ->call('sendPrinterTestPrint', $kitchenStation->id)
            ->call('regeneratePrintRelayToken');

        $this->assertEquals(2, KotPrintJob::where('ticket_type', 'kot')->count());
    }

    public function test_kitchen_kot_display_renders_updates_prep_status_and_triggers_browser_fallback_print(): void
    {
        $kitchenStation = PrinterStation::where('code', 'kitchen_kot')->firstOrFail();
        $job = app(KotPrintService::class)->sendTestPrint($kitchenStation);

        $waiterUser = User::create([
            'name' => 'Kitchen Bearer',
            'email' => 'bearer.kds@malabarclub.com',
            'password' => Hash::make('Waiter@123'),
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $waiterUser->assignRole('waiter');

        $receptionOnly = User::create([
            'name' => 'Reception No Kitchen',
            'email' => 'recep.nokds@malabarclub.com',
            'password' => Hash::make('Pass@123'),
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $receptionOnly->assignRole('reception');

        $this->flushSession();
        $this->actingAs($receptionOnly, 'web')->get(route('kitchen.kot'))->assertForbidden();

        $this->flushSession();
        $this->actingAs($waiterUser, 'web')->get(route('kitchen.kot'))->assertOk();

        Livewire::actingAs($waiterUser)
            ->test(KitchenKotDisplay::class)
            ->assertSee($job->job_number)
            ->call('setPrepStatus', $job->id, 'preparing')
            ->call('setPrepStatus', $job->id, 'ready')
            ->call('printJobFromBrowser', $job->id)
            ->assertDispatched('trigger-kot-browser-print');

        $fresh = $job->fresh();
        $this->assertEquals('ready', $fresh->prep_status);
        $this->assertNotNull($fresh->prepared_at);
        $this->assertEquals('printed', $fresh->print_status);
    }
}
