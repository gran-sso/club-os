<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('facilities')) {
            Schema::table('facilities', function (Blueprint $table) {
                if (! Schema::hasColumn('facilities', 'billing_mode')) {
                    $table->string('billing_mode', 32)->default('hybrid')->after('type');
                }
                if (! Schema::hasColumn('facilities', 'default_tariff_id')) {
                    $table->foreignId('default_tariff_id')
                        ->nullable()
                        ->after('billing_mode')
                        ->constrained('tariffs')
                        ->nullOnDelete();
                }
            });

            DB::table('facilities')->whereIn('type', ['room', 'hall'])->update(['billing_mode' => 'wallet_pay_per_use']);
            DB::table('facilities')->whereIn('type', ['court', 'gym', 'swimming_pool'])->update(['billing_mode' => 'hybrid']);
            DB::table('facilities')->whereIn('type', ['bar', 'card_room', 'general'])->update(['billing_mode' => 'free_with_membership']);
        }

        if (Schema::hasTable('departments')) {
            DB::table('departments')
                ->where('code', 'sports')
                ->update(['name' => 'Gym, Badminton & Swimming Pool']);
        }

        if (Schema::hasTable('tariffs') && DB::table('tariffs')->where('code', 'GUEST-POOL-ENTRY')->doesntExist()) {
            DB::table('tariffs')->insert([
                'code' => 'GUEST-POOL-ENTRY',
                'department_code' => 'sports',
                'name' => 'Swimming Pool Daily Guest Pass',
                'rate_paise' => 20000,
                'tax_percent' => 18.00,
                'effective_from' => '2026-01-01',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('facilities')) {
            Schema::table('facilities', function (Blueprint $table) {
                if (Schema::hasColumn('facilities', 'default_tariff_id')) {
                    $table->dropConstrainedForeignId('default_tariff_id');
                }
                if (Schema::hasColumn('facilities', 'billing_mode')) {
                    $table->dropColumn('billing_mode');
                }
            });
        }
    }
};
