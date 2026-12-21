<?php

namespace App\Http\Controllers;

use App\Enums\FinancialAccountType;
use App\Models\Currency;
use App\Models\FinancialAccount;
use App\Models\FinancialInstitution;
use App\Models\User;
use App\Rules\Own;
use App\Services\AccountBalanceService;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $this->normalizeCurrencyCode($request);
        $validated = $request->validate([
            ...$this->bankAndCurrencyRules(),
            'currency_id' => ['required_without:currency_code', 'nullable', 'integer', new Own(Currency::class)],
            'name' => ['required', 'string', 'max:100'],
            'account_type' => ['required', Rule::enum(FinancialAccountType::class)],
            'account_number_masked' => ['nullable', 'string', 'max:50'],
            'opening_balance' => ['sometimes', 'numeric'],
            'opening_balance_date' => ['required', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            ...$this->termRules($request),
        ]);

        $account = DB::transaction(fn (): FinancialAccount => FinancialAccount::query()->create(
            $this->withTerm($this->withBankAndCurrency($validated, $request), $request->input('account_type')),
        ));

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
        $this->normalizeCurrencyCode($request);
        $validated = $request->validate([
            ...$this->bankAndCurrencyRules(),
            'currency_id' => ['sometimes', 'required', 'integer', new Own(Currency::class)],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'account_type' => ['sometimes', 'required', Rule::enum(FinancialAccountType::class)],
            'account_number_masked' => ['sometimes', 'nullable', 'string', 'max:50'],
            'opening_balance' => ['sometimes', 'numeric'],
            'opening_balance_date' => ['sometimes', 'required', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            ...$this->termRules($request, $financialAccount),
        ]);

        DB::transaction(fn (): bool => $financialAccount->update(
            $this->withTerm($this->withBankAndCurrency($validated, $request), $request->input('account_type', $financialAccount->account_type)),
        ));

        return response()->json([
            'data' => $this->withBalance($financialAccount->refresh(), $request->user()),
        ]);
    }

    public function destroy(FinancialAccount $financialAccount): JsonResponse
    {
        $financialAccount->delete();

        return response()->json(status: 204);
    }

    /**
     * A bank and a currency can be chosen, or added in the same form: "new" with a name adds a bank,
     * and a currency code that the person does not have yet adds that currency.
     *
     * @return array<string, array<int, mixed>>
     */
    private function bankAndCurrencyRules(): array
    {
        return [
            'institution_id' => ['sometimes', 'nullable', 'exclude_if:institution_id,new', 'integer', new Own(FinancialInstitution::class)],
            'institution_name' => ['nullable', 'required_if:institution_id,new', 'string', 'max:255'],
            'currency_code' => ['sometimes', 'nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && Currency::details($value) === null) {
                    $fail('Choose a real currency, such as USD or KHR.');
                }
            }],
        ];
    }

    private function normalizeCurrencyCode(Request $request): void
    {
        if (is_string($request->input('currency_code'))) {
            $request->merge(['currency_code' => Currency::normalCode($request->input('currency_code')) ?: null]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function withBankAndCurrency(array $validated, Request $request): array
    {
        $bankName = trim((string) ($validated['institution_name'] ?? ''));
        if ($request->input('institution_id') === 'new' && $bankName !== '') {
            $bank = FinancialInstitution::query()->whereRaw('lower(name) = ?', [mb_strtolower($bankName)])->first();
            $validated['institution_id'] = ($bank ?? FinancialInstitution::query()->create(['name' => $bankName]))->id;
        }
        $code = $validated['currency_code'] ?? null;
        if (is_string($code)) {
            $currency = Currency::query()->get()->first(fn (Currency $currency): bool => Currency::normalCode($currency->code) === $code);
            $validated['currency_id'] = ($currency ?? Currency::query()->create(Currency::details($code)))->id;
        }
        unset($validated['institution_name'], $validated['currency_code']);

        return $validated;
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
            // The account form chooses the currency by its code.
            'currency_code' => $account->currency ? Currency::normalCode($account->currency->code) : null,
            'matures_on' => $account->maturesOn()?->toDateString(),
            'is_locked' => $account->isLocked($user->timezone()),
        ]));
    }
}
