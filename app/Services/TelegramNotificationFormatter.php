<?php

namespace App\Services;

use App\Models\BillReminder;
use App\Models\BudgetCategory;
use App\Models\Currency;
use App\Models\Goal;
use App\Models\Notification;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\UserSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns a notification into Telegram HTML. The first line always carries the
 * icon and the key fact, because phones show only that line in a preview.
 */
class TelegramNotificationFormatter
{
    private const MAX_LISTED_TRANSACTIONS = 10;

    private const DEFAULT_TIMEZONE = 'Asia/Phnom_Penh';

    public function format(Notification $notification): string
    {
        $formatted = match ($notification->type) {
            'transaction', 'transaction_import' => $this->formatTransactions($notification),
            'bill_reminder', 'payment' => $this->formatBill($notification),
            'savings_goal', 'savings_reminder' => $this->formatGoal($notification),
            'recurring_transaction' => $this->formatRecurring($notification),
            'budget_alert' => $this->formatBudget($notification),
            'monthly_summary' => $this->formatMonthlySummary($notification),
            'ai_recommendation' => $this->formatRecommendation($notification),
            'record_change' => $this->formatRecordChange($notification),
            'rent_reminder' => $this->formatRent($notification),
            'rent_payment' => $this->formatRentPayment($notification),
            default => null,
        };

        return $formatted ?? $this->formatDefault($notification);
    }

    private function formatTransactions(Notification $notification): ?string
    {
        $ids = $notification->data['transaction_ids'] ?? [$notification->data['transaction_id'] ?? null];
        $transactions = Transaction::query()
            ->with(['account', 'category', 'currency', 'transferAccount'])
            ->where('user_id', $notification->user_id)
            ->whereIn('id', array_filter((array) $ids, 'is_numeric'))
            ->orderBy('id')
            ->get();
        if ($transactions->isEmpty()) {
            return null;
        }

        $isImport = $notification->type === 'transaction_import';

        return $transactions->count() === 1
            ? $this->formatTransaction($transactions->first(), $isImport)
            : $this->formatTransactionList($transactions);
    }

    private function formatTransaction(Transaction $transaction, bool $isImport): string
    {
        [$icon, $label] = $this->direction($transaction->type);

        return $this->card($icon, $label.'  '.$this->signedMoney($transaction), [
            '👤' => $transaction->description,
            '🏦' => collect([$transaction->account?->name, $transaction->transferAccount?->name])->filter()->implode(' → '),
            '🏷' => $transaction->category?->name,
            // An entry made by hand with a time was made just now, which Telegram already shows.
            '📅' => $isImport || $this->hasOnlyADay($transaction) ? $this->transactionDate($transaction) : null,
        ], $isImport ? '📥 Imported from bank file' : null);
    }

    /** A transaction without a known time is stored as midnight UTC. */
    private function hasOnlyADay(Transaction $transaction): bool
    {
        return $transaction->transaction_date?->format('H:i:s') === '00:00:00';
    }

    private function transactionDate(Transaction $transaction): ?string
    {
        if ($this->hasOnlyADay($transaction)) {
            return $transaction->transaction_date->format('j M Y');
        }
        $timezone = UserSetting::query()->where('user_id', $transaction->user_id)->value('timezone');

        return $transaction->transaction_date
            ?->setTimezone(in_array($timezone, timezone_identifiers_list(), true) ? $timezone : self::DEFAULT_TIMEZONE)
            ->format('j M Y, H:i');
    }

    /** @param Collection<int, Transaction> $transactions */
    private function formatTransactionList(Collection $transactions): string
    {
        $lines = $transactions->take(self::MAX_LISTED_TRANSACTIONS)
            ->map(fn (Transaction $transaction): string => $this->direction($transaction->type)[0]
                .' <b>'.$this->escape($this->signedMoney($transaction)).'</b>  '
                .$this->escape(Str::limit($transaction->description ?: 'No description', 40)));
        $hidden = $transactions->count() - $lines->count();
        if ($hidden > 0) {
            $lines->push("…and {$hidden} more");
        }

        $totals = $transactions
            ->groupBy(fn (Transaction $transaction): string => $this->direction($transaction->type)[1].'|'.$transaction->currency_id)
            ->map(function (Collection $group): string {
                $first = $group->first();
                [$icon, $label] = $this->direction($first->type);

                return $icon.' '.$label.': <b>'.$this->escape($this->money($group->sum(fn (Transaction $transaction): float => (float) $transaction->amount), $first->currency)).'</b>';
            });

        return '📥 <b>'.$transactions->count()." transactions imported</b>\n"
            .'🏦 '.$this->escape((string) $transactions->first()->account?->name)
            ."\n\n<blockquote>".$lines->implode("\n")."</blockquote>\n\n".$totals->implode("\n");
    }

