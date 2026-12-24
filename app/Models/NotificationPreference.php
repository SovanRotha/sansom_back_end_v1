<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'email_enabled', 'budget_alerts', 'savings_reminders', 'monthly_summary', 'activity_alerts', 'telegram_enabled', 'telegram_chat_id', 'telegram_link_token', 'telegram_link_expires_at', 'telegram_username', 'telegram_name', 'telegram_last_transaction_ids'])]
class NotificationPreference extends Model
{
    protected $hidden = ['telegram_chat_id', 'telegram_link_token', 'telegram_username', 'telegram_name', 'telegram_last_transaction_ids'];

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
            'telegram_last_transaction_ids' => 'array',
        ];
    }

    /** Telegram gives group chats negative ids; only a private chat with the bot is ever used. */
    public static function isPrivateChatId(?string $chatId): bool
    {
        return $chatId !== null && preg_match('/^[1-9][0-9]*$/', $chatId) === 1;
    }

    /** Whether alerts go to a private chat, and only there. */
    public function hasPrivateTelegramChat(): bool
    {
        return self::isPrivateChatId($this->telegram_chat_id);
    }

    /** How the linked Telegram account is shown on the website, such as @dara or Dara. */
    public function telegramAccountLabel(): ?string
    {
        if (! $this->hasPrivateTelegramChat()) {
            return null;
        }

        return filled($this->telegram_username) ? '@'.$this->telegram_username : ($this->telegram_name ?: null);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
