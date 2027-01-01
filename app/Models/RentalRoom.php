<?php

namespace App\Models;

use App\Models\Scopes\OwnerScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['property_id', 'name', 'rent_amount', 'electricity_rate', 'water_rate', 'notes'])]
class RentalRoom extends Model
{
    protected function casts(): array
    {
        return [
            'rent_amount' => 'decimal:4',
            'electricity_rate' => 'decimal:4',
            'water_rate' => 'decimal:4',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new OwnerScope(parent: 'property'));
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(RentalProperty::class, 'property_id');
    }

    public function tenants(): HasMany
    {
        return $this->hasMany(RentalTenant::class, 'room_id');
    }

    /** Whoever lives there now: moved in, and not moved out yet. */
    public function currentTenant(): HasOne
    {
        $today = now()->toDateString();

        // Compared as dates: SQLite keeps a date with a time, which is after the bare day as text.
        return $this->hasOne(RentalTenant::class, 'room_id')
            ->whereDate('move_in_date', '<=', $today)
            ->where(fn ($query) => $query->whereNull('move_out_date')->orWhereDate('move_out_date', '>', $today))
            ->latestOfMany('move_in_date');
    }

    public function meterReadings(): HasMany
    {
        return $this->hasMany(RentalMeterReading::class, 'room_id');
    }

    public function bills(): HasMany
    {
        return $this->hasMany(RentalBill::class, 'room_id');
    }

    /** The room's own price, or else the property's. */
    public function rate(string $meter): ?float
    {
        $rate = $this->getAttribute($meter.'_rate') ?? $this->property?->getAttribute($meter.'_rate');

        return $rate === null ? null : (float) $rate;
    }
}
