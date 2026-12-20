<?php

namespace App\Services;

use App\Models\Currency;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FastForexService
{
    /** @return array{data: array<int, array{code:string,name:string,symbol:string,decimal_places:int,rate:?float}>,meta:array{base:string,updated_at:?string,source:string}} */
    public function usdRates(): array
    {
        $apiKey = config('services.fastforex.api_key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            throw new FastForexException('FastForex is not configured. Add FASTFOREX_API_KEY to the backend environment.', 503);
        }

        $currencies = Currency::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['code', 'name', 'symbol', 'decimal_places']);
        $rates = [];
        $updatedAt = null;
        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-API-KEY' => $apiKey])
                ->timeout(15)
                ->get('https://api.fastforex.io/fetch-all', ['from' => 'USD']);
        } catch (\Throwable $exception) {
            Log::warning('FastForex request failed.', ['exception' => $exception::class]);
            throw new FastForexException('Could not reach FastForex. Please try again shortly.');
        }

        if (! $response->successful()) {
            Log::warning('FastForex returned an error.', ['status' => $response->status()]);
            $status = in_array($response->status(), [401, 403, 429], true) ? 503 : 502;
            throw new FastForexException('FastForex could not provide rates right now. Check the API key or try again later.', $status);
        }

        $results = $response->json('results');
        if (! is_array($results)) {
            throw new FastForexException('FastForex returned rates in an unexpected format.');
        }

        foreach ($results as $code => $rate) {
            $code = strtoupper((string) $code);
            if (preg_match('/^[A-Z]{3}$/', $code) === 1 && is_numeric($rate) && (float) $rate > 0) {
                $rates[$code] = (float) $rate;
            }
        }
        $rates['USD'] = 1.0;
        $updatedAt = $response->json('updated');

        $currencyMetadata = $currencies->keyBy(fn (Currency $currency) => strtoupper(trim($currency->code)));

        $data = collect($rates)
            ->map(function (float $rate, string $code) use ($currencyMetadata): array {
                $currency = $currencyMetadata->get($code);

                return [
                    'code' => $code,
                    'name' => $currency?->name ?? $code,
                    'symbol' => $currency?->symbol ?? $code,
                    'decimal_places' => (int) ($currency?->decimal_places ?? 2),
                    'rate' => $rate,
                ];
            })
            ->values()
            ->all();

        usort($data, fn (array $left, array $right) => $left['code'] === 'USD' ? -1 : ($right['code'] === 'USD' ? 1 : strcmp($left['code'], $right['code'])));

        return [
            'data' => $data,
            'meta' => [
                'base' => 'USD',
                'updated_at' => is_string($updatedAt) ? $updatedAt : null,
                'source' => 'FastForex',
            ],
        ];
    }

    /** @return array{from:string,to:string,amount:float,result:float,rate:?float,updated_at:?string,source:string} */
    public function convert(string $from, string $to, float $amount): array
    {
        $apiKey = config('services.fastforex.api_key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            throw new FastForexException('FastForex is not configured. Add FASTFOREX_API_KEY to the backend environment.', 503);
        }

        $from = strtoupper($from);
        $to = strtoupper($to);
        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-API-KEY' => $apiKey])
                ->timeout(15)
                ->get('https://api.fastforex.io/convert', [
                    'from' => $from,
                    'to' => $to,
                    'amount' => $amount,
                    'precision' => 8,
                ]);
        } catch (\Throwable $exception) {
            Log::warning('FastForex conversion request failed.', ['exception' => $exception::class]);
            throw new FastForexException('Could not reach FastForex. Please try again shortly.');
        }

        if (! $response->successful()) {
            Log::warning('FastForex conversion returned an error.', ['status' => $response->status()]);
            $status = in_array($response->status(), [401, 403, 429], true) ? 503 : 502;
            throw new FastForexException('FastForex could not convert this currency pair. Check the currency codes or try again later.', $status);
        }

        $result = $response->json('result');
        $converted = is_numeric($result) ? (float) $result : (is_array($result) && isset($result[$to]) && is_numeric($result[$to]) ? (float) $result[$to] : null);
        if ($converted === null) {
            throw new FastForexException('FastForex returned a conversion in an unexpected format.');
        }

        return [
            'from' => $from,
            'to' => $to,
            'amount' => $amount,
            'result' => $converted,
            'rate' => $amount > 0 ? $converted / $amount : null,
            'updated_at' => is_string($response->json('updated')) ? $response->json('updated') : null,
            'source' => 'FastForex',
        ];
    }
}
