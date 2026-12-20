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
        $codes = $this->currencies()->keys();
        $pairs = intdiv($codes->count() * ($codes->count() - 1), 2);
        if (ExchangeRate::query()->whereDate('effective_date', today())->count() >= $pairs) {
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
        $currencies = $this->currencies()->intersectByKeys($usdRates);
        $rows = [];
        foreach ($currencies as $baseCode => $baseId) {
            foreach ($currencies as $targetCode => $targetId) {
                // Each pair is saved one way only, always the same way, because the other way follows from it.
                if (! $this->comesFirst($baseCode, $targetCode)) {
                    continue;
                }
                $rows[] = [
                    'base_currency_id' => $baseId,
                    'target_currency_id' => $targetId,
                    'rate' => round($usdRates[$targetCode] / $usdRates[$baseCode], 8),
                    'effective_date' => today()->toDateString(),
                    'source' => $source,
                ];
            }
        }

        foreach (array_filter($rows, fn (array $row): bool => $row['rate'] > 0) as $row) {
            $key = ['base_currency_id' => $row['base_currency_id'], 'target_currency_id' => $row['target_currency_id']];
            $saved = ExchangeRate::query()->where($key)->whereDate('effective_date', today())->first();
            $saved === null ? ExchangeRate::query()->createOrFirst([...$key, 'effective_date' => today()], $row) : $saved->update($row);
        }
    }

    private function comesFirst(string $code, string $other): bool
    {
        return $code !== $other && ($code === 'USD' || ($other !== 'USD' && $code < $other));
    }

    /**
     * Also the ones that are switched off, because accounts can still use them.
     *
     * @return Collection<string, int>
     */
    private function currencies(): Collection
    {
        return Currency::query()->orderBy('code')->pluck('id', 'code')
            ->mapWithKeys(fn (int $id, string $code): array => [strtoupper(trim($code)) => $id]);
    }
}
