<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\ExchangeRate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Saves the rates from FastForex, so totals and transfers can use them. People never enter rates.
 */
class ExchangeRateUpdater
{
    private const int MINUTES_BETWEEN_TRIES = 30;

    public function __construct(private readonly FastForexService $fastForex) {}

    /** Get today’s rates when they are not saved yet. Without an answer, the last saved rates stay in use. */
    public function ensureToday(): void
    {
        $codes = $this->codes();
        $pairs = intdiv($codes->count() * ($codes->count() - 1), 2);
        $saved = ExchangeRate::query()->whereDate('effective_date', today())->whereIn('base_code', $codes)->whereIn('target_code', $codes)->count();
        if ($saved >= $pairs) {
            return;
        }
        // A currency that FastForex does not know would otherwise cause a request every time.
        if (! Cache::add('exchange-rates-tried:'.$codes->implode(','), true, now()->addMinutes(self::MINUTES_BETWEEN_TRIES))) {
            return;
        }

        try {
            $this->usdRates();
        } catch (FastForexException) {
            // FastForexService has already logged the reason.
        }
    }

    /**
     * Today’s rates from FastForex, which are saved at the same time.
     *
     * @return array{data: array<int, array{code: string, name: string, symbol: string, decimal_places: int, rate: ?float}>, meta: array{base: string, updated_at: ?string, source: string}}
     */
    public function usdRates(): array
    {
        $response = $this->fastForex->usdRates();
        $this->save(array_column($response['data'], 'rate', 'code'), $response['meta']['source']);

        return $response;
    }

    /** @param  array<string, float>  $usdRates  How much of each currency one dollar buys. */
    private function save(array $usdRates, string $source): void
    {
        $codes = $this->codes()->intersect(array_keys($usdRates));
        $rows = [];
        foreach ($codes as $baseCode) {
            foreach ($codes as $targetCode) {
                // Each pair is saved one way only, always the same way, because the other way follows from it.
                if (! $this->comesFirst($baseCode, $targetCode)) {
                    continue;
                }
                $rows[] = [
                    'base_code' => $baseCode,
                    'target_code' => $targetCode,
                    'rate' => round($usdRates[$targetCode] / $usdRates[$baseCode], 8),
                    'effective_date' => today()->toDateString(),
                    'source' => $source,
                ];
            }
        }

        foreach (array_filter($rows, fn (array $row): bool => $row['rate'] > 0) as $row) {
            $key = ['base_code' => $row['base_code'], 'target_code' => $row['target_code']];
            $saved = ExchangeRate::query()->where($key)->whereDate('effective_date', today())->first();
            $saved === null ? ExchangeRate::query()->createOrFirst([...$key, 'effective_date' => today()], $row) : $saved->update($row);
        }
    }

    private function comesFirst(string $code, string $other): bool
    {
        return $code !== $other && ($code === 'USD' || ($other !== 'USD' && $code < $other));
    }

    /**
     * The codes of the signed-in person's currencies, or of everyone's when nobody is signed in.
     * Also the ones that are switched off, because accounts can still use them.
     *
     * @return Collection<int, string>
     */
    private function codes(): Collection
    {
        return Currency::query()->pluck('code')
            ->map(fn (string $code): string => Currency::normalCode($code))
            ->filter(fn (string $code): bool => preg_match('/^[A-Z]{3}$/', $code) === 1)
            ->unique()->sort()->values();
    }
}
