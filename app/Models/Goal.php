<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'name',
    'target_amount',
    'currency_id',
    'current_amount',
    'target_date',
    'plan_frequency',
    'status',
    'reminder_mode',
    'description',
    'icon',
    'color',
    'account_id',
])]
class Goal extends Model
{
    use BelongsToOwner;

    /** @var array<string, mixed> */
    protected $attributes = ['reminder_mode' => 'milestones'];

    protected function casts(): array
    {
        return [
            'target_amount' => 'decimal:4',
            'current_amount' => 'decimal:4',
            'target_date' => 'date',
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

    /** Where the saved money is kept. */
    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'account_id');
    }

    public function contributions(): HasMany
    {
        return $this->hasMany(GoalContribution::class);
    }

    /** The saving plan, in the order the steps are due. */
    public function planSteps(): HasMany
    {
        return $this->hasMany(GoalPlanStep::class)->orderBy('due_date')->orderBy('id');
    }
}
