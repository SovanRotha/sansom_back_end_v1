<?php

namespace App\Models;

use App\Enums\FinancialAccountType;
use App\Models\Concerns\BelongsToOwner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'institution_id',
    'currency_id',
    'name',
    'account_type',
    'account_number_masked',
    'opening_balance',
    'opening_balance_date',
    'is_active',
    'term_length',
    'term_unit',
])]
class FinancialAccount extends Model
{
    use BelongsToOwner;

    protected function casts(): array
    {
        return [
            'opening_balance' => 'decimal:4',
            'opening_balance_date' => 'date',
            'is_active' => 'boolean',
            'term_length' => 'integer',
        ];
    }

    /** The day a fixed savings account can be used again, counted from its opening balance date. */
    public function maturesOn(): ?CarbonImmutable
    {
        if ($this->account_type !== FinancialAccountType::FixedSavings->value || ! $this->term_length) {
            return null;
        }
        $opening = CarbonImmutable::parse($this->opening_balance_date->toDateString());

        return $this->term_unit === 'year'
            ? $opening->addYearsNoOverflow($this->term_length)
            : $opening->addMonthsNoOverflow($this->term_length);
    }

    /** Whether money must stay in this account for now. */
    public function isLocked(string $timezone): bool
    {
        $maturesOn = $this->maturesOn();

        return $maturesOn !== null && CarbonImmutable::now($timezone)->toDateString() < $maturesOn->toDateString();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function institution(): BelongsTo
    {
        return $this->belongsTo(FinancialInstitution::class, 'institution_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'account_id');
    }

    public function recurringTransactions(): HasMany
    {
        return $this->hasMany(RecurringTransaction::class, 'account_id');
    }
}
