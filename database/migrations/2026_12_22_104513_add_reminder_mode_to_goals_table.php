<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How a goal reminds its owner: "milestones" at 25, 50, 75 and 100% and as the date gets
     * close, or "daily" on every day nothing was saved.
     */
    public function up(): void
    {
        Schema::table('goals', function (Blueprint $table) {
            $table->string('reminder_mode', 12)->default('milestones')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('goals', function (Blueprint $table) {
            $table->dropColumn('reminder_mode');
        });
    }
};
