<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use Database\Factories\UserFeedbackFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bug report, suggestion or other note a person sends to the Sansom team. Only admins
 * change its status, so status is not fillable.
 */
#[Fillable(['user_id', 'type', 'subject', 'message'])]
class UserFeedback extends Model
{
    /** @use HasFactory<UserFeedbackFactory> */
    use BelongsToOwner, HasFactory;

    public const array TYPES = ['bug', 'suggestion', 'other'];

    public const array STATUSES = ['open', 'reviewing', 'resolved', 'closed'];

    public const null UPDATED_AT = null;

    protected $table = 'user_feedback';

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
