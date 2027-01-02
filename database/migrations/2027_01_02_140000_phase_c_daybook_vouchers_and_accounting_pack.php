<?php

use App\Domain\Finance\Models\Account;
use App\Domain\Shared\Enums\AccountType;
use App\Domain\Shared\Security\ClubPermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Extended Club Chart of Accounts for Statutory Daybook & Balance Sheet
        $accounts = [
            ['code' => '1040', 'name' => 'Fixed Deposits & Corpus Investments', 'type' => AccountType::ASSET, 'is_system' => false, 'category' => 'Investments & Reserves', 'description' => 'Bank fixed deposits and earmarked club corpus investments'],
            ['code' => '1110', 'name' => 'Deposits & Advances Recoverable', 'type' => AccountType::ASSET, 'is_system' => false, 'category' => 'Current Assets', 'description' => 'Utility security deposits, vendor advances, and recoverable staff advances'],
            ['code' => '2050', 'name' => 'TDS & Statutory Dues Payable', 'type' => AccountType::LIABILITY, 'is_system' => false, 'category' => 'Statutory Liabilities', 'description' => 'Income tax TDS deducted at source and statutory remittances payable'],
            ['code' => '3020', 'name' => 'Surplus / (Deficit) Carried Forward', 'type' => AccountType::EQUITY, 'is_system' => true, 'category' => 'Capital & Reserves', 'description' => 'Accumulated club income surplus or deficit carried forward'],
            ['code' => '4060', 'name' => 'Hall Hire, Events & Miscellaneous Income', 'type' => AccountType::REVENUE, 'is_system' => false, 'category' => 'Operating Revenue', 'description' => 'Banquet hall rent, event fees, and miscellaneous club receipts'],
            ['code' => '4070', 'name' => 'Interest Received & Bank Yield', 'type' => AccountType::REVENUE, 'is_system' => false, 'category' => 'Non-Operating Revenue', 'description' => 'Bank FD interest, savings interest, and investment returns'],
            ['code' => '5460', 'name' => 'Kitchen Gas, Firewood & Dining Utilities', 'type' => AccountType::EXPENSE, 'is_system' => false, 'category' => 'Direct Operating Costs', 'description' => 'Commercial LPG cylinders and kitchen cooking fuel expenses'],
        ];

        foreach ($accounts as $acct) {
            Account::updateOrCreate(['code' => $acct['code']], $acct);
        }

        // 2. Accounting Vouchers (Receipt, Payment, Contra, Journal) with immutable audit-safe reversal links
        if (! Schema::hasTable('accounting_vouchers')) {
            Schema::create('accounting_vouchers', function (Blueprint $table) {
                $table->id();
                $table->string('voucher_number', 50)->unique();
                $table->string('voucher_type', 24); // receipt, payment, contra, journal
                $table->date('business_date');
                $table->string('party_name', 150)->nullable();
                $table->string('payment_mode', 32)->nullable(); // cash, bank, upi, cheque, internal
                $table->string('reference_number', 100)->nullable();
                $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
                $table->foreignId('contra_bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
                $table->foreignId('primary_account_id')->nullable()->constrained('accounts')->nullOnDelete();
                $table->unsignedBigInteger('total_amount_paise');
                $table->string('narration', 255);
                $table->text('notes')->nullable();
                $table->json('line_items')->nullable();
                $table->string('status', 24)->default('posted'); // posted, reversed
                $table->foreignId('journal_header_id')->nullable()->constrained('journal_headers')->nullOnDelete();
                $table->foreignId('reversed_by_voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
                $table->foreignId('reversal_of_voucher_id')->nullable()->constrained('accounting_vouchers')->nullOnDelete();
                $table->string('reversal_reason', 255)->nullable();
                $table->foreignId('reversed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['business_date', 'voucher_type']);
                $table->index('status');
            });
        }

        // 3. Standalone Journal Reversals (for safely correcting any posted JournalHeader without mutating ledger triggers)
        if (! Schema::hasTable('journal_reversals')) {
            Schema::create('journal_reversals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('original_journal_header_id')->unique()->constrained('journal_headers')->cascadeOnDelete();
                $table->foreignId('reversal_journal_header_id')->constrained('journal_headers')->cascadeOnDelete();
                $table->string('reason', 255);
                $table->foreignId('reversed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at');
                $table->timestamps();
            });
        }

        // 4. Sync Daybook & Reversal permissions
        ClubPermissionRegistry::syncMigrationDefaults();
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_reversals');
        Schema::dropIfExists('accounting_vouchers');
    }
};
