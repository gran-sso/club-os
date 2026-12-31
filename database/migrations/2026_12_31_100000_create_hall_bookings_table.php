<?php

use App\Domain\Shared\Security\ClubPermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hall_bookings')) {
            Schema::create('hall_bookings', function (Blueprint $table) {
                $table->id();
                $table->string('booking_number', 40)->unique();
                $table->foreignId('facility_id')->constrained('facilities')->cascadeOnDelete();
                $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
                $table->foreignId('guest_id')->nullable()->constrained('guests')->nullOnDelete();
                $table->foreignId('sponsor_member_id')->nullable()->constrained('members')->nullOnDelete();
                $table->date('event_date');
                $table->string('session_type', 24)->default('full_day'); // morning, evening, full_day, custom
                $table->time('start_time');
                $table->time('end_time');
                $table->string('event_title', 120);
                $table->unsignedInteger('expected_guests')->default(50);
                $table->unsignedBigInteger('base_tariff_paise')->default(0);
                $table->unsignedBigInteger('extras_paise')->default(0);
                $table->decimal('tax_percent', 5, 2)->default(18.00);
                $table->unsignedBigInteger('tax_paise')->default(0);
                $table->unsignedBigInteger('total_charge_paise')->default(0);
                $table->unsignedBigInteger('advance_paid_paise')->default(0);
                $table->unsignedBigInteger('paid_amount_paise')->default(0);
                $table->foreignId('bill_id')->nullable()->constrained('bills')->nullOnDelete();
                $table->foreignId('balance_bill_id')->nullable()->constrained('bills')->nullOnDelete();
                $table->foreignId('refund_id')->nullable()->constrained('refunds')->nullOnDelete();
                $table->string('status', 24)->default('confirmed'); // confirmed, completed, cancelled, no_show
                $table->timestamp('checked_in_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancellation_reason', 255)->nullable();
                $table->string('idempotency_key', 120)->nullable()->unique();
                $table->json('extras_breakdown')->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['facility_id', 'event_date', 'status'], 'idx_hb_fac_date_status');
                $table->index(['member_id', 'event_date'], 'idx_hb_member_date');
            });
        }

        // Seed default Banquet Hall & Tariff safely if absent (no reset of existing hall rows)
        if (Schema::hasTable('facilities') && DB::table('facilities')->where('type', 'hall')->doesntExist()) {
            $hallTariffId = null;
            if (Schema::hasTable('tariffs')) {
                $existingTariff = DB::table('tariffs')->where('code', 'HALL-FULL-DAY')->first();
                if (! $existingTariff) {
                    $hallTariffId = DB::table('tariffs')->insertGetId([
                        'code' => 'HALL-FULL-DAY',
                        'department_code' => 'accommodation',
                        'name' => 'Main Banquet Hall Full-Day Package',
                        'rate_paise' => 1500000, // ₹15,000 + GST
                        'tax_percent' => 18.00,
                        'effective_from' => '2026-01-01',
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                } else {
                    $hallTariffId = $existingTariff->id;
                }
            }

            if (DB::table('facilities')->where('code', 'HALL-MAIN')->doesntExist()) {
                DB::table('facilities')->insert([
                    'code' => 'HALL-MAIN',
                    'name' => 'Main Banquet Hall',
                    'type' => 'hall',
                    'billing_mode' => 'wallet_pay_per_use',
                    'default_tariff_id' => $hallTariffId,
                    'capacity' => 250,
                    'is_active' => true,
                    'housekeeping_status' => 'clean',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if (Schema::hasTable('tariffs') && DB::table('tariffs')->where('code', 'HALL-FULL-DAY')->doesntExist()) {
            DB::table('tariffs')->insert([
                'code' => 'HALL-FULL-DAY',
                'department_code' => 'accommodation',
                'name' => 'Main Banquet Hall Full-Day Package',
                'rate_paise' => 1500000,
                'tax_percent' => 18.00,
                'effective_from' => '2026-01-01',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Seed Stage 3 RBAC permissions non-destructively onto existing databases
        if (Schema::hasTable('permissions') && Schema::hasTable('roles')) {
            app()[PermissionRegistrar::class]->forgetCachedPermissions();

            foreach (['halls.view_schedule', 'halls.manage_bookings'] as $permName) {
                $perm = Permission::firstOrCreate(['name' => $permName, 'guard_name' => 'web']);
                if ($perm->wasRecentlyCreated) {
                    foreach (['admin', 'manager', 'reception', 'cashier'] as $roleName) {
                        $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();
                        if ($role && ! $role->hasPermissionTo($permName)) {
                            $role->givePermissionTo($permName);
                        }
                    }
                }
            }

            // Ensure all defined registry permissions exist
            if (method_exists(ClubPermissionRegistry::class, 'ensurePermissionsExist')) {
                ClubPermissionRegistry::ensurePermissionsExist();
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hall_bookings');
    }
};
