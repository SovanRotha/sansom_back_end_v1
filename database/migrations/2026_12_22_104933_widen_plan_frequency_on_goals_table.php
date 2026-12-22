<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** "recommended" is eleven letters, one more than the column first allowed. */
    public function up(): void
    {
        Schema::table('goals', function (Blueprint $table) {
            $table->string('plan_frequency', 20)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('goals', function (Blueprint $table) {
            $table->string('plan_frequency', 10)->nullable()->change();
        });
    }
};
