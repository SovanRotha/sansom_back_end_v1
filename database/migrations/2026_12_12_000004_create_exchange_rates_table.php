<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('base_currency_id')->constrained('currencies')->restrictOnDelete();
            $table->foreignId('target_currency_id')->constrained('currencies')->restrictOnDelete();
            $table->decimal('rate', 19, 8);
            $table->date('effective_date');
            $table->string('source', 100)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(
                ['base_currency_id', 'target_currency_id', 'effective_date'],
                'exchange_rates_currency_date_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
