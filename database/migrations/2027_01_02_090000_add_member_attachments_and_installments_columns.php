<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('member_attachments')) {
            Schema::create('member_attachments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
                $table->string('title', 150);
                $table->string('category', 50)->default('general');
                $table->string('file_path', 500);
                $table->string('original_filename', 255)->nullable();
                $table->string('mime_type', 100)->nullable();
                $table->unsignedBigInteger('file_size_bytes')->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        Schema::table('members', function (Blueprint $table) {
            if (! Schema::hasColumn('members', 'admission_fee_paid_paise')) {
                $table->unsignedBigInteger('admission_fee_paid_paise')->default(0)->after('admission_fee_paise');
            }
            if (! Schema::hasColumn('members', 'admission_fee_due_date')) {
                $table->date('admission_fee_due_date')->nullable()->after('admission_fee_paid_at');
            }
        });

        DB::statement("UPDATE members SET admission_fee_paid_paise = admission_fee_paise WHERE admission_fee_status = 'paid' AND admission_fee_paid_paise = 0 AND admission_fee_paise > 0");

        if (! Schema::hasTable('member_admission_installments')) {
            Schema::create('member_admission_installments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
                $table->unsignedBigInteger('amount_paise');
                $table->string('tender_type', 32);
                $table->string('payment_reference', 100)->nullable();
                $table->string('receipt_number', 50)->nullable();
                $table->foreignId('payment_receipt_id')->nullable()->constrained('payment_receipts')->nullOnDelete();
                $table->string('notes', 255)->nullable();
                $table->timestamp('paid_at');
                $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('member_admission_installments');

        Schema::table('members', function (Blueprint $table) {
            if (Schema::hasColumn('members', 'admission_fee_due_date')) {
                $table->dropColumn('admission_fee_due_date');
            }
            if (Schema::hasColumn('members', 'admission_fee_paid_paise')) {
                $table->dropColumn('admission_fee_paid_paise');
            }
        });

        Schema::dropIfExists('member_attachments');
    }
};
