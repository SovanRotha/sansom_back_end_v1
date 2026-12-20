<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->unsignedSmallInteger('term_length')->nullable();
            $table->string('term_unit', 10)->nullable();
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('transfer_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            $table->decimal('transfer_amount', 19, 4)->nullable();
        });

        Schema::table('goals', function (Blueprint $table) {
            $table->foreignId('account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
        });

        Schema::table('goal_contributions', function (Blueprint $table) {
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('goal_contributions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transaction_id');
        });

        Schema::table('goals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('account_id');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transfer_account_id');
            $table->dropColumn('transfer_amount');
        });

        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->dropColumn(['term_length', 'term_unit']);
        });
    }
};
