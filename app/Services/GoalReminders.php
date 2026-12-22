<?php

namespace App\Services;

use App\Models\Goal;
use App\Models\GoalPlanStep;
use Carbon\CarbonImmutable;

/**
 * What a savings goal tells its owner. Every goal says when a quarter of it is saved, then half,
 * three quarters and all of it. On top of that a goal reminds either every day nothing was saved
 * ("daily"), or as its date gets close ("milestones", the normal choice).
 */
class GoalReminders
{
    public const MODES = ['milestones', 'daily'];

    /** @var list<int> */
    public const MILESTONES = [25, 50, 75, 100];

    /** @var list<int> Days before the target date that the normal choice reminds on. */
    public const DAYS_LEFT = [30, 14, 7, 3, 1, 0];

    public function __construct(private readonly NotificationService $notifications) {}

    /** After money was added: tell about the highest milestone it passed, if any. */
    public function afterSaving(Goal $goal, float $savedBefore): void
    {
        $target = (float) $goal->target_amount;
        $saved = (float) $goal->current_amount;
        if ($target <= 0) {
            return;
        }

        $passed = null;
        foreach (self::MILESTONES as $milestone) {
            $line = $target * $milestone / 100;
            if ($savedBefore < $line && $saved >= $line) {
                $passed = $milestone;
            }
        }
        if ($passed === null) {
            return;
        }

        $reached = $passed === 100;
        $this->notifications->send(
            (int) $goal->user_id,
            'savings_goal',
            $reached ? 'Savings goal reached' : "{$passed}% of your goal saved",
            $reached
                ? 'Congratulations! You reached your “'.$goal->name.'” savings goal.'
                : 'You have saved '.$this->money($saved, $goal).' of '.$this->money($target, $goal).' for “'.$goal->name.'”. '
                    .$this->money($target - $saved, $goal).' to go.',
            ['goal_id' => $goal->id, 'saved_amount' => $saved, 'milestone' => $passed],
            $reached ? null : 'savings_reminders',
            // Raising the target makes its milestones worth telling again.
            $reached ? 'goal:'.$goal->id.':reached' : 'goal:'.$goal->id.':milestone:'.$passed.':'.$this->plain($target),
        );
    }

    /** The morning reminder for an active goal, on the owner's own day. */
    public function remind(Goal $goal, CarbonImmutable $today): void
    {
        $target = (float) $goal->target_amount;
        $left = $target - (float) $goal->current_amount;
        if ($target <= 0 || $left <= 0) {
            return;
        }

        $days = $goal->target_date === null
            ? null
            : (int) $today->diffInDays(CarbonImmutable::parse($goal->target_date->toDateString()), false);

        if ($goal->reminder_mode === 'daily') {
            $this->daily($goal, $today, $left, $days);

            return;
        }
        if ($days !== null) {
            $this->daysLeft($goal, $today, $left, $days);
        }
    }

    private function daily(Goal $goal, CarbonImmutable $today, float $left, ?int $days): void
    {
        $savedToday = $goal->contributions()->whereDate('contribution_date', $today->toDateString())->exists();
        if ($savedToday) {
            return;
        }

        $this->notifications->send(
            (int) $goal->user_id,
            'savings_reminder',
            'Time to save for “'.$goal->name.'”',
            'You have not saved for “'.$goal->name.'” today. '.$this->toGo($goal, $left, $days),
            ['goal_id' => $goal->id, 'reminder_date' => $today->toDateString(), 'tip' => $this->tip($goal, $today, $left, $days)],
            'savings_reminders',
            'goal:'.$goal->id.':daily:'.$today->toDateString(),
        );
    }

    private function daysLeft(Goal $goal, CarbonImmutable $today, float $left, int $days): void
    {
        // Once the date has passed, say so on the day after, and not again.
        if ($days !== -1 && ! in_array($days, self::DAYS_LEFT, true)) {
            return;
        }

        $title = match (true) {
            $days < 0 => 'The date for “'.$goal->name.'” has passed',
            $days === 0 => 'Today is the day for “'.$goal->name.'”',
            default => $days.' day'.($days === 1 ? '' : 's').' left for “'.$goal->name.'”',
        };

        $this->notifications->send(
            (int) $goal->user_id,
            'savings_reminder',
            $title,
            $days < 0
                ? $this->money($left, $goal).' is still to go. Set a new date and make a new saving plan to finish it.'
                : $this->toGo($goal, $left, $days),
            ['goal_id' => $goal->id, 'days_left' => $days, 'tip' => $days < 0 ? null : $this->tip($goal, $today, $left, $days)],
            'savings_reminders',
            'goal:'.$goal->id.':days-left:'.$days.':'.$goal->target_date->toDateString(),
        );
    }

    private function toGo(Goal $goal, float $left, ?int $days): string
    {
        return $this->money($left, $goal).' to go'.match (true) {
            $days === null => '.',
            $days < 0 => ', and the target date has passed.',
            $days === 0 => ', and the target date is today.',
            default => ' with '.$days.' day'.($days === 1 ? '' : 's').' left.',
        };
    }

    /** What to save next: the plan's steps that are due, or an even share of what is left. */
    private function tip(Goal $goal, CarbonImmutable $today, float $left, ?int $days): ?string
    {
        $open = $goal->planSteps()->whereNull('goal_contribution_id')->get();
        if ($open->isNotEmpty()) {
            $dueToday = $open->filter(fn (GoalPlanStep $step): bool => $step->due_date->toDateString() === $today->toDateString());
            $behind = $open->filter(fn (GoalPlanStep $step): bool => $step->due_date->toDateString() < $today->toDateString());
            $next = $open->first(fn (GoalPlanStep $step): bool => $step->due_date->toDateString() > $today->toDateString());
            $parts = [];
            if ($dueToday->isNotEmpty()) {
                $parts[] = 'Today’s step: '.$this->money($dueToday->sum(fn (GoalPlanStep $step): float => (float) $step->amount), $goal);
            }
            if ($behind->isNotEmpty()) {
                $parts[] = $this->money($behind->sum(fn (GoalPlanStep $step): float => (float) $step->amount), $goal).' from earlier steps';
            }
            if ($parts === [] && $next !== null) {
                $parts[] = 'Next step: '.$this->money((float) $next->amount, $goal).' on '.$next->due_date->format('j M');
            }

            return $parts === [] ? null : implode(' · ', $parts);
        }

        if ($days === null || $days < 0) {
            return null;
        }

        return 'About '.$this->money($left / ($days + 1), $goal).' a day reaches it';
    }

    /** Such as 600 ៛ or 12.50 $, as the Telegram cards show money. */
    private function money(float $amount, Goal $goal): string
    {
        $currency = $goal->currency;
        $decimals = (int) ($currency?->decimal_places ?? 2);
        $amount = round($amount, $decimals);
        $shown = fmod($amount, 1.0) === 0.0 ? 0 : max(2, $decimals);

        return trim(number_format($amount, $shown).' '.($currency?->symbol ?: $currency?->code));
    }

    private function plain(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 4, '.', ''), '0'), '.');
    }
}
