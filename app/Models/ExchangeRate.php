<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A rate from FastForex, the same for everyone. Each person reaches it through their own currencies.
 */
#[Fillable([
    'base_code',
    'target_code',
    'rate',
    'effective_date',
    'source',
])]
class ExchangeRate extends Model
{
    public $timestamps = false;

    /** The website and the app match rates to their own currencies by id. */
    protected $appends = ['base_currency_id', 'target_currency_id'];

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:8',
            'effective_date' => 'date',
            'created_at' => 'datetime',
        ];
    }

    /** The signed-in person's currency with this code. */
    public function baseCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'base_code', 'code');
    }

    public function targetCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'target_code', 'code');
    }

    protected function baseCurrencyId(): Attribute
    {
        return Attribute::get(fn (): ?int => $this->baseCurrency?->id);
    }

    protected function targetCurrencyId(): Attribute
    {
        return Attribute::get(fn (): ?int => $this->targetCurrency?->id);
    }
}
