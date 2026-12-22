<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\NotificationService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Tells the person, in the app and on Telegram, each time they add, change or remove one of
 * their finance records. It works on whole requests, so money that moves as a side effect,
 * such as a goal's total going up with a deposit, does not send a message of its own.
 */
class NotifyRecordChanges
{
    /** @var array<string, string> What each kind of record is called, by the start of its route name. */
    private const RECORDS = [
        'financial-institutions' => 'Bank',
        'financial-accounts' => 'Account',
        'currencies' => 'Currency',
        'transaction-categories' => 'Category',
        'transaction-tags' => 'Tag',
        'recurring-transactions' => 'Recurring transaction',
        'transactions' => 'Transaction',
        'budgets' => 'Budget',
        'budget-categories' => 'Budget category',
        'goals' => 'Savings goal',
        'goal-contributions' => 'Savings deposit',
        'goals.plan' => 'Saving plan',
        'bill-reminders' => 'Bill',
    ];

    /** @var array<string, string> */
    private const ACTIONS = ['store' => 'added', 'update' => 'updated', 'destroy' => 'removed'];

    /** @var list<string> Adding one of these already sends a message of its own. */
    private const TOLD_ELSEWHERE = ['transactions.store', 'bill-reminders.store', 'recurring-transactions.store'];

    /** @var list<string> Fields that change without the person changing them. */
    private const IGNORED_FIELDS = ['id', 'user_id', 'created_at', 'updated_at', 'spent_amount', 'last_processed_at'];

    private const AMOUNT_FIELDS = ['amount', 'target_amount', 'total_amount', 'allocated_amount', 'opening_balance'];

    private const DATE_FIELDS = ['due_date', 'next_due_date', 'target_date', 'transaction_date', 'contribution_date', 'start_date'];

    public function __construct(private readonly NotificationService $notifications) {}

    public function handle(Request $request, Closure $next): Response
    {
        $routeName = (string) $request->route()?->getName();
        $resource = substr($routeName, 0, (int) strrpos($routeName, '.'));
        $action = substr($routeName, (int) strrpos($routeName, '.') + 1);
        if (! isset(self::RECORDS[$resource], self::ACTIONS[$action]) || in_array($routeName, self::TOLD_ELSEWHERE, true)) {
            return $next($request);
        }

        $record = collect($request->route()->parameters())->first(fn (mixed $value): bool => $value instanceof Model);
        // A copy, so the relations loaded here do not end up in the answer.
        $before = $record instanceof Model ? (clone $record)->loadMissing($this->relationsOf($record))->toArray() : [];

        $response = $next($request);

        $user = $request->user();
        if (! $response->isSuccessful() || ! $user instanceof User) {
            return $response;
        }

        try {
            $after = $response instanceof JsonResponse ? $response->getData(true)['data'] ?? [] : [];
            $this->tell($user, $resource, $action, is_array($after) ? $after : [], $before, array_keys($request->all()));
        } catch (Throwable $exception) {
            // A message that cannot be made must never undo the change itself.
            report($exception);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $before
     * @param  list<string>  $sentFields
     */
    private function tell(User $user, string $resource, string $action, array $after, array $before, array $sentFields): void
    {
        $record = $action === 'destroy' || $after === [] ? $before : $after;
        if ($resource === 'goals.plan') {
            // The plan belongs to the goal; what was made is its steps.
            $record = ['name' => $after['goal']['name'] ?? $before['name'] ?? null, 'steps' => count($after['steps'] ?? [])];
        }

        $changes = $action === 'update' ? $this->changes($before, $after, $sentFields) : [];
        if ($action === 'update' && ($changes === [] || ($resource === 'bill-reminders' && array_diff($changes, ['is paid', 'paid at']) === []))) {
            return;
        }

        $kind = self::RECORDS[$resource];
        $verb = self::ACTIONS[$action];
        $name = $this->nameOf($resource, $record);
        $subject = $name === null ? 'A '.strtolower($kind) : '“'.$name.'”';
        $details = array_filter([
            'name' => $name,
            'amount' => $this->amountOf($record),
            'date' => $this->dateOf($record, $user),
            'steps' => ($record['steps'] ?? 0) > 0 ? $record['steps'].' steps' : null,
            'changes' => $changes === [] ? null : 'Changed: '.implode(', ', $changes),
        ]);

        $this->notifications->send(
            (int) $user->id,
            'record_change',
            $kind.' '.$verb,
            $subject.' was '.$verb.($changes === [] ? '.' : ': '.implode(', ', $changes).'.'),
            ['record' => $resource, 'action' => $verb, ...$details],
            'activity_alerts',
        );
    }

    /** @return list<string> */
    private function relationsOf(Model $record): array
    {
        return array_values(array_filter(
            ['currency', 'goal', 'category'],
            fn (string $relation): bool => method_exists($record, $relation),
        ));
    }

    /**
     * The fields the person sent that now hold something else, in words.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  list<string>  $sentFields
     * @return list<string>
     */
    private function changes(array $before, array $after, array $sentFields): array
    {
        $changed = [];
        foreach ($sentFields as $field) {
            if (in_array($field, self::IGNORED_FIELDS, true) || ! array_key_exists($field, $after) || ! array_key_exists($field, $before)) {
                continue;
            }
            if (json_encode($before[$field]) !== json_encode($after[$field])) {
                $changed[] = str_replace('_', ' ', preg_replace('/_id$/', '', $field) ?? $field);
            }
        }

        return $changed;
    }

    /** @param  array<string, mixed>  $record */
    private function nameOf(string $resource, array $record): ?string
    {
        $name = match ($resource) {
            'goal-contributions' => isset($record['goal']['name']) ? 'To '.$record['goal']['name'] : null,
            'budget-categories' => $record['category']['name'] ?? null,
            'currencies' => $record['code'] ?? null,
            'transactions', 'recurring-transactions' => $record['description'] ?? (isset($record['type']) ? ucfirst((string) $record['type']) : null),
            default => $record['name'] ?? $record['description'] ?? null,
        };

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    /** @param  array<string, mixed>  $record */
    private function amountOf(array $record): ?string
    {
        foreach (self::AMOUNT_FIELDS as $field) {
            if (isset($record[$field]) && is_numeric($record[$field])) {
                $amount = (float) $record[$field];
                $currency = $record['currency'] ?? $record['goal']['currency'] ?? null;
                $decimals = fmod($amount, 1.0) === 0.0 ? 0 : max(2, (int) ($currency['decimal_places'] ?? 2));
                $unit = is_array($currency) ? (($currency['symbol'] ?? null) ?: ($currency['code'] ?? '')) : '';

                return trim(number_format($amount, $decimals).' '.$unit);
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $record */
    private function dateOf(array $record, User $user): ?string
    {
        foreach (self::DATE_FIELDS as $field) {
            if (isset($record[$field]) && is_string($record[$field])) {
                return CarbonImmutable::parse($record[$field])->setTimezone($user->timezone())->format('j M Y');
            }
        }

        return null;
    }
}
