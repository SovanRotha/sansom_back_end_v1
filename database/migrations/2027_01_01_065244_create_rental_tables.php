<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Rooms that an owner rents out. Each month a room gets a bill: its rent, the electricity and
     * water used since the last meter reading, and fixed fees. A payment on a bill is also an
     * income transaction in the account the money went into, so balances stay right.
     */
    public function up(): void
    {
        Schema::create('rental_properties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('address')->nullable();
            // Rent, deposits and bill totals are in this currency.
            $table->foreignId('currency_id')->constrained()->restrictOnDelete();
            // Where rent is usually paid into; a payment can still choose another account.
            $table->foreignId('account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            // Electricity and water prices are in this currency, usually riel.
            $table->foreignId('utility_currency_id')->nullable()->constrained('currencies')->nullOnDelete();
            $table->decimal('electricity_rate', 19, 4)->nullable();
            $table->decimal('water_rate', 19, 4)->nullable();
            // Fixed monthly fees such as trash or Wi-Fi: [{name, amount, currency_id}].
            $table->json('fees')->nullable();
            $table->unsignedTinyInteger('due_day')->default(5);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('rental_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('rental_properties')->cascadeOnDelete();
            $table->string('name', 50);
            $table->decimal('rent_amount', 19, 4);
            // Empty when the room uses the property's prices.
            $table->decimal('electricity_rate', 19, 4)->nullable();
            $table->decimal('water_rate', 19, 4)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('rental_tenants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained('rental_rooms')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('phone', 30)->nullable();
            $table->date('move_in_date');
            $table->date('contract_end_date')->nullable();
            $table->date('move_out_date')->nullable();
            // Held for the tenant, in the property's currency. It is not income.
            $table->decimal('deposit_amount', 19, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['room_id', 'move_out_date']);
        });

        Schema::create('rental_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained('rental_rooms')->cascadeOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained('rental_tenants')->nullOnDelete();
            // The first day of the month the bill is for.
            $table->date('period');
            $table->date('due_date');
            // What the bill is made of, as it was worked out: [{kind, label, amount, currency_id, ...}].
            $table->json('lines');
            $table->decimal('total_amount', 19, 4);
            $table->foreignId('currency_id')->constrained()->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['room_id', 'period']);
        });

        Schema::create('rental_meter_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained('rental_rooms')->cascadeOnDelete();
            // The bill this reading was taken for. Empty for the starting reading of a meter.
            $table->foreignId('bill_id')->nullable()->constrained('rental_bills')->cascadeOnDelete();
            $table->string('meter', 20);
            $table->decimal('reading', 19, 4);
            $table->date('read_on');
            $table->timestamps();

            $table->index(['room_id', 'meter', 'read_on']);
        });

        Schema::create('rental_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained('rental_bills')->cascadeOnDelete();
            // In the bill's currency.
            $table->decimal('amount', 19, 4);
            $table->date('paid_on');
            $table->foreignId('account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            $table->foreignId('transaction_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_payments');
        Schema::dropIfExists('rental_meter_readings');
        Schema::dropIfExists('rental_bills');
        Schema::dropIfExists('rental_tenants');
        Schema::dropIfExists('rental_rooms');
        Schema::dropIfExists('rental_properties');
    }
};
