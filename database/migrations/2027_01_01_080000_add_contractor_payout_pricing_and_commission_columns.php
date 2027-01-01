<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contractors', function (Blueprint $table) {
            if (! Schema::hasColumn('contractors', 'payout_model')) {
                $table->string('payout_model', 32)->default('commission_percent')->after('commission_rate_percent');
            }
            if (! Schema::hasColumn('contractors', 'exclude_tax_from_payout')) {
                $table->boolean('exclude_tax_from_payout')->default(true)->after('payout_model');
            }
        });

        Schema::table('tariffs', function (Blueprint $table) {
            if (! Schema::hasColumn('tariffs', 'contractor_rate_paise')) {
                $table->unsignedBigInteger('contractor_rate_paise')->nullable()->after('rate_paise');
            }
        });

        Schema::table('contractor_settlement_batches', function (Blueprint $table) {
            if (! Schema::hasColumn('contractor_settlement_batches', 'total_commission_deducted_paise')) {
                $table->unsignedBigInteger('total_commission_deducted_paise')->default(0)->after('total_food_sales_net_paise');
            }
        });

        Schema::table('contractor_settlement_allocations', function (Blueprint $table) {
            if (! Schema::hasColumn('contractor_settlement_allocations', 'line_payable_paise')) {
                $table->unsignedBigInteger('line_payable_paise')->nullable()->after('line_net_paise');
            }
        });

        DB::statement('UPDATE contractor_settlement_allocations SET line_payable_paise = line_net_paise WHERE line_payable_paise IS NULL AND line_net_paise > 0');
    }

    public function down(): void
    {
        Schema::table('contractor_settlement_allocations', function (Blueprint $table) {
            if (Schema::hasColumn('contractor_settlement_allocations', 'line_payable_paise')) {
                $table->dropColumn('line_payable_paise');
            }
        });

        Schema::table('contractor_settlement_batches', function (Blueprint $table) {
            if (Schema::hasColumn('contractor_settlement_batches', 'total_commission_deducted_paise')) {
                $table->dropColumn('total_commission_deducted_paise');
            }
        });

        Schema::table('tariffs', function (Blueprint $table) {
            if (Schema::hasColumn('tariffs', 'contractor_rate_paise')) {
                $table->dropColumn('contractor_rate_paise');
            }
        });

        Schema::table('contractors', function (Blueprint $table) {
            if (Schema::hasColumn('contractors', 'exclude_tax_from_payout')) {
                $table->dropColumn('exclude_tax_from_payout');
            }
            if (Schema::hasColumn('contractors', 'payout_model')) {
                $table->dropColumn('payout_model');
            }
        });
    }
};
