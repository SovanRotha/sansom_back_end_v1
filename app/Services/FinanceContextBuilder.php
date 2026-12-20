<?php

namespace App\Services;

use App\Models\User;

class FinanceContextBuilder
{
    /** @return array<string, mixed> */
    public function build(User $user): array
    {
        $transactions = $user->transactions()
            ->with(['category:id,name', 'currency:id,code', 'account:id,name'])
            ->latest('transaction_date')
            ->limit(50)
            ->get()
            ->map(fn ($transaction) => [
                'date' => $transaction->transaction_date?->toDateString(),
                'type' => $transaction->type,
                'amount' => $transaction->amount,
                'currency' => $transaction->currency?->code,
                'category' => $transaction->category?->name,
                'account' => $transaction->account?->name,
                'description' => $transaction->description,
            ]);

        $budgets = $user->budgets()
            ->where('is_active', true)
            ->with(['currency:id,code', 'categories.category:id,name'])
            ->get()
            ->map(fn ($budget) => [
                'name' => $budget->name,
                'period' => [$budget->start_date?->toDateString(), $budget->end_date?->toDateString()],
                'amount' => $budget->total_amount,
                'currency' => $budget->currency?->code,
                'categories' => $budget->categories->map(fn ($category) => [
                    'name' => $category->category?->name,
                    'allocated' => $category->allocated_amount,
                    'spent' => $category->spent_amount,
                ])->values(),
            ]);

        $goals = $user->goals()
            ->where('status', 'active')
            ->with('currency:id,code')
            ->get()
            ->map(fn ($goal) => [
                'name' => $goal->name,
                'status' => $goal->status,
                'target' => $goal->target_amount,
                'saved' => $goal->current_amount,
                'currency' => $goal->currency?->code,
                'target_date' => $goal->target_date?->toDateString(),
            ]);

        $upcomingBills = $user->billReminders()
            ->where('is_paid', false)
            ->whereDate('due_date', '<=', now()->addDays(30))
            ->with('currency:id,code')
            ->orderBy('due_date')
            ->limit(30)
            ->get()
            ->map(fn ($bill) => [
                'name' => $bill->name,
                'due_date' => $bill->due_date?->toDateString(),
                'amount' => $bill->amount,
                'currency' => $bill->currency?->code,
            ]);

        return [
            'as_of' => now()->toDateString(),
            'transactions_last_50' => $transactions->values(),
            'active_budgets' => $budgets->values(),
            'active_savings_goals' => $goals->values(),
            'unpaid_bills_due_within_30_days_or_overdue' => $upcomingBills->values(),
        ];
    }
}
