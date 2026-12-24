<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_preferences', function (Blueprint $table) {
            // Who opened the link, so the website can show which Telegram account gets the alerts.
            $table->string('telegram_username', 64)->nullable();
            $table->string('telegram_name', 128)->nullable();
            // What the bot recorded from the last message, so /undo can take it back.
            $table->json('telegram_last_transaction_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('notification_preferences', function (Blueprint $table) {
            $table->dropColumn(['telegram_username', 'telegram_name', 'telegram_last_transaction_ids']);
        });
    }
};