    private function formatBill(Notification $notification): ?string
    {
        $bill = BillReminder::query()
            ->with(['account', 'currency'])
            ->where('user_id', $notification->user_id)
            ->find($notification->data['bill_reminder_id'] ?? null);
        if ($bill === null) {
            return null;
        }

        $title = $notification->title;
        $icon = match (true) {
            $notification->type === 'payment' => '✅',
            str_contains($title, 'overdue') => '🚨',
            str_contains($title, 'due soon') => '⏰',
            default => '🧾',
        };
        $amount = $bill->amount === null ? '' : '  '.$this->money($bill->amount, $bill->currency);

        return $this->card($icon, $title.$amount, [
            '🧾' => $bill->name,
            '📅' => 'Due '.$bill->due_date->format('j M Y'),
            '🏦' => $bill->account?->name,
        ]);
    }

    private function formatGoal(Notification $notification): ?string
    {
        $goal = Goal::query()
            ->with('currency')
            ->where('user_id', $notification->user_id)
            ->find($notification->data['goal_id'] ?? null);
        if ($goal === null) {
            return null;
        }

        $saved = (float) ($notification->data['saved_amount'] ?? $goal->current_amount);
        $icon = match (true) {
            str_contains($notification->title, 'reached') => '🎉',
            $notification->type === 'savings_reminder' => '⏰',
            default => '🌱',
        };

        return $this->card($icon, $notification->title, [
            '🎯' => $goal->name,
            '💰' => $this->money($saved, $goal->currency).' of '.$this->money($goal->target_amount, $goal->currency),
            '📅' => $goal->target_date ? 'Target '.$goal->target_date->format('j M Y') : null,
            '💡' => is_string($notification->data['tip'] ?? null) ? $notification->data['tip'] : null,
        ], $this->progressBar($saved, (float) $goal->target_amount));
    }

    /** A record that was added, changed or removed, with what it holds. */
    private function formatRecordChange(Notification $notification): string
    {
        $data = $notification->data ?? [];
        $icon = match ($data['action'] ?? null) {
            'added' => '🆕',
            'removed' => '🗑',
            default => '✏️',
        };
        $text = fn (string $key): ?string => is_string($data[$key] ?? null) ? $data[$key] : null;

        return $this->card($icon, $notification->title, [
            '📝' => $text('name'),
            '💰' => $text('amount'),
            '📅' => $text('date'),
            '🪜' => $text('steps'),
            '🔄' => $text('changes'),
        ]);
    }

    private function formatRecurring(Notification $notification): ?string
    {
        $recurring = RecurringTransaction::query()
            ->with(['account', 'currency'])
            ->where('user_id', $notification->user_id)
            ->find($notification->data['recurring_transaction_id'] ?? null);
        if ($recurring === null) {
            return null;
        }

        [$icon, $label] = $this->direction($recurring->type);

        return $this->card(str_contains($notification->title, 'overdue') ? '🚨' : '🔁', $notification->title, [
            $icon => $label.'  '.$this->signedMoney($recurring),
            '👤' => $recurring->description,
            '🏦' => $recurring->account?->name,
            '📅' => 'Next '.$recurring->next_due_date->format('j M Y'),
        ]);
    }

    private function formatBudget(Notification $notification): ?string
    {
        $budgetCategory = BudgetCategory::query()
            ->with(['budget.currency', 'category'])
            ->whereHas('budget', fn (Builder $query): Builder => $query->where('user_id', $notification->user_id))
            ->find($notification->data['budget_category_id'] ?? null);
        if ($budgetCategory === null) {
            return null;
        }

        $spent = (float) $budgetCategory->spent_amount;
        $limit = (float) $budgetCategory->allocated_amount;
        $currency = $budgetCategory->budget->currency;

        return $this->card($spent >= $limit ? '🚨' : '⚠️', $notification->title, [
            '🏷' => $budgetCategory->category?->name,
            '📊' => $budgetCategory->budget->name,
            '💸' => $this->money($spent, $currency).' of '.$this->money($limit, $currency),
        ], $this->progressBar($spent, $limit));
    }

    private function formatMonthlySummary(Notification $notification): ?string
    {
        if (! isset($notification->data['income_transactions'], $notification->data['expense_transactions'])) {
            return null;
        }

        return $this->card('📅', $notification->title, [
            '🟢' => 'Money in: '.$notification->data['income_transactions'].' transactions',
            '🔴' => 'Money out: '.$notification->data['expense_transactions'].' transactions',
        ]);
    }

    private function formatRecommendation(Notification $notification): string
    {
        $body = $this->escape(Str::limit($notification->message, 3200));
        $body = preg_replace('/^• (.+)$/mu', '💡 <b>$1</b>', $body) ?? $body;
        $body = preg_replace(
            ['/\s*What I noticed:\s*/u', '/\s*Recommended next step:\s*/u'],
            ["\n👀 ", "\n👉 "],
            $body,
        ) ?? $body;

        return '🤖 <b>'.$this->escape($notification->title)."</b>\n\n<blockquote>".trim($body).'</blockquote>';
    }

