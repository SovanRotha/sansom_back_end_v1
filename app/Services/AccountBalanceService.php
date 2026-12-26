<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\FinancialAccount;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Balances are never stored: each one is the opening balance plus every recorded movement,
 * also those dated before the opening day. Adding, changing or deleting a transaction therefore always keeps them right.
 */
class AccountBalanceService
{
    private const SMALLEST_AMOUNT = 0.0001;

    /**
     * What each account holds today.
     *
     * @param  Collection<int, FinancialAccount>  $accounts
     * @return array<int, float|null> Keyed by account id; null when an exchange rate is missing.
     */
    public function current(Collection $accounts, User $user): array
    {
        return array_column($this->totals($accounts, $user, false), 'balance', 'id');
    }

    /**
     * Run a change to transactions, and undo all of it when an account would run out of money
     * or when the change takes money out of a fixed savings account.
     *
     * @template TResult
     *
     * @param  array<int, int|string|null>  $accountIds  Every account the change can touch.
     * @param  Closure(Collection<int, FinancialAccount>): TResult  $change  Receives the accounts keyed by id.
     * @return TResult
     */
    public function guard(array $accountIds, User $user, Closure $change, string $errorKey = 'amount'): mixed
    {
        return DB::transaction(function () use ($accountIds, $user, $change, $errorKey): mixed {
            $accounts = FinancialAccount::query()
                ->with('currency')
                ->whereKey(array_unique(array_filter($accountIds)))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $before = $this->totals($accounts, $user, true);
            $result = $change($accounts);
            $after = $this->totals($accounts, $user, true);

            foreach ($accounts as $id => $account) {
                $message = $this->refusal($account, $before[$id], $after[$id], $user);
                if ($message !== null) {
                    throw ValidationException::withMessages([$errorKey => [$message]]);
                }
            }

            return $result;
        });
    }

    /** Convert between two currencies with the latest saved rate, or refuse when there is none. */
    public function convert(float $amount, FinancialAccount $account, int $fromCurrencyId, DateTimeInterface|string $date, string $errorKey): float
    {
        $rate = $this->exchangeRate($fromCurrencyId, (int) $account->currency_id, CarbonImmutable::parse($date));
        if ($rate === null) {
            throw ValidationException::withMessages([
                $errorKey => ["{$account->name} uses {$account->currency?->code}, and there is no saved exchange rate for it. Choose an account in the same currency."],
            ]);
        }

        return round($amount * $rate, 4);
    }

    public function exchangeRate(int $fromCurrencyId, int $toCurrencyId, CarbonImmutable $date): ?float
    {
        if ($fromCurrencyId === $toCurrencyId) {
            return 1;
        }
        // Rates are saved by code, because everyone's own US dollar has the same rate.
        $codes = Currency::query()->withoutGlobalScopes()->whereKey([$fromCurrencyId, $toCurrencyId])->pluck('code', 'id')
            ->map(fn (string $code): string => Currency::normalCode($code));
        [$from, $to] = [$codes[$fromCurrencyId] ?? null, $codes[$toCurrencyId] ?? null];
        if ($from === null || $to === null) {
            return null;
        }

        return $this->exchangeRateBetweenCodes($from, $to, $date);
    }

    /** How many of $toCode one $fromCode was worth on $date, from the saved rates; null when none is saved. */
    public function exchangeRateBetweenCodes(string $fromCode, string $toCode, CarbonImmutable $date): ?float
    {
        [$from, $to] = [Currency::normalCode($fromCode), Currency::normalCode($toCode)];
        if ($from === $to) {
            return 1;
        }
        $rate = $this->savedRate($from, $to, $date);
        if ($rate !== null) {
            return $rate;
        }
        $inverseRate = $this->savedRate($to, $from, $date);

        return $inverseRate === null ? null : 1 / $inverseRate;
    }

    private function savedRate(string $baseCode, string $targetCode, CarbonImmutable $date): ?float
    {
        $rates = ExchangeRate::query()
            ->where('base_code', $baseCode)
            ->where('target_code', $targetCode);
        // Rates are saved from the first day they were needed. Older dates use the first one.
        $rate = (float) ((clone $rates)->whereDate('effective_date', '<=', $date->toDateString())->orderByDesc('effective_date')->value('rate')
            ?? $rates->orderBy('effective_date')->value('rate'));

        return $rate > 0 ? $rate : null;
    }

