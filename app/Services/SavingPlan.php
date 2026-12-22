<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Random\Randomizer;

/**
 * Splits what is left to save into dated amounts that add up exactly. The amounts are round
 * numbers that differ from step to step, start a little smaller and grow, so saving feels like
 * ticking off a challenge rather than paying the same bill every day.
 */
class SavingPlan
{
    public const FREQUENCIES = ['daily', 'weekly', 'monthly'];

    /** A plan never asks for more steps than this, however long it runs. */
    public const MAX_STEPS = 400;

    public function __construct(private readonly Randomizer $random = new Randomizer) {}

    /**
     * How often to save: every day for a short goal, every week up to about a year and a few
     * months, and every month for longer ones.
     */
    public static function recommendedFrequency(CarbonImmutable $from, CarbonImmutable $until): string
    {
        $days = (int) $from->diffInDays($until) + 1;

        return match (true) {
            $days <= 60 => 'daily',
            $days <= 420 => 'weekly',
            default => 'monthly',
        };
    }

    /**
     * @param  float  $remaining  What is left to save, in the goal's currency.
     * @param  int  $decimals  The currency's decimal places, which also sets the smallest step worth asking for.
     * @return list<array{due_date: string, amount: float}>
     */
    public function make(float $remaining, CarbonImmutable $from, CarbonImmutable $until, string $frequency, int $decimals): array
    {
        $scale = 10 ** $decimals;
        $total = (int) round($remaining * $scale);
        if ($total <= 0) {
            return [];
        }

        // A step should be at least one whole unit, or 100 in a currency without cents such as riel.
        $smallest = $decimals > 0 ? $scale : 100;
        $dates = $this->dates($from, $until, $frequency);
        $dates = $this->spreadOut($dates, max(1, min(self::MAX_STEPS, intdiv($total, $smallest))));
        $amounts = $this->amounts($total, count($dates));

        return array_map(
            fn (CarbonImmutable $date, int $amount): array => ['due_date' => $date->toDateString(), 'amount' => $amount / $scale],
            $dates,
            $amounts,
        );
    }

    /**
     * Every due date from the first day to the last, stepping by the frequency.
     *
     * @return list<CarbonImmutable>
     */
    private function dates(CarbonImmutable $from, CarbonImmutable $until, string $frequency): array
    {
        $dates = [];
        for ($step = 0; ; $step++) {
            $date = match ($frequency) {
                'daily' => $from->addDays($step),
                'weekly' => $from->addWeeks($step),
                default => $from->addMonthsNoOverflow($step),
            };
            if ($date->greaterThan($until)) {
                break;
            }
            $dates[] = $date;
        }

        return $dates;
    }

    /**
     * Keeps at most the given number of dates, evenly spread and always keeping the first and last.
     *
     * @param  list<CarbonImmutable>  $dates
     * @return list<CarbonImmutable>
     */
    private function spreadOut(array $dates, int $most): array
    {
        $count = count($dates);
        if ($count <= $most) {
            return $dates;
        }
        if ($most === 1) {
            return [$dates[$count - 1]];
        }

        return array_map(
            fn (int $index): CarbonImmutable => $dates[(int) round($index * ($count - 1) / ($most - 1))],
            range(0, $most - 1),
        );
    }

    /**
     * Round amounts in the currency's smallest unit that add up to exactly the total.
     *
     * @return list<int>
     */
    private function amounts(int $total, int $count): array
    {
        if ($count === 1) {
            return [$total];
        }

        $unit = $this->roundUnit(intdiv($total, $count * 4));
        $weights = [];
        foreach (range(0, $count - 1) as $index) {
            // From 85% of the average at the start to 115% at the end, give or take 45%.
            $weights[] = (0.85 + 0.3 * $index / ($count - 1)) * $this->random->getFloat(0.55, 1.45);
        }
        $weightTotal = array_sum($weights);
        $amounts = array_map(
            fn (float $weight): int => max($unit, (int) round($total * $weight / $weightTotal / $unit) * $unit),
            $weights,
        );

        // Rounding leaves the sum a few units off: take them from or give them to random steps.
        $difference = $total - array_sum($amounts);
        while (abs($difference) >= $unit) {
            $candidates = $difference > 0
                ? array_keys($amounts)
                : array_keys(array_filter($amounts, fn (int $amount): bool => $amount > $unit));
            $index = $candidates[$this->random->getInt(0, count($candidates) - 1)];
            $amounts[$index] += $difference > 0 ? $unit : -$unit;
            $difference += $difference > 0 ? -$unit : $unit;
        }
        // What is smaller than a round unit goes on the biggest step, where it is least noticed.
        $amounts[array_search(max($amounts), $amounts, true)] += $difference;

        return $amounts;
    }

    /** The largest 1, 2 or 5 times a power of ten that is not above the value, and at least 1. */
    private function roundUnit(int $value): int
    {
        if ($value < 1) {
            return 1;
        }
        $power = 10 ** (int) floor(log10($value));
        foreach ([5, 2, 1] as $multiple) {
            if ($multiple * $power <= $value) {
                return $multiple * $power;
            }
        }

        return $power;
    }
}
