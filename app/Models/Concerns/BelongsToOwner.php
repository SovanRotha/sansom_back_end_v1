<?php

namespace App\Models\Concerns;

use App\Models\Scopes\OwnerScope;

/**
 * Keeps a record with its own user_id private to that person.
 */
trait BelongsToOwner
{
    public static function bootBelongsToOwner(): void
    {
        static::addGlobalScope(static::ownerScope());

        static::creating(function (self $record): void {
            $record->user_id = OwnerScope::ownerId() ?? $record->user_id;
        });
        static::updating(function (self $record): void {
            $record->refuseOtherPeople();
            if (OwnerScope::ownerId() !== null) {
                $record->user_id = $record->getOriginal('user_id');
            }
        });
        static::deleting(fn (self $record) => $record->refuseOtherPeople());
    }

    protected static function ownerScope(): OwnerScope
    {
        return new OwnerScope;
    }

    /** Someone else’s record can still be readable when it is shared. */
    private function refuseOtherPeople(): void
    {
        $ownerId = OwnerScope::ownerId();
        abort_if($ownerId !== null && (int) $this->getOriginal('user_id') !== $ownerId, 403, 'Only the person who added this can change it.');
    }
}
