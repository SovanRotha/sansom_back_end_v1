<?php

namespace App\Models;

use App\Models\Scopes\OwnerScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['bill_id', 'amount', 'paid_on', 'account_id', 'transaction_id', 'notes'])]
class RentalPayment extends Model
{
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'paid_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new OwnerScope(parent: 'bill'));
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(RentalBill::class, 'bill_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'account_id');
    }

    /** The income transaction that put this money in the account. */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
