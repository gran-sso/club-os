<?php

use App\Domain\Shared\Security\ClubPermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('expenses')) {
            Schema::table('expenses', function (Blueprint $table) {
                if (! Schema::hasColumn('expenses', 'shift_id')) {
                    $table->foreignId('shift_id')
                        ->nullable()
                        ->after('department_id')
                        ->constrained('shifts', 'id', 'fk_exp_shift')
                        ->nullOnDelete();
                }

                if (! Schema::hasColumn('expenses', 'idempotency_key')) {
                    $table->string('idempotency_key', 100)
                        ->nullable()
                        ->unique('uq_exp_idempotency')
                        ->after('document_reference');
                }
            });

            Schema::table('expenses', function (Blueprint $table) {
                $table->index(['shift_id', 'status'], 'idx_exp_shift_status');
            });
        }

        if (Schema::hasTable('shift_cash_movements')) {
            Schema::table('shift_cash_movements', function (Blueprint $table) {
                if (! Schema::hasColumn('shift_cash_movements', 'expense_id')) {
                    $table->foreignId('expense_id')
                        ->nullable()
                        ->after('shift_id')
                        ->constrained('expenses', 'id', 'fk_scm_expense')
                        ->nullOnDelete();
                }
            });

            Schema::table('shift_cash_movements', function (Blueprint $table) {
                $table->unique('expense_id', 'uq_scm_expense');
                $table->index(['shift_id', 'type'], 'idx_scm_shift_type');
            });
        }

        ClubPermissionRegistry::syncMigrationDefaults();
    }

    public function down(): void
    {
        if (Schema::hasTable('shift_cash_movements')) {
            Schema::table('shift_cash_movements', function (Blueprint $table) {
                if (Schema::hasColumn('shift_cash_movements', 'expense_id')) {
                    $table->dropUnique('uq_scm_expense');
                    $table->dropForeign('fk_scm_expense');
                    $table->dropColumn('expense_id');
                }
                $table->dropIndex('idx_scm_shift_type');
            });
        }

        if (Schema::hasTable('expenses')) {
            Schema::table('expenses', function (Blueprint $table) {
                if (Schema::hasColumn('expenses', 'idempotency_key')) {
                    $table->dropUnique('uq_exp_idempotency');
                    $table->dropColumn('idempotency_key');
                }
                if (Schema::hasColumn('expenses', 'shift_id')) {
                    $table->dropIndex('idx_exp_shift_status');
                    $table->dropForeign('fk_exp_shift');
                    $table->dropColumn('shift_id');
                }
            });
        }
    }
};
