<?php

namespace App\Services;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\BillReminder;
use App\Models\Budget;
use App\Models\FinancialAccount;
use App\Models\Goal;
use App\Models\ImportedTransaction;
use App\Models\NotificationPreference;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\TransactionImport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * How Sansom is used, in counts only. Nothing here may reveal an amount, a balance or a chat.
 */
class AdminStatistics
{
    private const string TIMEZONE = 'Asia/Phnom_Penh';

    private const int HOURS_PER_BLOCK = 3;

    private const int LONGEST_LIST = 5;

    /** @return array<string, mixed> */
    public function forLastDays(int $days): array
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $start = $today->subDays($days - 1);
        $previousStart = $start->subDays($days);

        // Each source is a list of moments: when something happened, and who did it.
        $sources = [
            'transactions' => $this->moments(Transaction::query(), $previousStart),
            'uploads' => $this->moments(TransactionImport::query(), $previousStart),
            'ai_questions' => $this->moments(
                AiMessage::query()->where('role', 'user')->join('ai_conversations', 'ai_conversations.id', '=', 'ai_messages.conversation_id'),
                $previousStart,
                'ai_messages.created_at',
            ),
        ];
        $joined = $this->moments(User::query(), $previousStart, userColumn: 'id');
        $now = fn (Collection $moments): Collection => $moments->filter(fn (array $moment): bool => $moment['at'] >= $start);
        $before = fn (Collection $moments): Collection => $moments->filter(fn (array $moment): bool => $moment['at'] < $start);
        $all = collect($sources)->flatten(1);
        $people = fn (Collection $moments): int => $moments->pluck('user_id')->unique()->count();
        $totalPeople = User::query()->count();

        return [
            'period' => ['days' => $days, 'from' => $start->toDateString(), 'to' => $today->toDateString()],
            'people' => [
                'total' => $totalPeople,
                'blocked' => User::query()->whereNotNull('blocked_at')->count(),
                'new' => $now($joined)->count(),
            ],
            'active_people' => ['current' => $people($now($all)), 'previous' => $people($before($all))],
            'activity' => collect($sources)->map(fn (Collection $moments): array => [
                'current' => $now($moments)->count(),
                'previous' => $before($moments)->count(),
            ])->all(),
            'days' => $this->days($start, $days, $sources, $joined, $totalPeople),
            'transaction_kinds' => $this->transactionKinds($start),
            'transactions_from_uploads' => ImportedTransaction::query()
                ->whereHas('transaction', fn (Builder $query): Builder => $query->where('created_at', '>=', $start->utc()))
                ->count(),
            'upload_results' => $this->uploadResults($start),
            'times' => $this->times($now($all)),
            'features' => $this->features(),
            'banks' => $this->largest(FinancialAccount::query()->with('institution:id,name')->get(['id', 'institution_id']), fn (FinancialAccount $account): string => $account->institution?->name ?? 'No bank'),
            'currencies' => $this->largest(FinancialAccount::query()->with('currency:id,code')->get(['id', 'currency_id']), fn (FinancialAccount $account): string => $account->currency?->code ?? 'Unknown'),
            'most_active' => $this->mostActive($now($all)),
        ];
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @return Collection<int, array{at: CarbonImmutable, user_id: int}>
     */
    private function moments(Builder $query, CarbonImmutable $since, string $dateColumn = 'created_at', string $userColumn = 'user_id'): Collection
    {
        return $query->where($dateColumn, '>=', $since->utc())
            ->toBase()
            ->get(["{$dateColumn} as at", "{$userColumn} as user_id"])
            ->map(fn (object $row): array => [
                'at' => CarbonImmutable::parse($row->at, 'UTC')->setTimezone(self::TIMEZONE),
                'user_id' => (int) $row->user_id,
            ]);
    }

