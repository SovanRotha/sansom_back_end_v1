<?php

namespace App\Models\Scopes;

use App\Http\Middleware\EnsureUserIsAdmin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Limits every query to the records of the person who is signed in. Scheduled commands have
 * no signed-in person and the admin routes count for everyone, so neither is limited.
 */
class OwnerScope implements Scope
{
    /**
     * @param  string|null  $parent  The relation that has the owner, for records without their own user_id.
     * @param  string|null  $sharedColumn  A yes/no column that makes a record readable by everyone.
     */
    public function __construct(
        private readonly ?string $parent = null,
        private readonly ?string $sharedColumn = null,
    ) {}

    public function apply(Builder $builder, Model $model): void
    {
        $ownerId = self::ownerId();
        if ($ownerId === null) {
            return;
        }
        if ($this->parent !== null) {
            $builder->whereHas($this->parent);

            return;
        }

        $builder->where(fn (Builder $query): Builder => $query
            ->where($model->qualifyColumn('user_id'), $ownerId)
            ->when($this->sharedColumn !== null, fn (Builder $shared): Builder => $shared->orWhere($model->qualifyColumn($this->sharedColumn), true)));
    }

    /** The person whose records may be used now, or null when there is no limit. */
    public static function ownerId(): ?int
    {
        return request()->attributes->get(EnsureUserIsAdmin::SEES_EVERYONE) === true
            ? null
            : Auth::user()?->getAuthIdentifier();
    }
}
