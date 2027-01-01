<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_properties', function (Blueprint $table) {
            // The day of the month the owner reads the meters, reminded on Telegram; empty means no reminder.
            $table->unsignedTinyInteger('reading_day')->nullable()->default(1)->after('due_day');
        });
    }

    public function down(): void
    {
        Schema::table('rental_properties', function (Blueprint $table) {
            $table->dropColumn('reading_day');
        });
    }
};
