<?php

namespace App\Models;

use App\Models\Scopes\OwnerScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One dated amount in a goal's saving plan. */
#[Fillable(['goal_id', 'due_date', 'amount', 'goal_contribution_id'])]
class GoalPlanStep extends Model
{
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'due_date' => 'date:Y-m-d',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new OwnerScope(parent: 'goal'));
    }

    public function goal(): BelongsTo
    {
        return $this->belongsTo(Goal::class);
    }

    /** The contribution that saved this step, when it has been saved. */
    public function contribution(): BelongsTo
    {
        return $this->belongsTo(GoalContribution::class, 'goal_contribution_id');
    }
}
