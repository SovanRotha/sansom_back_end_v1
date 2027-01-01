<?php

namespace App\Http\Controllers;

use App\Models\RentalBill;
use App\Models\RentalExpense;
use App\Models\RentalMeterReading;
use App\Models\RentalProperty;
use App\Services\AccountBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Each property's month: rent billed and received, what it cost, the profit, and for electricity
 * and water what tenants were charged against what the owner paid for them. Every amount is in
 * the property's own currency, converted with the saved exchange rates.
 */
class RentalSummaryController extends Controller
{
    public function __construct(private readonly AccountBalanceService $balances) {}

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate(['period' => ['required', 'date_format:Y-m']]);
        $period = CarbonImmutable::parse($validated['period'].'-01');
        $bills = RentalBill::query()
            ->with(['room', 'payments'])
            ->whereDate('period', $period->toDateString())
            ->get()
            ->groupBy(fn (RentalBill $bill): int => $bill->room->property_id);
        $expenses = RentalExpense::query()
            ->whereDate('period', $period->toDateString())
            ->get()
            ->groupBy('property_id');

        $summaries = RentalProperty::query()->orderBy('name')->get()->map(function (RentalProperty $property) use ($bills, $expenses, $period): array {
            $currencyId = (int) $property->currency_id;
            $missingRate = false;
            $convert = function (float $amount, int $fromCurrencyId) use ($currencyId, $period, &$missingRate): float {
                $rate = $this->balances->exchangeRate($fromCurrencyId, $currencyId, $period->endOfMonth());
                if ($rate === null) {
                    $missingRate = true;

                    return 0;
                }

                return $amount * $rate;
            };

            $billed = 0.0;
            $received = 0.0;
            $charged = array_fill_keys(RentalMeterReading::METERS, 0.0);
            foreach ($bills->get($property->id, collect()) as $bill) {
                $billed += $convert((float) $bill->total_amount, (int) $bill->currency_id);
                $received += $convert($bill->paidAmount(), (int) $bill->currency_id);
                foreach ($bill->lines as $line) {
                    if (isset($charged[$line['kind']])) {
                        $charged[$line['kind']] += $convert((float) $line['amount'], (int) $line['currency_id']);
                    }
                }
            }

            $costs = array_fill_keys(RentalExpense::CATEGORIES, 0.0);
            foreach ($expenses->get($property->id, collect()) as $expense) {
                $costs[$expense->category] += $convert((float) $expense->amount, (int) $expense->currency_id);
            }
            $totalCosts = array_sum($costs);
            $hasCost = fn (string $category): bool => $expenses->get($property->id, collect())->contains('category', $category);

            return [
                'property_id' => $property->id,
                'currency_id' => $currencyId,
                'billed' => round($billed, 2),
                'received' => round($received, 2),
                'costs' => round($totalCosts, 2),
                'profit' => round($billed - $totalCosts, 2),
                'costs_by_category' => array_map(fn (float $amount): float => round($amount, 2), array_filter($costs)),
                // What tenants paid for each meter against the owner's own bill for it; no margin until that bill is added.
                'utilities' => collect(RentalMeterReading::METERS)->mapWithKeys(fn (string $meter): array => [$meter => [
                    'charged' => round($charged[$meter], 2),
                    'cost' => $hasCost($meter) ? round($costs[$meter], 2) : null,
                    'margin' => $hasCost($meter) ? round($charged[$meter] - $costs[$meter], 2) : null,
                ]])->all(),
                'missing_rate' => $missingRate,
            ];
        });

        return response()->json(['data' => $summaries->values()]);
    }
}
