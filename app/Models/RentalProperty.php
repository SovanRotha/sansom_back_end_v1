<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A building or house with rooms that its owner rents out. */
#[Fillable(['user_id', 'name', 'address', 'currency_id', 'account_id', 'utility_currency_id', 'electricity_rate', 'water_rate', 'fees', 'due_day', 'reading_day', 'payment_note', 'payment_qr', 'notes'])]
class RentalProperty extends Model
{
    use BelongsToOwner;

    /** @var array<string, mixed> */
    protected $attributes = ['due_day' => 5];

    protected function casts(): array
    {
        return [
            'electricity_rate' => 'decimal:4',
            'water_rate' => 'decimal:4',
            'fees' => 'array',
            'due_day' => 'integer',
            'reading_day' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function utilityCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'utility_currency_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'account_id');
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(RentalRoom::class, 'property_id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(RentalExpense::class, 'property_id');
    }
}
