<?php

namespace App\Http\Controllers;

use App\Models\ExchangeRate;
use App\Services\ExchangeRateUpdater;
use App\Services\FastForexException;
use App\Services\FastForexService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExchangeRateController extends Controller
{
    public function usdRates(ExchangeRateUpdater $rates): JsonResponse
    {
        try {
            return response()->json($rates->usdRates());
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

    public function index(ExchangeRateUpdater $rates): JsonResponse
    {
        $rates->ensureToday();

        return response()->json([
            'data' => ExchangeRate::query()->whereHas('baseCurrency')->whereHas('targetCurrency')
                ->with(['baseCurrency', 'targetCurrency'])->orderBy('effective_date')->get(),
        ]);
    }

    public function show(ExchangeRate $exchangeRate): JsonResponse
    {
        return response()->json([
            'data' => $exchangeRate->load(['baseCurrency', 'targetCurrency']),
        ]);
    }
}
