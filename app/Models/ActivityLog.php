<?php

namespace App\Models;

use App\Services\RecordKinds;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One entry of the security log. Only admins read it. */
#[Fillable([
    'user_id', 'email', 'action', 'record_type', 'record_id', 'fields', 'status',
    'ip_address', 'device_type', 'device_name', 'os', 'browser', 'user_agent', 'created_at',
])]
class ActivityLog extends Model
{
    use MassPrunable;

    /** How long entries are kept. */
    public const KEEP_DAYS = 180;

    public const SIGN_IN_ACTIONS = ['login', 'login_failed', 'login_blocked', 'login_throttled', 'register', 'logout'];

    /** @var list<string> */
    public const FAILED_SIGN_INS = ['login_failed', 'login_blocked', 'login_throttled'];

    /** @var array<string, string> Requests without a route name, in words. */
    public const ACTION_LABELS = [
        'POST ai/chat' => 'Asked the AI assistant',
        'POST ai/insights/generate' => 'Asked for AI insights',
        'DELETE ai/conversations/{conversation}' => 'Removed an AI conversation',
        'DELETE ai/insights/{insight}' => 'Removed an AI insight',
        'POST transaction-imports/analyze' => 'Uploaded a file to read',
        'POST transaction-imports/{transactionImport}/commit' => 'Recorded an upload',
        'POST telegram/connect' => 'Started linking Telegram',
        'DELETE telegram/connect' => 'Unlinked Telegram',
        'PUT notification-preferences' => 'Changed notification settings',
        'POST notifications' => 'Added a notification',
        'DELETE notifications/{notification}' => 'Removed a notification',
        'POST user-profiles/{userProfile}/avatar' => 'Changed their profile photo',
        'DELETE user-profiles/{userProfile}/avatar' => 'Removed their profile photo',
        'POST financial-institutions/{financialInstitution}/logo' => 'Changed a bank logo',
        'DELETE financial-institutions/{financialInstitution}/logo' => 'Removed a bank logo',
        'PUT admin/users/{user}/password' => 'Admin: set a person’s password',
        'POST admin/notifications' => 'Admin: sent a message',
        'PATCH admin/controls' => 'Admin: changed the app controls',
    ];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'fields' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    /** The entry in words, such as “Signed in” or “Changed a savings goal”. */
    public function label(): string
    {
        if (isset(self::ACTION_LABELS[$this->action])) {
            return self::ACTION_LABELS[$this->action];
        }
        $kind = $this->record_type === null ? null : strtolower(RecordKinds::NAMES[$this->record_type] ?? str_replace('-', ' ', $this->record_type));
        [$area, $verb] = $this->parts();
        $label = match ($verb) {
            'login' => 'Signed in',
            'login_failed' => 'Failed sign-in',
            'login_blocked' => 'Blocked account tried to sign in',
            'login_throttled' => 'Too many sign-in attempts',
            'register' => 'Created an account',
            'logout' => 'Signed out',
            'store' => 'Added '.($kind === null ? 'a record' : $this->withArticle($kind)),
            'update' => 'Changed '.($kind === null ? 'a record' : $this->withArticle($kind)),
            'destroy' => 'Removed '.($kind === null ? 'a record' : $this->withArticle($kind)),
            'index' => 'Opened '.($kind === null ? 'a list' : 'the '.$kind.' list'),
            'show' => 'Opened '.($kind === null ? 'a record' : $this->withArticle($kind)),
            default => ucfirst(str_replace(['-', '_', '.', '/'], ' ', $this->action)),
        };

        if ($this->status === 403) {
            return 'Was refused: '.lcfirst($label);
        }

        return $area === 'admin' ? 'Admin: '.lcfirst($label) : $label;
    }

    /** @return array{0: string|null, 1: string} Whether it was in the admin area, and what was done. */
    private function parts(): array
    {
        $segments = explode('.', $this->action);
        $area = $segments[0] === 'admin' ? 'admin' : null;

        return [$area, (string) end($segments)];
    }

    private function withArticle(string $kind): string
    {
        return (preg_match('/^[aeiou]/', $kind) ? 'an ' : 'a ').$kind;
    }
}
