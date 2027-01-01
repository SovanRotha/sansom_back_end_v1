<?php

namespace App\Models;

use App\Models\Scopes\OwnerScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['room_id', 'tenant_id', 'period', 'due_date', 'lines', 'total_amount', 'currency_id', 'notes'])]
class RentalBill extends Model
{
    /** Bills with money still owed on them, with the same half-cent leeway as status(). */
    #[Scope]
    protected function unpaid(Builder $query): void
    {
        $query->whereRaw('total_amount - 0.005 > (select coalesce(sum(amount), 0) from rental_payments where rental_payments.bill_id = rental_bills.id)');
    }

    protected function casts(): array
    {
        return [
            'period' => 'date',
            'due_date' => 'date',
            'lines' => 'array',
            'total_amount' => 'decimal:4',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new OwnerScope(parent: 'room'));
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(RentalRoom::class, 'room_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(RentalTenant::class, 'tenant_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(RentalPayment::class, 'bill_id');
    }

    public function paidAmount(): float
    {
        return round((float) $this->payments->sum('amount'), 4);
    }

    /** What is still owed; never below zero. */
    public function balanceDue(): float
    {
        return max(0, round((float) $this->total_amount - $this->paidAmount(), 4));
    }

    /** unpaid, partial or paid. Less than half a cent short still counts as paid, because of rounding. */
    public function status(): string
    {
        $paid = $this->paidAmount();

        return match (true) {
            $paid <= 0 => 'unpaid',
            $paid + 0.005 >= (float) $this->total_amount => 'paid',
            default => 'partial',
        };
    }
}
