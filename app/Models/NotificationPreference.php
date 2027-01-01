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

    /**
     * Sends this person's alerts to a private Telegram chat and lets them use the bot there.
     * Also tells them on the website, so a connection someone else made does not go unnoticed.
     *
     * @param  array<string, mixed>  $from  Who is using the chat, as Telegram describes them.
     */
    public function connectTelegram(string $chatId, array $from): void
    {
        $username = is_string($from['username'] ?? null) ? mb_substr($from['username'], 0, 64) : null;
        $name = trim(implode(' ', array_filter([
            is_string($from['first_name'] ?? null) ? $from['first_name'] : null,
            is_string($from['last_name'] ?? null) ? $from['last_name'] : null,
        ])));
        $alreadyThisChat = $this->telegram_enabled && $this->telegram_chat_id === $chatId;

        $this->update([
            'telegram_chat_id' => $chatId,
            'telegram_enabled' => true,
            'telegram_link_token' => null,
            'telegram_link_expires_at' => null,
            'telegram_username' => $username,
            'telegram_name' => $name !== '' ? mb_substr($name, 0, 128) : null,
            'telegram_last_transaction_ids' => $alreadyThisChat ? $this->telegram_last_transaction_ids : null,
        ]);

        if ($alreadyThisChat) {
            return;
        }
        $account = $this->telegramAccountLabel() ?? 'a Telegram account';
        Notification::query()->create([
            'user_id' => $this->user_id,
            'type' => 'security',
            'title' => 'Telegram connected',
            'message' => "Your Sansom alerts now go to {$account} on Telegram. If this was not you, disconnect it in Notifications.",
            'data' => ['telegram_account' => $account],
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
