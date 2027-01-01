<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_properties', function (Blueprint $table) {
            // How tenants pay, printed on the bill sent to them: a bank account line and the owner's own QR picture.
            $table->string('payment_note')->nullable()->after('due_day');
            $table->mediumText('payment_qr')->nullable()->after('payment_note');
        });
    }

    public function down(): void
    {
        Schema::table('rental_properties', function (Blueprint $table) {
            $table->dropColumn(['payment_note', 'payment_qr']);
        });
    }
};
