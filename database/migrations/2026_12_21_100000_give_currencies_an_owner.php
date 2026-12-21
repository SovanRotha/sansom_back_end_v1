<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Everyone gets their own currencies. Exchange rates come from FastForex and are the same for
 * everyone, so they are saved once by currency code and each person sees the ones between their own currencies.
 */
return new class extends Migration
{
    /** Every record that uses a currency, and the column that holds it. */
    private const array USES = [
        ['financial_accounts', 'currency_id'],
        ['transactions', 'currency_id'],
        ['recurring_transactions', 'currency_id'],
        ['bill_reminders', 'currency_id'],
        ['budgets', 'currency_id'],
        ['goals', 'currency_id'],
        ['user_settings', 'default_currency_id'],
    ];

    /** The same as Currency::STARTERS today, written out so later changes there do not change this step. */
    private const array STARTERS = [
        ['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2, 'is_active' => true],
        ['code' => 'KHR', 'name' => 'Cambodian Riel', 'symbol' => '៛', 'decimal_places' => 0, 'is_active' => true],
    ];

    public function up(): void
    {
        Schema::table('exchange_rates', function (Blueprint $table) {
            $table->string('base_code', 3)->nullable()->after('id');
            $table->string('target_code', 3)->nullable()->after('base_code');
        });
        $codes = DB::table('currencies')->pluck('code', 'id')->map(fn (string $code): string => strtoupper(trim($code)));
        foreach (DB::table('exchange_rates')->get(['id', 'base_currency_id', 'target_currency_id']) as $rate) {
            DB::table('exchange_rates')->where('id', $rate->id)->update([
                'base_code' => $codes[$rate->base_currency_id],
                'target_code' => $codes[$rate->target_currency_id],
            ]);
        }
        Schema::table('exchange_rates', function (Blueprint $table) {
            $table->dropUnique('exchange_rates_currency_date_unique');
            $table->dropConstrainedForeignId('base_currency_id');
            $table->dropConstrainedForeignId('target_currency_id');
            $table->string('base_code', 3)->nullable(false)->change();
            $table->string('target_code', 3)->nullable(false)->change();
            $table->unique(['base_code', 'target_code', 'effective_date']);
        });

        Schema::table('currencies', function (Blueprint $table) {
            // The admin removes a person's currencies after the rest of their records.
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->dropUnique(['code']);
        });

        $everyone = DB::table('users')->orderBy('id')->pluck('id');
        foreach (DB::table('currencies')->orderBy('id')->get() as $currency) {
            $users = $this->usersOf($currency->id);
            // A currency nobody uses yet stays in everyone's list, so nobody loses it.
            $owners = $users->isEmpty() ? $everyone : $users;
            if ($owners->isEmpty()) {
                continue;
            }

            DB::table('currencies')->where('id', $currency->id)->update(['user_id' => $owners->first()]);
            foreach ($owners->skip(1) as $userId) {
                $copyId = DB::table('currencies')->insertGetId(collect((array) $currency)->except('id')->put('user_id', $userId)->all());
                foreach (self::USES as [$table, $column]) {
                    DB::table($table)->where($column, $currency->id)->where('user_id', $userId)->update([$column => $copyId]);
                }
            }
        }

        // Someone who never used a currency starts like a new person, so they can add an account.
        foreach ($everyone->diff(DB::table('currencies')->whereNotNull('user_id')->pluck('user_id')) as $userId) {
            foreach (self::STARTERS as $currency) {
                DB::table('currencies')->insert([...$currency, 'user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        Schema::table('currencies', function (Blueprint $table) {
            $table->unique(['user_id', 'code']);
        });
    }

    public function down(): void
    {
        // Copies of the same currency become one shared currency again.
        $kept = DB::table('currencies')->orderBy('id')->get(['id', 'code'])
            ->groupBy(fn (object $currency): string => strtoupper(trim($currency->code)));
        foreach ($kept as $copies) {
            $others = $copies->skip(1)->pluck('id');
            foreach (self::USES as [$table, $column]) {
                DB::table($table)->whereIn($column, $others)->update([$column => $copies->first()->id]);
            }
            DB::table('currencies')->whereIn('id', $others)->delete();
        }
        Schema::table('currencies', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'code']);
            $table->dropConstrainedForeignId('user_id');
            $table->unique('code');
        });

        $ids = $kept->map(fn (Collection $copies): int => $copies->first()->id);
        DB::table('exchange_rates')->whereNotIn('base_code', $ids->keys())->orWhereNotIn('target_code', $ids->keys())->delete();
        Schema::table('exchange_rates', function (Blueprint $table) {
            $table->foreignId('base_currency_id')->nullable()->after('id')->constrained('currencies')->restrictOnDelete();
            $table->foreignId('target_currency_id')->nullable()->after('base_currency_id')->constrained('currencies')->restrictOnDelete();
        });
        foreach (DB::table('exchange_rates')->get(['id', 'base_code', 'target_code']) as $rate) {
            DB::table('exchange_rates')->where('id', $rate->id)->update([
                'base_currency_id' => $ids[$rate->base_code],
                'target_currency_id' => $ids[$rate->target_code],
            ]);
        }
        Schema::table('exchange_rates', function (Blueprint $table) {
            $table->dropUnique(['base_code', 'target_code', 'effective_date']);
            $table->dropColumn(['base_code', 'target_code']);
            $table->unique(['base_currency_id', 'target_currency_id', 'effective_date'], 'exchange_rates_currency_date_unique');
        });
    }

    /** @return Collection<int, int> */
    private function usersOf(int $currencyId): Collection
    {
        $users = collect();
        foreach (self::USES as [$table, $column]) {
            $users = $users->merge(DB::table($table)->where($column, $currencyId)->whereNotNull('user_id')->pluck('user_id'));
        }

        return $users->unique()->sort()->values();
    }
};
