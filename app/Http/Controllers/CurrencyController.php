<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CurrencyController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Currency::query()->orderBy('code')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizeCode($request);
        $validated = $request->validate([
            'code' => ['required', 'string', 'size:3', 'alpha', 'uppercase', 'unique:currencies,code'],
            'name' => ['required', 'string', 'max:100'],
            'symbol' => ['required', 'string', 'max:10'],
            'decimal_places' => ['required', 'integer', 'min:0', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $currency = Currency::query()->create($validated);

        return response()->json(['data' => $currency->refresh()], 201);
    }

    public function show(Currency $currency): JsonResponse
    {
        return response()->json(['data' => $currency]);
    }

    public function update(Request $request, Currency $currency): JsonResponse
    {
        $this->refuseWhenOthersUseIt($request, $currency->financialAccounts());
        $this->normalizeCode($request);
        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'size:3', 'alpha', 'uppercase', Rule::unique('currencies', 'code')->ignore($currency)],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'symbol' => ['sometimes', 'required', 'string', 'max:10'],
            'decimal_places' => ['sometimes', 'required', 'integer', 'min:0', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $currency->update($validated);

        return response()->json(['data' => $currency->refresh()]);
    }

    public function destroy(Request $request, Currency $currency): JsonResponse
    {
        $this->refuseWhenOthersUseIt($request, $currency->financialAccounts());
        try {
            $currency->delete();
        } catch (QueryException $exception) {
            if (! in_array((string) $exception->getCode(), ['23000', '23001', '23503'], true)) {
                throw $exception;
            }

            return response()->json([
                'message' => 'This currency is used by your accounts or other records, so it cannot be deleted. Edit it instead, or turn off Active.',
            ], 409);
        }

        return response()->json(status: 204);
    }

    private function normalizeCode(Request $request): void
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => strtoupper(trim($request->input('code')))]);
        }
    }
}
