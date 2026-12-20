<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('counters', function (Blueprint $table) {
            if (! Schema::hasColumn('counters', 'pos_mode')) {
                $table->string('pos_mode', 32)->default('standard_pos')->after('department_id');
            }
            if (! Schema::hasColumn('counters', 'table_labels')) {
                $table->json('table_labels')->nullable()->after('pos_mode');
            }
        });

        Schema::table('pos_held_tabs', function (Blueprint $table) {
            if (! Schema::hasColumn('pos_held_tabs', 'ot_round_count')) {
                $table->unsignedInteger('ot_round_count')->default(0)->after('tip_amount_paise');
            }
            if (! Schema::hasColumn('pos_held_tabs', 'ot_printed_quantities')) {
                $table->json('ot_printed_quantities')->nullable()->after('ot_round_count');
            }
        });

        // Default dedicated Bar counters (COUNTER-2 or department code 'bar') to Bar Table Grid mode
        $barDeptId = DB::table('departments')->where('code', 'bar')->value('id');
        DB::table('counters')
            ->where(function ($q) use ($barDeptId) {
                $q->where('code', 'COUNTER-2');
                if ($barDeptId) {
                    $q->orWhere('department_id', $barDeptId);
                }
            })
            ->update([
                'pos_mode' => 'bar_table_grid',
            ]);
    }

    public function down(): void
    {
        Schema::table('pos_held_tabs', function (Blueprint $table) {
            if (Schema::hasColumn('pos_held_tabs', 'ot_printed_quantities')) {
                $table->dropColumn('ot_printed_quantities');
            }
            if (Schema::hasColumn('pos_held_tabs', 'ot_round_count')) {
                $table->dropColumn('ot_round_count');
            }
        });

        Schema::table('counters', function (Blueprint $table) {
            if (Schema::hasColumn('counters', 'table_labels')) {
                $table->dropColumn('table_labels');
            }
            if (Schema::hasColumn('counters', 'pos_mode')) {
                $table->dropColumn('pos_mode');
            }
        });
    }
};