    /**
     * @param  array{id: int, balance: float|null, spent: float}  $before
     * @param  array{id: int, balance: float|null, spent: float}  $after
     */
    private function refusal(FinancialAccount $account, array $before, array $after, User $user): ?string
    {
        if ($after['spent'] > $before['spent'] + self::SMALLEST_AMOUNT && $account->isLocked($user->timezone())) {
            return "{$account->name} is fixed savings until {$account->maturesOn()->format('j M Y')}, so money cannot be taken out before then.";
        }
        if ($after['balance'] === null || $before['balance'] === null) {
            return "The balance of {$account->name} cannot be checked because an exchange rate is missing.";
        }
        $isLower = $after['balance'] < $before['balance'] - self::SMALLEST_AMOUNT;
        if ($isLower && $after['balance'] < -self::SMALLEST_AMOUNT) {
            return "Not enough money in {$account->name}. It has {$this->money($before['balance'], $account)}, and this would leave it {$this->money(-$after['balance'], $account)} short.";
        }

        return null;
    }

    private function money(float $amount, FinancialAccount $account): string
    {
        return trim($account->currency?->code.' '.number_format($amount, (int) ($account->currency?->decimal_places ?? 2)));
    }

    /**
     * @param  Collection<int, FinancialAccount>  $accounts
     * @param  bool  $includePlannedSpending  Count money already set to leave on a later day.
     * @return array<int, array{id: int, balance: float|null, spent: float}>
     */
    private function totals(Collection $accounts, User $user, bool $includePlannedSpending): array
    {
        $timezone = $user->timezone();
        $today = CarbonImmutable::now($timezone)->toDateString();
        $accounts = $accounts->keyBy('id');
        $totals = $accounts->map(fn (FinancialAccount $account): array => [
            'id' => $account->id,
            'balance' => (float) $account->opening_balance,
            'spent' => 0.0,
        ])->all();

        $transactions = Transaction::query()
            ->whereIn('account_id', $accounts->keys())
            ->orWhereIn('transfer_account_id', $accounts->keys())
            ->get(['id', 'account_id', 'amount', 'currency_id', 'type', 'transaction_date', 'transfer_account_id', 'transfer_amount']);

        foreach ($transactions as $transaction) {
            $day = $this->localDay($transaction, $timezone);
            foreach ($this->movements($transaction, $accounts) as [$accountId, $amount, $currencyId]) {
                $account = $accounts->get($accountId);
                if ($account === null) {
                    continue;
                }
                if ($amount < 0) {
                    $totals[$accountId]['spent'] -= $amount;
                }
                $isLater = $day > $today && ! ($includePlannedSpending && $amount < 0);
                if ($isLater || $totals[$accountId]['balance'] === null) {
                    continue;
                }
                $rate = $this->exchangeRate($currencyId, (int) $account->currency_id, CarbonImmutable::parse($day));
                $totals[$accountId]['balance'] = $rate === null
                    ? null
                    : round($totals[$accountId]['balance'] + $amount * $rate, 4);
            }
        }

        return $totals;
    }

    /**
     * What a transaction does to each account: account id, signed amount and currency id.
     *
     * @param  Collection<int, FinancialAccount>  $accounts
     * @return array<int, array{0: int, 1: float, 2: int}>
     */
    private function movements(Transaction $transaction, Collection $accounts): array
    {
        $amount = (float) $transaction->amount;
        $currencyId = (int) $transaction->currency_id;
        $type = strtolower($transaction->type);
        if (str_contains($type, 'income')) {
            return [[$transaction->account_id, $amount, $currencyId]];
        }
        if (str_contains($type, 'expense')) {
            return [[$transaction->account_id, -$amount, $currencyId]];
        }
        if (! str_contains($type, 'transfer')) {
            return [];
        }

        $movements = [[$transaction->account_id, -$amount, $currencyId]];
        if ($transaction->transfer_account_id !== null) {
            $movements[] = $transaction->transfer_amount === null
                ? [$transaction->transfer_account_id, $amount, $currencyId]
                : [$transaction->transfer_account_id, (float) $transaction->transfer_amount, (int) $accounts->get($transaction->transfer_account_id)?->currency_id];
        }

        return $movements;
    }

    /** A transaction without a known time is stored as midnight UTC, whatever the time zone. */
    private function localDay(Transaction $transaction, string $timezone): string
    {
        $date = $transaction->transaction_date;

        return $date->format('H:i:s') === '00:00:00'
            ? $date->toDateString()
            : $date->copy()->setTimezone($timezone)->toDateString();
    }
}
