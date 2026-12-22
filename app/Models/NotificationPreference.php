<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'email_enabled', 'budget_alerts', 'savings_reminders', 'monthly_summary', 'activity_alerts', 'telegram_enabled', 'telegram_chat_id', 'telegram_link_token', 'telegram_link_expires_at'])]
class NotificationPreference extends Model
{
    protected $hidden = ['telegram_chat_id', 'telegram_link_token'];

    protected function casts(): array
    {
        return [
            'email_enabled' => 'boolean',
            'budget_alerts' => 'boolean',
            'savings_reminders' => 'boolean',
            'monthly_summary' => 'boolean',
            'activity_alerts' => 'boolean',
            'telegram_enabled' => 'boolean',
            'telegram_link_expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
