<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Authenticated LAN Access Bridges (for unattended controllers / readers)
        if (! Schema::hasTable('access_bridges')) {
            Schema::create('access_bridges', function (Blueprint $table) {
                $table->id();
                $table->string('bridge_code', 40)->unique();
                $table->string('name', 100);
                $table->string('adapter_driver', 40)->default('simulator');
                $table->string('token_hash', 64);
                $table->json('allowed_facility_ids')->nullable();
                $table->unsignedInteger('offline_max_duration_minutes')->default(240);
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamp('last_snapshot_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        // 2. Extend device_mappings with bridge, facility FK, auth method & vendor metadata
        if (Schema::hasTable('device_mappings')) {
            Schema::table('device_mappings', function (Blueprint $table) {
                if (! Schema::hasColumn('device_mappings', 'access_bridge_id')) {
                    $table->foreignId('access_bridge_id')->nullable()->after('id')->constrained('access_bridges')->nullOnDelete();
                }
                if (! Schema::hasColumn('device_mappings', 'facility_id')) {
                    $table->foreignId('facility_id')->nullable()->after('facility_code')->constrained('facilities')->nullOnDelete();
                }
                if (! Schema::hasColumn('device_mappings', 'auth_method')) {
                    $table->string('auth_method', 32)->default('rfid')->after('device_type');
                }
                if (! Schema::hasColumn('device_mappings', 'vendor_brand')) {
                    $table->string('vendor_brand', 64)->nullable()->after('name');
                }
                if (! Schema::hasColumn('device_mappings', 'vendor_model')) {
                    $table->string('vendor_model', 64)->nullable()->after('vendor_brand');
                }
                if (! Schema::hasColumn('device_mappings', 'supports_single_use_sync')) {
                    $table->boolean('supports_single_use_sync')->default(false)->after('is_active');
                }
                if (! Schema::hasColumn('device_mappings', 'last_heartbeat_at')) {
                    $table->timestamp('last_heartbeat_at')->nullable()->after('supports_single_use_sync');
                }
            });
        }

        // 3. Biometric Device User ID Mappings (never stores raw templates or samples)
        if (! Schema::hasTable('biometric_enrollments')) {
            Schema::create('biometric_enrollments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('person_id')->constrained('persons')->cascadeOnDelete();
                $table->string('device_user_id', 64)->index();
                $table->string('auth_method', 32)->default('fingerprint');
                $table->foreignId('device_mapping_id')->nullable()->constrained('device_mappings')->nullOnDelete();
                $table->boolean('is_active')->default(true);
                $table->timestamp('enrolled_at')->nullable();
                $table->string('notes', 255)->nullable();
                $table->timestamps();

                $table->unique(['device_user_id', 'device_mapping_id'], 'uq_bio_device_user');
            });
        }

        // 4. Extend court_bookings with upfront payment linkage, check-in, refund & cancellable slot token
        if (Schema::hasTable('court_bookings')) {
            Schema::table('court_bookings', function (Blueprint $table) {
                if (! Schema::hasColumn('court_bookings', 'bill_id')) {
                    $table->foreignId('bill_id')->nullable()->after('bill_line_id')->constrained('bills')->nullOnDelete();
                }
                if (! Schema::hasColumn('court_bookings', 'payment_receipt_id')) {
                    $table->foreignId('payment_receipt_id')->nullable()->after('bill_id')->constrained('payment_receipts')->nullOnDelete();
                }
                if (! Schema::hasColumn('court_bookings', 'refund_id')) {
                    $table->foreignId('refund_id')->nullable()->after('payment_receipt_id')->constrained('refunds')->nullOnDelete();
                }
                if (! Schema::hasColumn('court_bookings', 'fee_paise')) {
                    $table->unsignedBigInteger('fee_paise')->default(0)->after('is_plan_covered');
                }
                if (! Schema::hasColumn('court_bookings', 'checked_in_at')) {
                    $table->timestamp('checked_in_at')->nullable()->after('status');
                }
                if (! Schema::hasColumn('court_bookings', 'cancelled_at')) {
                    $table->timestamp('cancelled_at')->nullable()->after('checked_in_at');
                }
                if (! Schema::hasColumn('court_bookings', 'cancellation_reason')) {
                    $table->string('cancellation_reason', 255)->nullable()->after('cancelled_at');
                }
                if (! Schema::hasColumn('court_bookings', 'active_slot_token')) {
                    $table->string('active_slot_token', 80)->nullable()->after('start_time');
                }
            });

            // Populate active_slot_token for active rows, leave NULL for cancelled so slots can be rebooked
            DB::statement("UPDATE court_bookings SET active_slot_token = CASE WHEN status = 'cancelled' THEN NULL ELSE CONCAT(facility_id, '|', booking_date, '|', start_time) END");

            // Ensure a supporting non-unique index exists for fk_cb_facility before dropping uq_cb_slot
            $hasSupportIndex = collect(DB::select("SHOW INDEX FROM court_bookings WHERE Key_name = 'idx_cb_facility_date_slot'"))->isNotEmpty();
            if (! $hasSupportIndex) {
                Schema::table('court_bookings', function (Blueprint $table) {
                    $table->index(['facility_id', 'booking_date', 'start_time'], 'idx_cb_facility_date_slot');
                });
            }

            // Drop legacy rigid unique index if it exists and enforce uniqueness on active_slot_token
            $hasLegacyIndex = collect(DB::select("SHOW INDEX FROM court_bookings WHERE Key_name = 'uq_cb_slot'"))->isNotEmpty();
            if ($hasLegacyIndex) {
                Schema::table('court_bookings', function (Blueprint $table) {
                    $table->dropUnique('uq_cb_slot');
                });
            }

            $hasNewIndex = collect(DB::select("SHOW INDEX FROM court_bookings WHERE Key_name = 'uq_cb_active_slot'"))->isNotEmpty();
            if (! $hasNewIndex) {
                Schema::table('court_bookings', function (Blueprint $table) {
                    $table->unique('active_slot_token', 'uq_cb_active_slot');
                });
            }
        }

        // 5. Facility Usages (authoritative usage & charge records across Badminton, Pool, Card Room, Gym)
        if (! Schema::hasTable('facility_usages')) {
            Schema::create('facility_usages', function (Blueprint $table) {
                $table->id();
                $table->string('usage_number', 40)->unique();
                $table->foreignId('facility_id')->constrained('facilities')->cascadeOnDelete();
                $table->string('facility_code', 32)->index();
                $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
                $table->foreignId('guest_id')->nullable()->constrained('guests')->nullOnDelete();
                $table->foreignId('guest_pass_id')->nullable()->constrained('guest_passes')->nullOnDelete();
                $table->foreignId('subscription_id')->nullable()->constrained('facility_subscriptions')->nullOnDelete();
                $table->foreignId('court_booking_id')->nullable()->constrained('court_bookings')->nullOnDelete();
                $table->foreignId('bill_id')->nullable()->constrained('bills')->nullOnDelete();
                $table->foreignId('payment_receipt_id')->nullable()->constrained('payment_receipts')->nullOnDelete();
                $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
                $table->foreignId('refund_id')->nullable()->constrained('refunds')->nullOnDelete();
                $table->string('billing_mode_snapshot', 32);
                $table->string('settlement_source', 32);
                $table->unsignedBigInteger('charge_paise')->default(0);
                $table->string('status', 32)->default('authorized');
                $table->string('idempotency_key', 120)->unique();
                $table->dateTime('used_at');
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['facility_id', 'used_at']);
                $table->index(['member_id', 'facility_code', 'used_at']);
            });
        }

        // 6. Single-use Access Authorizations linking FacilityUsage -> Gate Outcome
        if (! Schema::hasTable('access_authorizations')) {
            Schema::create('access_authorizations', function (Blueprint $table) {
                $table->id();
                $table->string('authorization_code', 64)->unique();
                $table->foreignId('facility_usage_id')->nullable()->constrained('facility_usages')->nullOnDelete();
                $table->foreignId('facility_id')->nullable()->constrained('facilities')->nullOnDelete();
                $table->string('facility_code', 32);
                $table->foreignId('person_id')->nullable()->constrained('persons')->nullOnDelete();
                $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
                $table->foreignId('guest_pass_id')->nullable()->constrained('guest_passes')->nullOnDelete();
                $table->foreignId('device_mapping_id')->nullable()->constrained('device_mappings')->nullOnDelete();
                $table->string('card_number', 64)->nullable();
                $table->string('biometric_user_id', 64)->nullable();
                $table->string('outcome', 32)->default('issued');
                $table->dateTime('expires_at');
                $table->dateTime('consumed_at')->nullable();
                $table->unsignedInteger('retry_count')->default(0);
                $table->string('failure_reason', 255)->nullable();
                $table->string('idempotency_key', 120)->nullable()->unique();
                $table->timestamps();

                $table->index(['member_id', 'facility_id', 'outcome', 'created_at'], 'idx_auth_dedup');
            });
        }

        // 7. Extend access_events with linkage & duplicate-free offline sync ID
        if (Schema::hasTable('access_events')) {
            Schema::table('access_events', function (Blueprint $table) {
                if (! Schema::hasColumn('access_events', 'facility_id')) {
                    $table->foreignId('facility_id')->nullable()->after('guest_pass_id')->constrained('facilities')->nullOnDelete();
                }
                if (! Schema::hasColumn('access_events', 'facility_usage_id')) {
                    $table->foreignId('facility_usage_id')->nullable()->after('facility_id')->constrained('facility_usages')->nullOnDelete();
                }
                if (! Schema::hasColumn('access_events', 'access_authorization_id')) {
                    $table->foreignId('access_authorization_id')->nullable()->after('facility_usage_id')->constrained('access_authorizations')->nullOnDelete();
                }
                if (! Schema::hasColumn('access_events', 'sync_source')) {
                    $table->string('sync_source', 24)->default('online')->after('device_id');
                }
                if (! Schema::hasColumn('access_events', 'external_event_id')) {
                    $table->string('external_event_id', 120)->nullable()->unique()->after('sync_source');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('access_events')) {
            Schema::table('access_events', function (Blueprint $table) {
                foreach (['access_authorization_id', 'facility_usage_id', 'facility_id'] as $fk) {
                    if (Schema::hasColumn('access_events', $fk)) {
                        $table->dropConstrainedForeignId($fk);
                    }
                }
                foreach (['external_event_id', 'sync_source'] as $col) {
                    if (Schema::hasColumn('access_events', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists('access_authorizations');
        Schema::dropIfExists('facility_usages');

        if (Schema::hasTable('court_bookings')) {
            Schema::table('court_bookings', function (Blueprint $table) {
                $hasNewIndex = collect(DB::select("SHOW INDEX FROM court_bookings WHERE Key_name = 'uq_cb_active_slot'"))->isNotEmpty();
                if ($hasNewIndex) {
                    $table->dropUnique('uq_cb_active_slot');
                }
                foreach (['refund_id', 'payment_receipt_id', 'bill_id'] as $fk) {
                    if (Schema::hasColumn('court_bookings', $fk)) {
                        $table->dropConstrainedForeignId($fk);
                    }
                }
                foreach (['active_slot_token', 'fee_paise', 'checked_in_at', 'cancelled_at', 'cancellation_reason'] as $col) {
                    if (Schema::hasColumn('court_bookings', $col)) {
                        $table->dropColumn($col);
                    }
                }
                $hasLegacyIndex = collect(DB::select("SHOW INDEX FROM court_bookings WHERE Key_name = 'uq_cb_slot'"))->isNotEmpty();
                if (! $hasLegacyIndex) {
                    $table->unique(['facility_id', 'booking_date', 'start_time'], 'uq_cb_slot');
                }
                $hasSupportIndex = collect(DB::select("SHOW INDEX FROM court_bookings WHERE Key_name = 'idx_cb_facility_date_slot'"))->isNotEmpty();
                if ($hasSupportIndex) {
                    $table->dropIndex('idx_cb_facility_date_slot');
                }
            });
        }

        Schema::dropIfExists('biometric_enrollments');

        if (Schema::hasTable('device_mappings')) {
            Schema::table('device_mappings', function (Blueprint $table) {
                foreach (['facility_id', 'access_bridge_id'] as $fk) {
                    if (Schema::hasColumn('device_mappings', $fk)) {
                        $table->dropConstrainedForeignId($fk);
                    }
                }
                foreach (['auth_method', 'vendor_brand', 'vendor_model', 'supports_single_use_sync', 'last_heartbeat_at'] as $col) {
                    if (Schema::hasColumn('device_mappings', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists('access_bridges');
    }
};
