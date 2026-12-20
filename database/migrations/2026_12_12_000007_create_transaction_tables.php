<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('financial_accounts')->cascadeOnDelete();
            $table->string('file_name');
            $table->string('file_type', 50);
            $table->string('status', 20);
            $table->unsignedInteger('imported_count')->default(0);
            $table->unsignedInteger('error_count')->default(0);
            $table->text('error_log')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('financial_accounts')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('transaction_categories')->nullOnDelete();
            $table->decimal('amount', 19, 4);
            $table->foreignId('currency_id')->constrained()->restrictOnDelete();
            $table->date('transaction_date');
            $table->string('description', 255)->nullable();
            $table->text('notes')->nullable();
            $table->string('type', 20);
            $table->boolean('is_recurring')->default(false);
            $table->foreignId('recurring_rule_id')->nullable()->constrained('recurring_transactions')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('imported_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained('transaction_imports')->cascadeOnDelete();
            $table->text('raw_data');
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20);
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('transaction_tag_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('transaction_tags')->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['transaction_id', 'tag_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_tag_assignments');
        Schema::dropIfExists('imported_transactions');
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('transaction_imports');
    }
};
