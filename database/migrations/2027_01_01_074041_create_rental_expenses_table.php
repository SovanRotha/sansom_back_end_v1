<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What an owner pays out for a property, such as the EDC electricity bill or a repair. */
    public function up(): void
    {
        Schema::create('rental_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('rental_properties')->cascadeOnDelete();
            // electricity, water, repair, cleaning, internet, tax or other.
            $table->string('category', 20);
            $table->decimal('amount', 19, 4);
            $table->foreignId('currency_id')->constrained()->restrictOnDelete();
            // The month it is for, as its first day: the EDC bill paid in February can be January's.
            $table->date('period');
            $table->date('spent_on');
            // Paid from an account: the money also leaves it as an expense transaction.
            $table->foreignId('account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            $table->foreignId('transaction_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->index(['property_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_expenses');
    }
};
