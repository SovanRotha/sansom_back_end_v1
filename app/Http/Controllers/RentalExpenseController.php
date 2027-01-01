<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use App\Models\FinancialAccount;
use App\Models\RentalExpense;
use App\Models\RentalProperty;
use App\Models\Transaction;
use App\Rules\Own;
use App\Services\AccountBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What an owner pays out for a property: the EDC bill, water, repairs. Paid from an account,
 * it is also an expense transaction there, so the balance and the reports count it.
 */
class RentalExpenseController extends Controller
{
    private const RELATIONS = ['currency', 'account'];

    public function __construct(private readonly AccountBalanceService $balances) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['nullable', 'date_format:Y-m'],
            'property_id' => ['nullable', 'integer'],
        ]);

        return response()->json([
            'data' => RentalExpense::query()
                ->with(self::RELATIONS)
                ->when(isset($validated['period']), fn ($query) => $query->whereDate('period', $validated['period'].'-01'))
                ->when(isset($validated['property_id']), fn ($query) => $query->where('property_id', $validated['property_id']))
                ->orderByDesc('spent_on')
                ->orderByDesc('id')
                ->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'property_id' => ['required', 'integer', new Own(RentalProperty::class)],
            'category' => ['required', Rule::in(RentalExpense::CATEGORIES)],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency_id' => ['required', 'integer', new Own(Currency::class)],
            'spent_on' => ['required', 'date'],
            'period' => ['nullable', 'date_format:Y-m'],
            'account_id' => ['nullable', 'integer', new Own(FinancialAccount::class)],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $values = [
            ...$validated,
            'period' => CarbonImmutable::parse(($validated['period'] ?? substr($validated['spent_on'], 0, 7)).'-01')->toDateString(),
        ];

        $expense = isset($validated['account_id'])
            ? $this->balances->guard(
                [$validated['account_id']],
                $request->user(),
                fn (Collection $accounts): RentalExpense => $this->createPaid($values, $accounts->get($validated['account_id'])),
                'account_id',
            )
            : RentalExpense::query()->create($values);

        return response()->json(['data' => $expense->load(self::RELATIONS)], 201);
    }

    /** Its expense transaction goes too, so the money is back in the account. */
    public function destroy(Request $request, RentalExpense $rentalExpense): JsonResponse
    {
        $transaction = $rentalExpense->transaction;
        if ($transaction === null) {
            $rentalExpense->delete();
        } else {
            $this->balances->guard(
                [$transaction->account_id],
                $request->user(),
                function () use ($rentalExpense, $transaction): void {
                    $rentalExpense->delete();
                    $transaction->delete();
                },
            );
        }

        return response()->json(status: 204);
    }

    /** @param  array<string, mixed>  $values */
    private function createPaid(array $values, FinancialAccount $account): RentalExpense
    {
        $expense = RentalExpense::query()->create($values);
        $property = RentalProperty::query()->findOrFail($expense->property_id);
        $transaction = Transaction::query()->create([
            'user_id' => $property->user_id,
            'account_id' => $account->id,
            'amount' => $this->balances->convert((float) $expense->amount, $account, (int) $expense->currency_id, $expense->spent_on, 'account_id'),
            'currency_id' => $account->currency_id,
            'transaction_date' => $expense->spent_on->toDateString(),
            'description' => 'Rental cost · '.$property->name.' · '.ucfirst($expense->category).' · '.$expense->period->format('F Y'),
            'type' => 'expense',
        ]);
        $expense->update(['transaction_id' => $transaction->id]);

        return $expense;
    }
}
