<?php

namespace App\Http\Controllers;

use App\Models\ExchangeRate;
use App\Services\FastForexException;
use App\Services\FastForexService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExchangeRateController extends Controller
{
    public function usdRates(FastForexService $fastForex): JsonResponse
    {
        try {
            return response()->json($fastForex->usdRates());
        } catch (FastForexException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->status);
        }
    }

    public function convert(Request $request, FastForexService $fastForex): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['required', 'string', 'size:3', 'alpha'],
            'to' => ['required', 'string', 'size:3', 'alpha'],
            'amount' => ['required', 'numeric', 'min:0', 'max:999999999999'],
        ]);

        try {
            return response()->json(['data' => $fastForex->convert($validated['from'], $validated['to'], (float) $validated['amount'])]);
        } catch (FastForexException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->status);
        }
    }

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => ExchangeRate::query()->with(['baseCurrency', 'targetCurrency'])->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'base_currency_id' => ['required', 'integer', 'exists:currencies,id', 'different:target_currency_id'],
            'target_currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'rate' => ['required', 'numeric', 'gt:0'],
            'effective_date' => ['required', 'date'],
            'source' => ['nullable', 'string', 'max:100'],
        ]);

        $exchangeRate = ExchangeRate::query()->create($validated);

        return response()->json([
            'data' => $exchangeRate->load(['baseCurrency', 'targetCurrency']),
        ], 201);
    }

    public function show(ExchangeRate $exchangeRate): JsonResponse
    {
        return response()->json([
            'data' => $exchangeRate->load(['baseCurrency', 'targetCurrency']),
        ]);
    }

    public function update(Request $request, ExchangeRate $exchangeRate): JsonResponse
    {
        $validated = $request->validate([
            'base_currency_id' => ['sometimes', 'required', 'integer', 'exists:currencies,id', 'different:target_currency_id'],
            'target_currency_id' => ['sometimes', 'required', 'integer', 'exists:currencies,id', 'different:base_currency_id'],
            'rate' => ['sometimes', 'required', 'numeric', 'gt:0'],
            'effective_date' => ['sometimes', 'required', 'date'],
            'source' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $exchangeRate->update($validated);

        return response()->json([
            'data' => $exchangeRate->refresh()->load(['baseCurrency', 'targetCurrency']),
        ]);
    }

    public function destroy(ExchangeRate $exchangeRate): JsonResponse
    {
        $exchangeRate->delete();

        return response()->json(status: 204);
    }
}
