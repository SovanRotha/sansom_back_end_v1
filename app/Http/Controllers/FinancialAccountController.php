<?php

namespace App\Http\Controllers;

use App\Enums\FinancialAccountType;
use App\Models\FinancialAccount;
use App\Models\User;
use App\Services\AccountBalanceService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FinancialAccountController extends Controller
{
    public function __construct(private AccountBalanceService $balances) {}

    public function types(): JsonResponse
    {
        return response()->json([
            'data' => array_map(
                fn (FinancialAccountType $type) => [
                    'value' => $type->value,
                    'label' => $type->label(),
                ],
                FinancialAccountType::cases(),
            ),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->withBalances(FinancialAccount::query()->with(['institution', 'currency'])->get(), $request->user()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'institution_id' => ['nullable', 'integer', 'exists:financial_institutions,id'],
            'currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'name' => ['required', 'string', 'max:100'],
            'account_type' => ['required', Rule::enum(FinancialAccountType::class)],
            'account_number_masked' => ['nullable', 'string', 'max:50'],
            'opening_balance' => ['sometimes', 'numeric'],
            'opening_balance_date' => ['required', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            ...$this->termRules($request),
        ]);

        $account = FinancialAccount::query()->create($this->withTerm($validated, $request->input('account_type')));

        return response()->json([
            'data' => $this->withBalance($account->refresh(), $request->user()),
        ], 201);
    }

    public function show(Request $request, FinancialAccount $financialAccount): JsonResponse
    {
        return response()->json([
            'data' => $this->withBalance($financialAccount, $request->user()),
        ]);
    }

    public function update(Request $request, FinancialAccount $financialAccount): JsonResponse
    {
        $validated = $request->validate([
            'institution_id' => ['sometimes', 'nullable', 'integer', 'exists:financial_institutions,id'],
            'currency_id' => ['sometimes', 'required', 'integer', 'exists:currencies,id'],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'account_type' => ['sometimes', 'required', Rule::enum(FinancialAccountType::class)],
            'account_number_masked' => ['sometimes', 'nullable', 'string', 'max:50'],
            'opening_balance' => ['sometimes', 'numeric'],
            'opening_balance_date' => ['sometimes', 'required', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            ...$this->termRules($request, $financialAccount),
        ]);

        $financialAccount->update($this->withTerm($validated, $request->input('account_type', $financialAccount->account_type)));

        return response()->json([
            'data' => $this->withBalance($financialAccount->refresh(), $request->user()),
        ]);
    }

    public function destroy(FinancialAccount $financialAccount): JsonResponse
    {
        $financialAccount->delete();

        return response()->json(status: 204);
    }

    /** @return array<string, array<int, mixed>> */
    private function termRules(Request $request, ?FinancialAccount $account = null): array
    {
        $isFixed = $request->input('account_type', $account?->account_type) === FinancialAccountType::FixedSavings->value;
        $presence = match (true) {
            ! $isFixed => ['nullable'],
            $account?->term_length === null => ['required'],
            default => ['sometimes', 'required'],
        };

        return [
            'term_length' => [...$presence, 'integer', 'between:1,600'],
            'term_unit' => [...$presence, Rule::in(['month', 'year'])],
        ];
    }

    /**
     * Only fixed savings keep a term.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function withTerm(array $validated, string $accountType): array
    {
        return $accountType === FinancialAccountType::FixedSavings->value
            ? $validated
            : [...$validated, 'term_length' => null, 'term_unit' => null];
    }

    private function withBalance(FinancialAccount $account, User $user): FinancialAccount
    {
        return $this->withBalances(new Collection([$account->load(['institution', 'currency'])]), $user)->first();
    }

    /**
     * @param  Collection<int, FinancialAccount>  $accounts
     * @return Collection<int, FinancialAccount>
     */
    private function withBalances(Collection $accounts, User $user): Collection
    {
        $balances = $this->balances->current($accounts, $user);

        return $accounts->each(fn (FinancialAccount $account): FinancialAccount => $account->forceFill([
            'current_balance' => $balances[$account->id],
            'matures_on' => $account->maturesOn()?->toDateString(),
            'is_locked' => $account->isLocked($user->timezone()),
        ]));
    }
}
