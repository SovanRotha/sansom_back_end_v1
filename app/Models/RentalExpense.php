<?php

namespace App\Models;

use App\Models\Scopes\OwnerScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money an owner paid out for a property. Paid from an account, it is also an expense transaction there. */
#[Fillable(['property_id', 'category', 'amount', 'currency_id', 'period', 'spent_on', 'account_id', 'transaction_id', 'notes'])]
class RentalExpense extends Model
{
    /** @var list<string> */
    public const CATEGORIES = ['electricity', 'water', 'repair', 'cleaning', 'internet', 'tax', 'other'];

    protected static function booted(): void
    {
        static::addGlobalScope(new OwnerScope(parent: 'property'));
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'period' => 'date',
            'spent_on' => 'date',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(RentalProperty::class, 'property_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'account_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