    /**
     * @param  array<string, Collection<int, array{at: CarbonImmutable, user_id: int}>>  $sources
     * @param  Collection<int, array{at: CarbonImmutable, user_id: int}>  $joined
     * @return array<int, array<string, int|string>>
     */
    private function days(CarbonImmutable $start, int $days, array $sources, Collection $joined, int $totalPeople): array
    {
        $byDay = fn (Collection $moments): Collection => $moments->groupBy(fn (array $moment): string => $moment['at']->toDateString());
        $perSource = array_map($byDay, $sources);
        $active = $byDay(collect($sources)->flatten(1));
        $joinedPerDay = $byDay($joined->filter(fn (array $moment): bool => $moment['at'] >= $start));
        $people = $totalPeople - $joinedPerDay->flatten(1)->count();

        $result = [];
        for ($offset = 0; $offset < $days; $offset++) {
            $day = $start->addDays($offset)->toDateString();
            $people += $joinedPerDay->get($day)?->count() ?? 0;
            $result[] = [
                'date' => $day,
                'people' => $people,
                'active_people' => $active->get($day)?->pluck('user_id')->unique()->count() ?? 0,
                ...array_map(fn (Collection $perDay): int => $perDay->get($day)?->count() ?? 0, $perSource),
            ];
        }

        return $result;
    }

    /** @return array{expense: int, income: int, transfer: int, other: int} */
    private function transactionKinds(CarbonImmutable $start): array
    {
        $kinds = ['expense' => 0, 'income' => 0, 'transfer' => 0, 'other' => 0];
        $types = Transaction::query()->where('created_at', '>=', $start->utc())->toBase()
            ->selectRaw('lower(type) as kind, count(*) as total')->groupByRaw('lower(type)')->pluck('total', 'kind');
        foreach ($types as $type => $total) {
            $kind = collect(['income', 'expense', 'transfer'])->first(fn (string $known): bool => str_contains($type, $known), 'other');
            $kinds[$kind] += (int) $total;
        }

        return $kinds;
    }

    /** @return array{saved: int, not_saved: int, failed: int} */
    private function uploadResults(CarbonImmutable $start): array
    {
        $statuses = TransactionImport::query()->where('created_at', '>=', $start->utc())->toBase()
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $saved = (int) ($statuses['completed'] ?? 0);
        $failed = (int) ($statuses['failed'] ?? 0);

        return ['saved' => $saved, 'not_saved' => (int) $statuses->sum() - $saved - $failed, 'failed' => $failed];
    }

    /**
     * How much happened in each part of each weekday, Monday first.
     *
     * @param  Collection<int, array{at: CarbonImmutable, user_id: int}>  $moments
     * @return array<int, array<int, int>>
     */
    private function times(Collection $moments): array
    {
        $times = array_fill(0, 7, array_fill(0, intdiv(24, self::HOURS_PER_BLOCK), 0));
        foreach ($moments as ['at' => $at]) {
            $times[$at->dayOfWeekIso - 1][intdiv($at->hour, self::HOURS_PER_BLOCK)]++;
        }

        return $times;
    }

    /** @return array<string, int> How many people have used each part of Sansom, ever. */
    private function features(): array
    {
        return [
            ...array_map(fn (string $model): int => $model::query()->distinct()->count('user_id'), [
                'accounts' => FinancialAccount::class,
                'transactions' => Transaction::class,
                'uploads' => TransactionImport::class,
                'ai' => AiConversation::class,
                'budgets' => Budget::class,
                'goals' => Goal::class,
                'bills' => BillReminder::class,
                'recurring' => RecurringTransaction::class,
            ]),
            'telegram' => NotificationPreference::query()->whereNotNull('telegram_chat_id')->count(),
        ];
    }

    /**
     * @param  Collection<int, FinancialAccount>  $accounts
     * @param  callable(FinancialAccount): string  $name
     * @return array<int, array{name: string, accounts: int}>
     */
    private function largest(Collection $accounts, callable $name): array
    {
        $counts = $accounts->countBy($name)->sortDesc();
        $shown = $counts->take(self::LONGEST_LIST);
        $others = $counts->sum() - $shown->sum();

        return $shown->when($others > 0, fn (Collection $list): Collection => $list->put('Others', $others))
            ->map(fn (int $total, string $label): array => ['name' => $label, 'accounts' => $total])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, array{at: CarbonImmutable, user_id: int}>  $moments
     * @return array<int, array{id: int, name: string, actions: int}>
     */
    private function mostActive(Collection $moments): array
    {
        $actions = $moments->countBy('user_id')->sortDesc()->take(self::LONGEST_LIST);
        $names = User::query()->whereKey($actions->keys())->pluck('name', 'id');

        return $actions->map(fn (int $total, int $id): array => ['id' => $id, 'name' => $names[$id] ?? 'Unknown', 'actions' => $total])->values()->all();
    }
}
