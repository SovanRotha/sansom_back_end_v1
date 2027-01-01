<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'user_id',
    'account_id',
    'category_id',
    'amount',
    'currency_id',
    'transaction_date',
    'description',
    'notes',
    'type',
    'is_recurring',
    'recurring_rule_id',
    'transfer_account_id',
    'transfer_amount',
])]
class Transaction extends Model
{
    use BelongsToOwner;

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'transfer_amount' => 'decimal:4',
            'transaction_date' => 'datetime',
            'is_recurring' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'account_id');
    }

    /** Where the money of a transfer arrives. */
    public function transferAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'transfer_account_id');
    }

    /** The rent payment that put this money in the account. */
    public function rentalPayment(): HasOne
    {
        return $this->hasOne(RentalPayment::class);
    }

    /** The rental property cost that took this money out of the account. */
    public function rentalExpense(): HasOne
    {
        return $this->hasOne(RentalExpense::class);
    }

    /** The savings goal deposit that this transaction carries out. */
    public function goalContribution(): HasOne
    {
        return $this->hasOne(GoalContribution::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TransactionCategory::class, 'category_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function recurringRule(): BelongsTo
    {
        return $this->belongsTo(RecurringTransaction::class, 'recurring_rule_id');
    }

    public function tagAssignments(): HasMany
    {
        return $this->hasMany(TransactionTagAssignment::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }
}
