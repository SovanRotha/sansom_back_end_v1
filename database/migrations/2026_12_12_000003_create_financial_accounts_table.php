<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->nullable()->constrained('financial_institutions')->nullOnDelete();
            $table->foreignId('currency_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('account_type', 50);
            $table->string('account_number_masked', 50)->nullable();
            $table->decimal('opening_balance', 13, 4)->default(0);
            $table->date('opening_balance_date');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_accounts');
    }
};
