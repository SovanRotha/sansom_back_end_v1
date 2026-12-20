<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Everything that shows who uses an account. */
    private const array USES = [
        ['transactions', 'account_id'],
        ['transactions', 'transfer_account_id'],
        ['transaction_imports', 'account_id'],
        ['recurring_transactions', 'account_id'],
        ['bill_reminders', 'account_id'],
        ['goals', 'account_id'],
    ];

    public function up(): void
    {
        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
        });

        $people = DB::table('users')->pluck('id');
        $onlyPerson = $people->count() === 1 ? $people->first() : null;
        foreach (DB::table('financial_accounts')->orderBy('id')->pluck('id') as $accountId) {
            // An account nobody used yet stays without an owner when it could belong to several people.
            DB::table('financial_accounts')->where('id', $accountId)->update([
                'user_id' => $onlyPerson ?? $this->mainUser($accountId),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });
    }

    private function mainUser(int $accountId): ?int
    {
        $uses = [];
        foreach (self::USES as [$table, $column]) {
            foreach (DB::table($table)->where($column, $accountId)->pluck('user_id') as $userId) {
                $uses[$userId] = ($uses[$userId] ?? 0) + 1;
            }
        }
        arsort($uses);

        return array_key_first($uses);
    }
};
