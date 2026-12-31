<?php

use App\Domain\Membership\Models\Member;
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
                if (! Schema::hasColumn('facilities', 'affiliated_tariff_id')) {
                    $table->foreignId('affiliated_tariff_id')
                        ->nullable()
                        ->after('default_tariff_id')
                        ->constrained('tariffs', 'id', 'fk_fac_affiliated_tariff')
                        ->nullOnDelete();
                }

                if (! Schema::hasColumn('facilities', 'guest_tariff_id')) {
                    $table->foreignId('guest_tariff_id')
                        ->nullable()
                        ->after('affiliated_tariff_id')
                        ->constrained('tariffs', 'id', 'fk_fac_guest_tariff')
                        ->nullOnDelete();
                }
            });
        }

        if (Schema::hasTable('room_reservations')) {
            Schema::table('room_reservations', function (Blueprint $table) {
                if (! Schema::hasColumn('room_reservations', 'affiliated_member_id')) {
                    $table->foreignId('affiliated_member_id')
                        ->nullable()
                        ->after('sponsor_member_id')
                        ->constrained('affiliated_members', 'id', 'fk_rr_affiliated_member')
                        ->nullOnDelete();
                }

                if (! Schema::hasColumn('room_reservations', 'tariff_tier')) {
                    $table->string('tariff_tier', 24)
                        ->default('guest')
                        ->after('payer_id');
                }

                if (! Schema::hasColumn('room_reservations', 'applied_tariff_id')) {
                    $table->foreignId('applied_tariff_id')
                        ->nullable()
                        ->after('tariff_tier')
                        ->constrained('tariffs', 'id', 'fk_rr_applied_tariff')
                        ->nullOnDelete();
                }
            });

            DB::table('room_reservations')
                ->whereNull('guest_id')
                ->where(function ($q) {
                    $q->whereNotNull('sponsor_member_id')
                        ->orWhere('payer_type', Member::class);
                })
                ->update(['tariff_tier' => 'member']);
        }

        if (Schema::hasTable('hall_bookings')) {
            Schema::table('hall_bookings', function (Blueprint $table) {
                if (! Schema::hasColumn('hall_bookings', 'affiliated_member_id')) {
                    $table->foreignId('affiliated_member_id')
                        ->nullable()
                        ->after('guest_id')
                        ->constrained('affiliated_members', 'id', 'fk_hb_affiliated_member')
                        ->nullOnDelete();
                }

                if (! Schema::hasColumn('hall_bookings', 'tariff_tier')) {
                    $table->string('tariff_tier', 24)
                        ->default('member')
                        ->after('sponsor_member_id');
                }

                if (! Schema::hasColumn('hall_bookings', 'applied_tariff_id')) {
                    $table->foreignId('applied_tariff_id')
                        ->nullable()
                        ->after('tariff_tier')
                        ->constrained('tariffs', 'id', 'fk_hb_applied_tariff')
                        ->nullOnDelete();
                }
            });

            DB::table('hall_bookings')
                ->whereNull('member_id')
                ->whereNotNull('guest_id')
                ->update(['tariff_tier' => 'guest']);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('hall_bookings')) {
            Schema::table('hall_bookings', function (Blueprint $table) {
                if (Schema::hasColumn('hall_bookings', 'applied_tariff_id')) {
                    $table->dropForeign('fk_hb_applied_tariff');
                    $table->dropColumn('applied_tariff_id');
                }
                if (Schema::hasColumn('hall_bookings', 'tariff_tier')) {
                    $table->dropColumn('tariff_tier');
                }
                if (Schema::hasColumn('hall_bookings', 'affiliated_member_id')) {
                    $table->dropForeign('fk_hb_affiliated_member');
                    $table->dropColumn('affiliated_member_id');
                }
            });
        }

        if (Schema::hasTable('room_reservations')) {
            Schema::table('room_reservations', function (Blueprint $table) {
                if (Schema::hasColumn('room_reservations', 'applied_tariff_id')) {
                    $table->dropForeign('fk_rr_applied_tariff');
                    $table->dropColumn('applied_tariff_id');
                }
                if (Schema::hasColumn('room_reservations', 'tariff_tier')) {
                    $table->dropColumn('tariff_tier');
                }
                if (Schema::hasColumn('room_reservations', 'affiliated_member_id')) {
                    $table->dropForeign('fk_rr_affiliated_member');
                    $table->dropColumn('affiliated_member_id');
                }
            });
        }

        if (Schema::hasTable('facilities')) {
            Schema::table('facilities', function (Blueprint $table) {
                if (Schema::hasColumn('facilities', 'guest_tariff_id')) {
                    $table->dropForeign('fk_fac_guest_tariff');
                    $table->dropColumn('guest_tariff_id');
                }
                if (Schema::hasColumn('facilities', 'affiliated_tariff_id')) {
                    $table->dropForeign('fk_fac_affiliated_tariff');
                    $table->dropColumn('affiliated_tariff_id');
                }
            });
        }
    }
};
