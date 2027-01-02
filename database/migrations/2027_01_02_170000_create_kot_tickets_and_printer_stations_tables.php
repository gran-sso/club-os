<?php

use App\Domain\Shared\Security\ClubPermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('printer_stations')) {
            Schema::create('printer_stations', function (Blueprint $table) {
                $table->id();
                $table->string('code', 40)->unique();
                $table->string('name', 120);
                $table->string('station_type', 24)->default('kot'); // kot, bot, receipt
                $table->json('department_codes')->nullable();
                $table->string('connection_mode', 32)->default('browser_kiosk'); // browser_kiosk, lan_escpos, os_spooler
                $table->string('printer_ip', 64)->nullable();
                $table->unsignedInteger('printer_port')->default(9100);
                $table->string('os_printer_name', 150)->nullable();
                $table->unsignedSmallInteger('paper_width_mm')->default(80);
                $table->unsignedTinyInteger('copies')->default(1);
                $table->boolean('beep_on_print')->default(true);
                $table->boolean('auto_cut')->default(true);
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_heartbeat_at')->nullable();
                $table->string('last_error', 255)->nullable();
                $table->timestamps();
            });

            DB::table('printer_stations')->insert([
                [
                    'code' => 'kitchen_kot',
                    'name' => 'In-House Kitchen Printer (KOT)',
                    'station_type' => 'kot',
                    'department_codes' => json_encode(['food']),
                    'connection_mode' => 'browser_kiosk',
                    'printer_ip' => '192.168.1.50',
                    'printer_port' => 9100,
                    'os_printer_name' => 'KITCHEN_KOT',
                    'paper_width_mm' => 80,
                    'copies' => 1,
                    'beep_on_print' => true,
                    'auto_cut' => true,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'code' => 'bar_bot',
                    'name' => 'Bar Drink Dispense Printer (BOT)',
                    'station_type' => 'bot',
                    'department_codes' => json_encode(['bar']),
                    'connection_mode' => 'browser_kiosk',
                    'printer_ip' => '192.168.1.51',
                    'printer_port' => 9100,
                    'os_printer_name' => 'BAR_BOT',
                    'paper_width_mm' => 80,
                    'copies' => 1,
                    'beep_on_print' => false,
                    'auto_cut' => true,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ]);
        }

        if (! Schema::hasTable('kot_print_jobs')) {
            Schema::create('kot_print_jobs', function (Blueprint $table) {
                $table->id();
                $table->string('job_number', 50)->unique();
                $table->string('ticket_type', 16)->default('kot'); // kot, bot
                $table->foreignId('printer_station_id')->nullable()->constrained('printer_stations')->nullOnDelete();
                $table->foreignId('pos_held_tab_id')->nullable()->constrained('pos_held_tabs')->nullOnDelete();
                $table->foreignId('shift_id')->nullable()->constrained('shifts')->nullOnDelete();
                $table->foreignId('waiter_id')->nullable()->constrained('waiters')->nullOnDelete();
                $table->unsignedInteger('round_number')->default(1);
                $table->string('table_identifier', 64)->nullable();
                $table->string('customer_name', 150);
                $table->string('customer_identifier', 64)->nullable();
                $table->string('waiter_name', 100)->nullable();
                $table->string('counter_name', 100)->nullable();
                $table->string('notes', 255)->nullable();
                $table->json('items');
                $table->text('rendered_text');
                $table->mediumText('escpos_base64')->nullable();
                $table->string('prep_status', 24)->default('pending'); // pending, preparing, ready, served
                $table->string('print_status', 24)->default('queued'); // queued, dispatched, printed, failed, skipped
                $table->string('idempotency_key', 120)->unique();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->string('last_error', 255)->nullable();
                $table->timestamp('dispatched_at')->nullable();
                $table->timestamp('printed_at')->nullable();
                $table->timestamp('prepared_at')->nullable();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['ticket_type', 'prep_status', 'created_at']);
                $table->index(['print_status', 'printer_station_id']);
            });
        }

        ClubPermissionRegistry::syncMigrationDefaults();
    }

    public function down(): void
    {
        Schema::dropIfExists('kot_print_jobs');
        Schema::dropIfExists('printer_stations');
    }
};
