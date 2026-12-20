<?php

namespace App\Console\Commands;

use App\Models\BillReminder;
use App\Models\BudgetCategory;
use App\Models\Goal;
use App\Models\RecurringTransaction;
use App\Models\User;
use App\Models\Transaction;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class GenerateFinanceNotifications extends Command
{
    protected $signature = 'notifications:generate';

    protected $description = 'Create due-date reminders for bills, savings goals, recurring transactions, and budgets.';

    public function handle(NotificationService $notifications): int
    {
        $today = Carbon::today();

        BillReminder::query()->where('is_paid', false)
            ->whereDate('due_date', '<=', $today->copy()->addDays(3))
            ->each(function (BillReminder $bill) use ($notifications, $today): void {
                $dueDate = Carbon::parse($bill->due_date);
                $days = $today->diffInDays($dueDate, false);
                $when = $days < 0 ? abs($days).' day(s) overdue' : ($days == 0 ? 'today' : 'in '.$days.' day(s)');
                $notifications->send(
                    (int) $bill->user_id,
                    'bill_reminder',
                    $days < 0 ? 'Bill overdue' : 'Bill due soon',
                    $bill->name.' is due '.$when.'.',
                    ['bill_reminder_id' => $bill->id, 'due_date' => $dueDate->toDateString()],
                    null,
                    'bill:'.$bill->id.':'.$dueDate->toDateString().':'.($days < 0 ? 'overdue' : 'upcoming'),
                );
            });

        Goal::query()->where('status', 'active')
            ->whereNotNull('target_date')
            ->whereDate('target_date', '<=', $today->copy()->addDays(7))
            ->each(function (Goal $goal) use ($notifications, $today): void {
                $dueDate = Carbon::parse($goal->target_date);
                $days = $today->diffInDays($dueDate, false);
                $notifications->send(
                    (int) $goal->user_id,
                    'savings_reminder',
                    $days < 0 ? 'Savings goal date passed' : 'Savings goal coming up',
                    'Your goal “'.$goal->name.'” has a target date '.($days < 0 ? abs($days).' day(s) ago.' : ($days == 0 ? 'today.' : 'in '.$days.' day(s).')),
                    ['goal_id' => $goal->id, 'target_date' => $dueDate->toDateString()],
                    'savings_reminders',
                    'goal:'.$goal->id.':'.$dueDate->toDateString(),
                );
            });

        Goal::query()->where('status', 'active')
            ->whereDoesntHave('contributions', fn ($query) => $query->whereDate('contribution_date', $today))
            ->each(function (Goal $goal) use ($notifications, $today): void {
                $notifications->send(
                    (int) $goal->user_id,
                    'savings_reminder',
                    'Daily savings reminder',
                    'You have not added money to “'.$goal->name.'” today. Add a contribution to keep your savings plan moving.',
                    ['goal_id' => $goal->id, 'reminder_date' => $today->toDateString()],
                    'savings_reminders',
                    'goal:'.$goal->id.':daily:'.$today->toDateString(),
                );
            });

        RecurringTransaction::query()->where('is_active', true)
            ->whereDate('next_due_date', '<=', $today->copy()->addDays(1))
            ->each(function (RecurringTransaction $recurring) use ($notifications, $today): void {
                $dueDate = Carbon::parse($recurring->next_due_date);
                $days = $today->diffInDays($dueDate, false);
                $notifications->send(
                    (int) $recurring->user_id,
                    'recurring_transaction',
                    $days < 0 ? 'Recurring transaction overdue' : 'Recurring transaction due soon',
                    ($recurring->description ?: ucfirst($recurring->type)).' is scheduled '.($days < 0 ? abs($days).' day(s) ago.' : ($days == 0 ? 'today.' : 'tomorrow.')),
                    ['recurring_transaction_id' => $recurring->id, 'due_date' => $dueDate->toDateString()],
                    null,
                    'recurring:'.$recurring->id.':'.$dueDate->toDateString(),
                );
            });

        BudgetCategory::query()->with('budget')
            ->where('spent_amount', '>', 0)
            ->whereHas('budget', fn ($query) => $query->where('is_active', true))
            ->each(function (BudgetCategory $category) use ($notifications): void {
                $budget = $category->budget;
                $ratio = (float) $category->allocated_amount > 0
                    ? (float) $category->spent_amount / (float) $category->allocated_amount
                    : 0;
                if ($ratio < 0.8) {
                    return;
                }
                $limitReached = $ratio >= 1;
                $threshold = $limitReached ? 'limit' : '80-percent';
                $notifications->send(
                    (int) $budget->user_id,
                    'budget_alert',
                    $limitReached ? 'Budget limit reached' : 'Budget getting close',
                    $limitReached
                        ? 'A category in “'.$budget->name.'” has reached its allocated limit.'
                        : 'A category in “'.$budget->name.'” has used at least 80% of its allocation.',
                    ['budget_id' => $budget->id, 'budget_category_id' => $category->id, 'spent_amount' => $category->spent_amount, 'allocated_amount' => $category->allocated_amount],
                    'budget_alerts',
                    'budget:'.$category->id.':'.$threshold.':'.$budget->start_date?->toDateString(),
                );
            });

        if ($today->day === 1) {
            $periodStart = $today->copy()->subMonthNoOverflow()->startOfMonth();
            $periodEnd = $today->copy()->subMonthNoOverflow()->endOfMonth();
            User::query()->each(function (User $user) use ($notifications, $periodStart, $periodEnd): void {
                $expenses = Transaction::query()->where('user_id', $user->id)
                    ->where('type', 'like', '%expense%')
                    ->whereBetween('transaction_date', [$periodStart, $periodEnd])
                    ->count();
                $income = Transaction::query()->where('user_id', $user->id)
                    ->where('type', 'like', '%income%')
                    ->whereBetween('transaction_date', [$periodStart, $periodEnd])
                    ->count();
                $notifications->send(
                    (int) $user->id,
                    'monthly_summary',
                    'Your monthly finance summary',
                    'Last month, you recorded '.$income.' income and '.$expenses.' expense transactions.',
                    ['period_start' => $periodStart->toDateString(), 'period_end' => $periodEnd->toDateString(), 'income_transactions' => $income, 'expense_transactions' => $expenses],
                    'monthly_summary',
                    'monthly-summary:'.$user->id.':'.$periodStart->format('Y-m'),
                );
            });
        }

        $this->info('Finance notifications generated.');

        return self::SUCCESS;
    }
}
