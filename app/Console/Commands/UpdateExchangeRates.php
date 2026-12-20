<?php

namespace App\Console\Commands;

use App\Services\ExchangeRateUpdater;
use App\Services\FastForexException;
use Illuminate\Console\Command;

class UpdateExchangeRates extends Command
{
    protected $signature = 'exchange-rates:update';

    protected $description = 'Save today’s exchange rates from FastForex.';

    public function handle(ExchangeRateUpdater $rates): int
    {
        try {
            $rates->usdRates();
        } catch (FastForexException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info('Today’s exchange rates are saved.');

        return self::SUCCESS;
    }
}
