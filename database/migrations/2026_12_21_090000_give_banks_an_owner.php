<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite rebuilds the table to add the owner, which empties the bank of every account.
        $bankOfAccount = DB::table('financial_accounts')->whereNotNull('institution_id')->pluck('institution_id', 'id');
        Schema::table('financial_institutions', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->dropUnique(['code']);
        });
        foreach ($bankOfAccount->groupBy(fn (int $bank): int => $bank, true) as $bank => $accounts) {
            DB::table('financial_accounts')->whereIn('id', $accounts->keys())->update(['institution_id' => $bank]);
        }

        $everyone = DB::table('users')->orderBy('id')->pluck('id');
        foreach (DB::table('financial_institutions')->orderBy('id')->get() as $bank) {
            $users = DB::table('financial_accounts')->where('institution_id', $bank->id)->whereNotNull('user_id')
                ->distinct()->orderBy('user_id')->pluck('user_id');
            // A bank nobody uses yet stays in everyone's list, so nobody loses it.
            $owners = $users->isEmpty() ? $everyone : $users;
            if ($owners->isEmpty()) {
                continue;
            }

            DB::table('financial_institutions')->where('id', $bank->id)->update(['user_id' => $owners->first()]);
            foreach ($owners->skip(1) as $userId) {
                $copy = collect((array) $bank)->except('id')->put('user_id', $userId)->all();
                $copyId = DB::table('financial_institutions')->insertGetId($copy);
                DB::table('financial_accounts')->where('institution_id', $bank->id)->where('user_id', $userId)
                    ->update(['institution_id' => $copyId]);
            }
        }

        Schema::table('financial_institutions', function (Blueprint $table) {
            $table->unique(['user_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::table('financial_institutions', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'code']);
            $table->dropConstrainedForeignId('user_id');
            $table->unique('code');
        });
    }
};
