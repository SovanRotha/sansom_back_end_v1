<?php

namespace App\Http\Controllers;

use App\Models\FinancialAccount;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Rules\Own;
use App\Services\AccountBalanceService;
use App\Services\NotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransactionController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Transaction::query()->with(['account', 'category', 'currency', 'recurringRule', 'transferAccount', 'goalContribution'])->get()]);
    }

    public function store(Request $request, NotificationService $notifications, AccountBalanceService $balances): JsonResponse
    {
        $validated = $request->validate([
            'account_id' => ['required', 'integer', new Own(FinancialAccount::class)],
            'category_id' => ['nullable', 'integer', new Own(TransactionCategory::class)],
            'amount' => ['required', 'numeric', 'gt:0'],
            'transaction_date' => ['required', 'date'],
            'description' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'type' => ['required', 'string', 'max:20'],
            'transfer_account_id' => ['nullable', 'integer', new Own(FinancialAccount::class)],
            'transfer_amount' => ['nullable', 'numeric', 'gt:0'],
            'is_recurring' => ['sometimes', 'boolean'],
            'recurring_rule_id' => ['nullable', 'integer', new Own(RecurringTransaction::class)],
        ]);

        $transaction = $balances->guard(
            [$validated['account_id'], $validated['transfer_account_id'] ?? null],
            $request->user(),
            fn (Collection $accounts): Transaction => Transaction::query()->create([
                ...$validated,
                ...$this->accountValues($validated, $accounts, $balances),
            ]),
        );

        $type = strtolower($transaction->type);
        $label = match (true) {
            str_contains($type, 'income') => 'Income',
            str_contains($type, 'transfer') => 'Transfer',
            str_contains($type, 'payment') => 'Payment',
            default => 'Expense',
        };
        $notifications->send(
            (int) $request->user()->id,
            'transaction',
            $label.' recorded',
            ($transaction->description ?: $label).' of '.$transaction->amount.' was recorded.',
            ['transaction_id' => $transaction->id, 'type' => $transaction->type, 'amount' => $transaction->amount],
            null,
            'transaction:'.$transaction->id.':created',
        );

        return response()->json(['data' => $transaction->load(['account', 'category', 'currency', 'recurringRule', 'transferAccount'])], 201);
    }

    public function show(Transaction $transaction): JsonResponse
    {
        return response()->json(['data' => $transaction->load(['account', 'category', 'currency', 'recurringRule', 'transferAccount'])]);
    }

    public function update(Request $request, Transaction $transaction, AccountBalanceService $balances): JsonResponse
    {
        $validated = $request->validate([
            'account_id' => ['sometimes', 'required', 'integer', new Own(FinancialAccount::class)],
            'category_id' => ['sometimes', 'nullable', 'integer', new Own(TransactionCategory::class)],
            'amount' => ['sometimes', 'required', 'numeric', 'gt:0'],
            'transaction_date' => ['sometimes', 'required', 'date'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'type' => ['sometimes', 'required', 'string', 'max:20'],
            'transfer_account_id' => ['sometimes', 'nullable', 'integer', new Own(FinancialAccount::class)],
            'transfer_amount' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'is_recurring' => ['sometimes', 'boolean'],
            'recurring_rule_id' => ['sometimes', 'nullable', 'integer', new Own(RecurringTransaction::class)],
        ]);

        $transaction = DB::transaction(function () use ($transaction, $validated, $request, $balances): Transaction {
            $lockedTransaction = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);
            $values = [...$lockedTransaction->getAttributes(), ...$validated];
            if (! array_key_exists('transfer_amount', $validated) && $this->changesMoney($lockedTransaction, $validated)) {
                $values['transfer_amount'] = null;
            }

            return $balances->guard(
                [
                    $lockedTransaction->account_id,
                    $lockedTransaction->transfer_account_id,
                    $values['account_id'],
                    $values['transfer_account_id'],
                ],
                $request->user(),
                function (Collection $accounts) use ($lockedTransaction, $validated, $values, $balances): Transaction {
                    if ($this->changesMoney($lockedTransaction, $validated)) {
                        $this->refuseGoalDeposit($lockedTransaction);
                        $validated = [...$validated, ...$this->accountValues($values, $accounts, $balances)];
                    }
                    $lockedTransaction->update($validated);

                    return $lockedTransaction;
                },
            );
        });

        return response()->json(['data' => $transaction->refresh()->load(['account', 'category', 'currency', 'recurringRule', 'transferAccount'])]);
    }

    public function destroy(Request $request, Transaction $transaction, AccountBalanceService $balances): JsonResponse
    {
        $this->refuseGoalDeposit($transaction);
        $balances->guard(
            [$transaction->account_id, $transaction->transfer_account_id],
            $request->user(),
            fn (): ?bool => $transaction->delete(),
        );

        return response()->json(status: 204);
    }

    /** @param  array<string, mixed>  $validated */
    private function changesMoney(Transaction $transaction, array $validated): bool
    {
        return (clone $transaction)
            ->fill($validated)
            ->isDirty(['account_id', 'amount', 'type', 'transaction_date', 'transfer_account_id', 'transfer_amount']);
    }

    /**
     * Fill in what the chosen accounts decide: the currency, and where a transfer arrives.
     *
     * @param  array<string, mixed>  $values
     * @param  Collection<int, FinancialAccount>  $accounts
     * @return array{currency_id: int, transfer_account_id: int|null, transfer_amount: float|null}
     */
    private function accountValues(array $values, Collection $accounts, AccountBalanceService $balances): array
    {
        $account = $accounts->get($values['account_id']);
        $result = ['currency_id' => $account->currency_id, 'transfer_account_id' => null, 'transfer_amount' => null];
        if (! str_contains(strtolower($values['type']), 'transfer')) {
            return $result;
        }

        $destination = $accounts->get($values['transfer_account_id'] ?? null);
        if ($destination === null || $destination->is($account)) {
            throw ValidationException::withMessages([
                'transfer_account_id' => [$destination === null
                    ? 'Choose the account that receives this transfer.'
                    : 'Choose two different accounts for a transfer.'],
            ]);
        }
        $result['transfer_account_id'] = $destination->id;
        if ($destination->currency_id !== $account->currency_id) {
            $result['transfer_amount'] = isset($values['transfer_amount'])
                ? (float) $values['transfer_amount']
                : $this->receivedAmount($values, $account, $destination, $balances);
        }

        return $result;
    }

    /** @param  array<string, mixed>  $values */
    private function receivedAmount(array $values, FinancialAccount $account, FinancialAccount $destination, AccountBalanceService $balances): float
    {
        $rate = $balances->exchangeRate($account->currency_id, $destination->currency_id, CarbonImmutable::parse($values['transaction_date']));
        if ($rate === null) {
            throw ValidationException::withMessages([
                'transfer_amount' => ["Enter how much arrives in {$destination->name} in {$destination->currency?->code}."],
            ]);
        }

        return round((float) $values['amount'] * $rate, 4);
    }

    private function refuseGoalDeposit(Transaction $transaction): void
    {
        if ($transaction->goalContribution()->exists()) {
            throw ValidationException::withMessages([
                'amount' => ['This was saved to a goal. Change or delete it under Savings goals, in Contributions.'],
            ]);
        }
        if ($transaction->rentalPayment()->exists()) {
            throw ValidationException::withMessages([
                'amount' => ['This is a rent payment. Change or delete it under Rentals, on its bill.'],
            ]);
        }
        if ($transaction->rentalExpense()->exists()) {
            throw ValidationException::withMessages([
                'amount' => ['This is a rental property cost. Change or delete it under Rentals, in the property\'s costs.'],
            ]);
        }
    }
}