    private function formatRent(Notification $notification): string
    {
        $data = $notification->data ?? [];
        if (($data['kind'] ?? null) === 'meters') {
            return $this->card('⚡', $notification->title, [
                '🏠' => implode(', ', (array) ($data['rooms'] ?? [])),
                '📅' => $data['period'] ?? null,
            ], 'Open Rentals and tap <b>Read meters</b>.');
        }

        return $this->card(($data['kind'] ?? null) === 'due' ? '⏰' : '🚨', $notification->title.'  '.($data['owed'] ?? ''), [
            '🏠' => collect([$data['property'] ?? null, $data['room'] ?? null])->filter()->implode(' · '),
            '👤' => $data['tenant'] ?? null,
            '🧾' => $data['period'] ?? null,
            '📅' => isset($data['due_date']) ? 'Due '.CarbonImmutable::parse($data['due_date'])->format('j M Y') : null,
        ], isset($data['rental_bill_id'], $data['room'])
            ? 'Paid part? Send <code>'.$this->escape($data['room'].' paid 50').'</code> here.'
            : null);
    }

    private function formatRentPayment(Notification $notification): string
    {
        $data = $notification->data ?? [];
        $owed = $data['owed'] ?? null;

        return $this->card('🟢', 'Rent received  +'.($data['amount'] ?? ''), [
            '🏠' => collect([$data['property'] ?? null, $data['room'] ?? null])->filter()->implode(' · '),
            '👤' => $data['tenant'] ?? null,
            '🧾' => isset($data['period']) ? $data['period'].' · paid '.($data['paid_so_far'] ?? '').' of '.($data['total'] ?? '') : null,
            '💰' => isset($data['account']) ? 'Into '.$data['account'] : null,
            '📅' => isset($data['paid_on']) ? CarbonImmutable::parse($data['paid_on'])->format('j M Y') : null,
        ], $owed === null ? '✅ <b>Paid in full</b>' : '⏳ Still owes <b>'.$this->escape($owed).'</b>');
    }

    /**
     * Buttons under a notification: a late or due rent alert can be marked paid from the chat.
     *
     * @return list<list<array{text: string, callback_data: string}>>|null
     */
    public function buttons(Notification $notification): ?array
    {
        $data = $notification->data ?? [];
        if ($notification->type !== 'rent_reminder' || ! in_array($data['kind'] ?? null, ['due', 'late'], true)
            || ! is_numeric($data['rental_bill_id'] ?? null)) {
            return null;
        }

        return [[[
            'text' => trim('✅ Paid in full '.($data['owed'] ?? '')),
            'callback_data' => 'rf:'.(int) $data['rental_bill_id'],
        ]]];
    }

    private function formatDefault(Notification $notification): string
    {
        $type = strtolower($notification->type);
        $icon = match (true) {
            $type === 'announcement' => '📢',
            $type === 'security' => '🔐',
            str_contains(strtolower($notification->title), 'failed') => '❌',
            str_contains($type, 'bill'), str_contains($type, 'payment') => '🧾',
            str_contains($type, 'budget') => '📊',
            str_contains($type, 'saving'), str_contains($type, 'goal') => '🌱',
            str_contains($type, 'recurring') => '🔁',
            str_contains($type, 'import') => '📥',
            str_contains($type, 'transaction') => '💳',
            str_contains($type, 'monthly') => '📅',
            default => '🔔',
        };

        return "{$icon} <b>".$this->escape($notification->title)."</b>\n\n<blockquote>"
            .$this->escape(Str::limit($notification->message, 3200)).'</blockquote>';
    }

    /** @param array<string, string|null> $details Text for each icon; empty ones are left out. */
    private function card(string $icon, string $headline, array $details, ?string $footer = null): string
    {
        $lines = collect($details)
            ->filter(fn (?string $text): bool => filled($text))
            ->map(fn (string $text, string $detailIcon): string => $detailIcon.' '.$this->escape($text));
        $card = "{$icon} <b>".$this->escape($headline).'</b>';
        if ($lines->isNotEmpty()) {
            $card .= "\n\n<blockquote>".$lines->implode("\n").'</blockquote>';
        }

        return $footer === null ? $card : $card."\n\n".$footer;
    }

    /** @return array{string, string, string} Icon, label and sign. */
    private function direction(string $type): array
    {
        $type = strtolower($type);

        return match (true) {
            str_contains($type, 'income') => ['🟢', 'Money in', '+'],
            str_contains($type, 'transfer') => ['🔵', 'Transfer', ''],
            default => ['🔴', 'Money out', '−'],
        };
    }

    private function signedMoney(Transaction|RecurringTransaction $transaction): string
    {
        return $this->direction($transaction->type)[2].$this->money($transaction->amount, $transaction->currency);
    }

    private function money(string|float $amount, ?Currency $currency): string
    {
        $amount = (float) $amount;
        $decimals = fmod($amount, 1.0) === 0.0 ? 0 : max(2, (int) $currency?->decimal_places);

        return trim(number_format($amount, $decimals).' '.($currency?->symbol ?: $currency?->code));
    }

    private function progressBar(float $value, float $total): ?string
    {
        if ($total <= 0) {
            return null;
        }

        $percent = max(0, (int) floor($value / $total * 100));
        $filled = min(10, intdiv($percent, 10));

        return str_repeat('▰', $filled).str_repeat('▱', 10 - $filled)." <b>{$percent}%</b>";
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
