<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A saving plan splits what is left of a goal into dated amounts. A step is ticked off by the
     * contribution that saved it, and is open again when that contribution is deleted.
     */
    public function up(): void
    {
        Schema::create('goal_plan_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goal_id')->constrained()->cascadeOnDelete();
            $table->date('due_date');
            $table->decimal('amount', 19, 4);
            $table->foreignId('goal_contribution_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['goal_id', 'due_date']);
        });

        Schema::table('goals', function (Blueprint $table) {
            $table->string('plan_frequency', 10)->nullable()->after('target_date');
        });
    }

    public function down(): void
    {
        Schema::table('goals', function (Blueprint $table) {
            $table->dropColumn('plan_frequency');
        });

        Schema::dropIfExists('goal_plan_steps');
    }
};
