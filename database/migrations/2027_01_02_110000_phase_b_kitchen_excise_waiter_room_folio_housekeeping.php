<?php

use App\Domain\Finance\Models\Account;
use App\Domain\Shared\Enums\AccountType;
use App\Domain\Shared\Security\ClubPermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Kitchen Revenue (4050) & Kitchen/Consumables COGS (5025)
        Account::updateOrCreate(
            ['code' => '4050'],
            [
                'name' => 'Food & Kitchen Sales Revenue',
                'type' => AccountType::REVENUE,
                'is_system' => true,
                'category' => 'Operating Revenue',
                'description' => 'In-house kitchen and restaurant sales revenue',
            ]
        );

        Account::updateOrCreate(
            ['code' => '5025'],
            [
                'name' => 'Cost of Goods Sold - Kitchen & Consumables',
                'type' => AccountType::EXPENSE,
                'is_system' => true,
                'category' => 'Direct Operating Costs',
                'description' => 'Internal consumables, kitchen ingredients, and departmental stock consumption',
            ]
        );

        // 2. Kerala Excise FL-4 fields on Inventory Items & Purchase Receipts
        Schema::table('inventory_items', function (Blueprint $table) {
            if (! Schema::hasColumn('inventory_items', 'excise_category')) {
                $table->string('excise_category', 32)->nullable()->after('category');
            }
            if (! Schema::hasColumn('inventory_items', 'bottle_size_ml')) {
                $table->unsignedInteger('bottle_size_ml')->nullable()->after('base_unit');
            }
        });

        Schema::table('purchase_receipts', function (Blueprint $table) {
            if (! Schema::hasColumn('purchase_receipts', 'permit_number')) {
                $table->string('permit_number', 100)->nullable()->after('invoice_date');
            }
            if (! Schema::hasColumn('purchase_receipts', 'permit_date')) {
                $table->date('permit_date')->nullable()->after('permit_number');
            }
        });

        // 3. Departmental stock attribution on Inventory Movements
        Schema::table('inventory_movements', function (Blueprint $table) {
            if (! Schema::hasColumn('inventory_movements', 'department_code')) {
                $table->string('department_code', 32)->nullable()->after('notes');
            }
            if (! Schema::hasColumn('inventory_movements', 'facility_id')) {
                $table->foreignId('facility_id')->nullable()->after('department_code')->constrained('facilities')->nullOnDelete();
            }
        });

        // 4. Room Security Deposit, Folio Charges & Housekeeping Audit Timestamps
        Schema::table('room_reservations', function (Blueprint $table) {
            if (! Schema::hasColumn('room_reservations', 'security_deposit_paise')) {
                $table->unsignedBigInteger('security_deposit_paise')->default(0)->after('paid_amount_paise');
            }
            if (! Schema::hasColumn('room_reservations', 'folio_charges_paise')) {
                $table->unsignedBigInteger('folio_charges_paise')->default(0)->after('security_deposit_paise');
            }
            if (! Schema::hasColumn('room_reservations', 'last_cleaned_at')) {
                $table->timestamp('last_cleaned_at')->nullable()->after('checked_out_at');
            }
            if (! Schema::hasColumn('room_reservations', 'last_cleaned_by_user_id')) {
                $table->foreignId('last_cleaned_by_user_id')->nullable()->after('last_cleaned_at')->constrained('users')->nullOnDelete();
            }
        });

        Schema::table('facilities', function (Blueprint $table) {
            if (! Schema::hasColumn('facilities', 'last_cleaned_at')) {
                $table->timestamp('last_cleaned_at')->nullable()->after('housekeeping_status');
            }
            if (! Schema::hasColumn('facilities', 'last_cleaned_by_user_id')) {
                $table->foreignId('last_cleaned_by_user_id')->nullable()->after('last_cleaned_at')->constrained('users')->nullOnDelete();
            }
        });

        if (! Schema::hasTable('room_folio_charges')) {
            Schema::create('room_folio_charges', function (Blueprint $table) {
                $table->id();
                $table->foreignId('room_reservation_id')->constrained('room_reservations')->cascadeOnDelete();
                $table->foreignId('bill_id')->nullable()->constrained('bills')->nullOnDelete();
                $table->string('department_code', 32)->default('bar');
                $table->string('description', 255);
                $table->unsignedBigInteger('amount_paise');
                $table->string('status', 32)->default('posted'); // posted, settled, voided
                $table->foreignId('posted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('settled_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('housekeeping_logs')) {
            Schema::create('housekeeping_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('facility_id')->constrained('facilities')->cascadeOnDelete();
                $table->foreignId('room_reservation_id')->nullable()->constrained('room_reservations')->nullOnDelete();
                $table->string('action', 32); // cleaned, marked_dirty, inspected, consumable_issued
                $table->string('status_before', 32)->nullable();
                $table->string('status_after', 32)->nullable();
                $table->json('checklist')->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('performed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('performed_at');
                $table->timestamps();
            });
        }

        // 5. Permissions & Roles (`pos.take_orders`, `rooms.housekeeping`, `stock.issue_internal`, `waiter`, `housekeeping`)
        ClubPermissionRegistry::syncMigrationDefaults();
    }

    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Schema::dropIfExists('housekeeping_logs');
        Schema::dropIfExists('room_folio_charges');

        Schema::table('facilities', function (Blueprint $table) {
            if (Schema::hasColumn('facilities', 'last_cleaned_by_user_id')) {
                $table->dropForeign(['last_cleaned_by_user_id']);
                $table->dropColumn('last_cleaned_by_user_id');
            }
            if (Schema::hasColumn('facilities', 'last_cleaned_at')) {
                $table->dropColumn('last_cleaned_at');
            }
        });

        Schema::table('room_reservations', function (Blueprint $table) {
            if (Schema::hasColumn('room_reservations', 'last_cleaned_by_user_id')) {
                $table->dropForeign(['last_cleaned_by_user_id']);
                $table->dropColumn('last_cleaned_by_user_id');
            }
            foreach (['last_cleaned_at', 'folio_charges_paise', 'security_deposit_paise'] as $col) {
                if (Schema::hasColumn('room_reservations', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('inventory_movements', function (Blueprint $table) {
            if (Schema::hasColumn('inventory_movements', 'facility_id')) {
                $table->dropForeign(['facility_id']);
                $table->dropColumn('facility_id');
            }
            if (Schema::hasColumn('inventory_movements', 'department_code')) {
                $table->dropColumn('department_code');
            }
        });

        Schema::table('purchase_receipts', function (Blueprint $table) {
            foreach (['permit_date', 'permit_number'] as $col) {
                if (Schema::hasColumn('purchase_receipts', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('inventory_items', function (Blueprint $table) {
            foreach (['bottle_size_ml', 'excise_category'] as $col) {
                if (Schema::hasColumn('inventory_items', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
