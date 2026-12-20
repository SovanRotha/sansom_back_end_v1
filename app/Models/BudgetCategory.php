<?php

namespace App\Models;

use App\Models\Scopes\OwnerScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['budget_id', 'category_id', 'allocated_amount', 'spent_amount'])]
class BudgetCategory extends Model
{
    protected function casts(): array
    {
        return [
            'allocated_amount' => 'decimal:4',
            'spent_amount' => 'decimal:4',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new OwnerScope(parent: 'budget'));
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TransactionCategory::class, 'category_id');
    }
}
