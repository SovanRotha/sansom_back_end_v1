<?php

namespace App\Http\Controllers;

use App\Models\RentalBill;
use App\Models\RentalExpense;
use App\Models\RentalMeterReading;
use App\Models\RentalPayment;
use App\Models\RentalProperty;
use App\Rules\Own;
use App\Services\AccountBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A year of rentals, month by month: rent billed, collected and still owed, what the properties
 * cost, and the profit, with the totals for each property and each room. Bills and costs count in
 * the month they are for, as on the Rentals page. One property is shown in its own currency; all
 * of them together in the person's main currency, converted at each month's end.
 */
class RentalReportController extends Controller
{
    public function __construct(private readonly AccountBalanceService $balances) {}

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['required', 'integer', 'between:2000,2100'],
            'property_id' => ['nullable', 'integer', new Own(RentalProperty::class)],
        ]);
        $user = $request->user();
        $year = (int) $validated['year'];
        $start = CarbonImmutable::create($year)->startOfYear();
        $end = $start->endOfYear();
        $today = CarbonImmutable::now($user->timezone())->toDateString();

        $properties = RentalProperty::query()
            ->orderBy('name')
            ->when($validated['property_id'] ?? null, fn ($query, int $propertyId) => $query->whereKey($propertyId))
            ->get();
        $currencyId = isset($validated['property_id'])
            ? $properties->first()?->currency_id
            : ($user->settings?->default_currency_id ?? $properties->first()?->currency_id);

        $bills = RentalBill::query()
            ->with(['room.currentTenant', 'tenant', 'payments'])
            ->whereHas('room', fn ($query) => $query->whereIn('property_id', $properties->modelKeys()))
            ->whereDate('period', '>=', $start->toDateString())
            ->whereDate('period', '<=', $end->toDateString())
            ->get();
        $expenses = RentalExpense::query()
            ->whereIn('property_id', $properties->modelKeys())
            ->whereDate('period', '>=', $start->toDateString())
            ->whereDate('period', '<=', $end->toDateString())
            ->get();

        $missingRate = false;
        $rates = [];
        $convert = function (float $amount, int $fromCurrencyId, CarbonImmutable $month) use ($currencyId, &$missingRate, &$rates): float {
            $key = $fromCurrencyId.'|'.$month->format('Y-m');
            if (! array_key_exists($key, $rates)) {
                $rates[$key] = $currencyId === null ? null : $this->balances->exchangeRate($fromCurrencyId, (int) $currencyId, $month->endOfMonth());
            }
            if ($rates[$key] === null) {
                $missingRate = true;

                return 0;
            }

            return $amount * $rates[$key];
        };

        $blank = ['billed' => 0.0, 'collected' => 0.0, 'owed' => 0.0, 'costs' => 0.0];
        $months = [];
        for ($month = 1; $month <= 12; $month++) {
            $months[sprintf('%d-%02d', $year, $month)] = $blank;
        }
        $byProperty = $properties->mapWithKeys(fn (RentalProperty $property): array => [$property->id => $blank])->all();
        $rooms = [];
        $charged = array_fill_keys(RentalMeterReading::METERS, 0.0);

        foreach ($bills as $bill) {
            $month = CarbonImmutable::parse($bill->period->toDateString());
            $key = $month->format('Y-m');
            $currency = (int) $bill->currency_id;
            $amounts = [
                'billed' => $convert((float) $bill->total_amount, $currency, $month),
                'collected' => $convert($bill->paidAmount(), $currency, $month),
                'owed' => $convert($bill->balanceDue(), $currency, $month),
            ];
            foreach ($amounts as $field => $amount) {
                $months[$key][$field] += $amount;
                $byProperty[$bill->room->property_id][$field] += $amount;
            }
            foreach ($bill->lines as $line) {
                if (isset($charged[$line['kind']])) {
                    $charged[$line['kind']] += $convert((float) $line['amount'], (int) $line['currency_id'], $month);
                }
            }

            $room = $rooms[$bill->room_id] ?? [
                'room_id' => $bill->room_id,
                'property_id' => $bill->room->property_id,
                'room' => $bill->room->name,
                'tenant' => $bill->room->currentTenant?->name ?? $bill->tenant?->name,
                'billed' => 0.0, 'collected' => 0.0, 'owed' => 0.0,
                'bills' => 0, 'paid_on_time' => 0, 'late' => 0,
            ];
            $room['billed'] += $amounts['billed'];
            $room['collected'] += $amounts['collected'];
            $room['owed'] += $amounts['owed'];
            $room['bills']++;
            $lastPaid = $bill->payments->max(fn (RentalPayment $payment): string => $payment->paid_on->toDateString());
            $due = $bill->due_date->toDateString();
            if ($bill->balanceDue() > 0.005 ? $due < $today : $lastPaid > $due) {
                $room['late']++;
            } elseif ($bill->balanceDue() <= 0.005) {
                $room['paid_on_time']++;
            }
            $rooms[$bill->room_id] = $room;
        }

        $categories = array_fill_keys(RentalExpense::CATEGORIES, 0.0);
        foreach ($expenses as $expense) {
            $month = CarbonImmutable::parse($expense->period->toDateString());
            $amount = $convert((float) $expense->amount, (int) $expense->currency_id, $month);
            $months[$month->format('Y-m')]['costs'] += $amount;
            $byProperty[$expense->property_id]['costs'] += $amount;
            $categories[$expense->category] += $amount;
        }

        $finish = fn (array $row): array => [
            ...array_map(fn (mixed $value): mixed => is_float($value) ? round($value, 2) : $value, $row),
            'profit' => round($row['billed'] - $row['costs'], 2),
        ];
        $totals = $finish(array_reduce($months, fn (array $sum, array $month): array => [
            'billed' => $sum['billed'] + $month['billed'],
            'collected' => $sum['collected'] + $month['collected'],
            'owed' => $sum['owed'] + $month['owed'],
            'costs' => $sum['costs'] + $month['costs'],
        ], $blank));
        $firstBill = RentalBill::query()->min('period');
        $firstCost = RentalExpense::query()->min('period');
        $firstYear = min(array_filter([
            $firstBill ? CarbonImmutable::parse($firstBill)->year : null,
            $firstCost ? CarbonImmutable::parse($firstCost)->year : null,
            CarbonImmutable::now()->year,
        ]));

        return response()->json(['data' => [
            'year' => $year,
            'years' => range(max(CarbonImmutable::now()->year, $year), min($firstYear, $year)),
            'currency_id' => $currencyId,
            'totals' => $totals,
            'months' => collect($months)->map(fn (array $month, string $period): array => ['period' => $period, ...$finish($month)])->values(),
            'costs_by_category' => array_map(fn (float $amount): float => round($amount, 2), array_filter($categories)),
            // What tenants paid for each meter against the owner's own bills for it, over the year.
            'utilities' => collect(RentalMeterReading::METERS)->mapWithKeys(function (string $meter) use ($charged, $categories, $expenses): array {
                $hasCost = $expenses->contains('category', $meter);

                return [$meter => [
                    'charged' => round($charged[$meter], 2),
                    'cost' => $hasCost ? round($categories[$meter], 2) : null,
                    'margin' => $hasCost ? round($charged[$meter] - $categories[$meter], 2) : null,
                ]];
            })->all(),
            'properties' => $properties->map(fn (RentalProperty $property): array => [
                'property_id' => $property->id,
                'name' => $property->name,
                ...$finish($byProperty[$property->id]),
            ])->values(),
            'rooms' => collect($rooms)
                ->map(fn (array $room): array => array_map(fn (mixed $value): mixed => is_float($value) ? round($value, 2) : $value, $room))
                ->sort(fn (array $left, array $right): int => $left['property_id'] <=> $right['property_id'] ?: strnatcasecmp($left['room'], $right['room']))
                ->values(),
            'missing_rate' => $missingRate,
        ]]);
    }
}
