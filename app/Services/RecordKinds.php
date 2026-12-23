<?php

namespace App\Services;

/** What each kind of finance record is called, by the start of its route name. */
class RecordKinds
{
    /** @var array<string, string> */
    public const NAMES = [
        'financial-institutions' => 'Bank',
        'financial-accounts' => 'Account',
        'currencies' => 'Currency',
        'transaction-categories' => 'Category',
        'transaction-tags' => 'Tag',
        'transaction-tag-assignments' => 'Tag on a transaction',
        'recurring-transactions' => 'Recurring transaction',
        'transactions' => 'Transaction',
        'transaction-imports' => 'Upload',
        'imported-transactions' => 'Uploaded transaction',
        'budgets' => 'Budget',
        'budget-categories' => 'Budget category',
        'goals' => 'Savings goal',
        'goal-contributions' => 'Savings deposit',
        'goals.plan' => 'Saving plan',
        'bill-reminders' => 'Bill',
        'attachments' => 'Attachment',
        'user-profiles' => 'Profile',
        'user-settings' => 'Setting',
        'users' => 'Person',
        'feedback' => 'Feedback message',
    ];
}
