<?php

namespace App\Models;

use App\Models\Scopes\OwnerScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['room_id', 'bill_id', 'meter', 'reading', 'read_on'])]
class RentalMeterReading extends Model
{
    public const METERS = ['electricity', 'water'];

    protected function casts(): array
    {
        return [
            'reading' => 'decimal:4',
            'read_on' => 'date',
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
}
