<?php

namespace App\Models;

use App\Models\Scopes\OwnerScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['room_id', 'name', 'phone', 'move_in_date', 'contract_end_date', 'move_out_date', 'deposit_amount', 'notes'])]
class RentalTenant extends Model
{
    protected function casts(): array
    {
        return [
            'move_in_date' => 'date',
            'contract_end_date' => 'date',
            'move_out_date' => 'date',
            'deposit_amount' => 'decimal:4',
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
