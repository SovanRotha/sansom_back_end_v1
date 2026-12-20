<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use App\Models\Scopes\OwnerScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['user_id', 'name', 'icon', 'color', 'type', 'parent_id', 'is_system'])]
class TransactionCategory extends Model
{
    use BelongsToOwner;

    /** System categories can be read by everyone. */
    protected static function ownerScope(): OwnerScope
    {
        return new OwnerScope(sharedColumn: 'is_system');
    }

    protected function casts(): array
    {
        return ['is_system' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'category_id');
    }
}
