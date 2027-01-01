<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\RentalMeterReading;
use App\Models\RentalRoom;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Works out a room's monthly bill: rent, the electricity and water used since the last meter
 * reading times their prices, and fixed fees. Lines keep their own currency, as the owner charges
 * them, and the total is in the property's currency.
 */
class RentBillCalculator
{
    /** Riel has no coins, so riel amounts are rounded to 100៛. */
    private const WHOLE_CURRENCIES = ['KHR' => 100, 'VND' => 1000];

    /** @var array<int, string> */
    private array $codes = [];

    public function __construct(private readonly AccountBalanceService $balances) {}

    /**
     * @param  array<string, float|int|string|null>  $readings  The new reading of each meter, or null to leave it off.
     * @param  array<string, float|int|string|null>  $starting  A meter's first reading, for a room without an earlier one.
     * @param  int|null  $billId  The bill being worked out again, whose own readings are not its starting point.
     * @return array{lines: list<array<string, mixed>>, total_amount: float, currency_id: int}
     */
    public function calculate(RentalRoom $room, CarbonImmutable $readOn, array $readings, array $starting = [], ?int $billId = null): array
    {
        $property = $room->property;
        $lines = [[
            'kind' => 'rent',
            'label' => 'Rent',
            'amount' => $this->round((float) $room->rent_amount, $property->currency_id),
            'currency_id' => $property->currency_id,
        ]];

        foreach (RentalMeterReading::METERS as $meter) {
            $current = $readings[$meter] ?? null;
            if ($current === null || $current === '') {
                continue;
            }
            $lines[] = $this->meterLine($room, $meter, (float) $current, $starting[$meter] ?? null, $readOn, $billId);
        }

        foreach ($property->fees ?? [] as $fee) {
            $currencyId = (int) ($fee['currency_id'] ?? $property->currency_id);
            $lines[] = [
                'kind' => 'fee',
                'label' => (string) $fee['name'],
                'amount' => $this->round((float) $fee['amount'], $currencyId),
                'currency_id' => $currencyId,
            ];
        }

        $total = 0.0;
        foreach ($lines as $line) {
            $rate = $this->balances->exchangeRate($line['currency_id'], $property->currency_id, $readOn);
            if ($rate === null) {
                throw ValidationException::withMessages([
                    'period' => ['There is no saved exchange rate from '.$this->code($line['currency_id']).' to '.$this->code($property->currency_id).'. Add one in Currencies & rates.'],
                ]);
            }
            $total += $line['amount'] * $rate;
        }

        return [
            'lines' => $lines,
            'total_amount' => $this->round($total, $property->currency_id),
            'currency_id' => $property->currency_id,
        ];
    }

    /** @return array<string, mixed> */
    private function meterLine(RentalRoom $room, string $meter, float $current, float|int|string|null $starting, CarbonImmutable $readOn, ?int $billId): array
    {
        $name = $meter === 'electricity' ? 'electricity' : 'water';
        $rate = $room->rate($meter);
        if ($rate === null) {
            throw ValidationException::withMessages([
                "{$meter}_reading" => ["Set the {$name} price for {$room->property->name} first."],
            ]);
        }

        $previous = $starting !== null && $starting !== ''
            ? (float) $starting
            : $this->previousReading($room, $meter, $readOn, $billId);
        if ($previous === null) {
            throw ValidationException::withMessages([
                "{$meter}_start" => ["Enter the {$name} meter's starting number for {$room->name}: what it showed when the tenant moved in."],
            ]);
        }
        if ($current < $previous) {
            throw ValidationException::withMessages([
                "{$meter}_reading" => ['The new '.$name.' reading ('.$this->number($current).') is lower than the last one ('.$this->number($previous).'). Check the number.'],
            ]);
        }

        $currencyId = (int) ($room->property->utility_currency_id ?? $room->property->currency_id);
        $usage = round($current - $previous, 4);

        return [
            'kind' => $meter,
            'label' => $meter === 'electricity' ? 'Electricity' : 'Water',
            'previous' => $previous,
            'current' => $current,
            'usage' => $usage,
            'unit' => $meter === 'electricity' ? 'kWh' : 'm³',
            'rate' => $rate,
            'amount' => $this->round($usage * $rate, $currencyId),
            'currency_id' => $currencyId,
        ];
    }

    /** The meter's last reading up to that day, leaving out the bill's own. */
    public function previousReading(RentalRoom $room, string $meter, CarbonImmutable $readOn, ?int $billId = null): ?float
    {
        $reading = $room->meterReadings()
            ->where('meter', $meter)
            ->whereDate('read_on', '<=', $readOn->toDateString())
            ->when($billId !== null, fn ($query) => $query->where(fn ($other) => $other->whereNull('bill_id')->orWhere('bill_id', '!=', $billId)))
            ->orderByDesc('read_on')
            ->orderByDesc('id')
            ->value('reading');

        return $reading === null ? null : (float) $reading;
    }

    private function round(float $amount, int $currencyId): float
    {
        $step = self::WHOLE_CURRENCIES[$this->code($currencyId)] ?? null;

        return $step === null ? round($amount, 2) : round($amount / $step) * $step;
    }

    private function code(int $currencyId): string
    {
        return $this->codes[$currencyId] ??= Currency::normalCode((string) Currency::query()->withoutGlobalScopes()->whereKey($currencyId)->value('code'));
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.');
    }
}
