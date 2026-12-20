<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\NotificationPreference;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramBot
{
    public function __construct(private readonly TelegramNotificationFormatter $formatter) {}

    public function handleStartMessage(string $text, string $chatId): bool
    {
        if (! preg_match('/^\/start\s+([A-Za-z0-9_-]{20,64})$/', trim($text), $matches)) {
            return false;
        }

        $preferences = NotificationPreference::query()
            ->where('telegram_link_token', $matches[1])
            ->where('telegram_link_expires_at', '>', now())
            ->first();
        if (! $preferences) {
            $this->sendMessage($chatId, '⌛ That Sansom connection link has expired. Create a new one from Notification settings.');

            return true;
        }

        $chatAlreadyLinked = NotificationPreference::query()
            ->where('telegram_chat_id', $chatId)
            ->where('id', '!=', $preferences->id)
            ->exists();
        if ($chatAlreadyLinked) {
            $this->sendMessage($chatId, '⚠️ This Telegram chat is already connected to another Sansom account.');

            return true;
        }

        $preferences->update([
            'telegram_chat_id' => $chatId,
            'telegram_enabled' => true,
            'telegram_link_token' => null,
            'telegram_link_expires_at' => null,
        ]);
        $this->sendMessage($chatId, "✅ Sansom notifications are now connected to this Telegram chat.\n\n🟢 Money in\n🔴 Money out\n🔵 Transfer");

        return true;
    }

    public function sendNotification(Notification $notification): bool
    {
        $preferences = NotificationPreference::query()
            ->where('user_id', $notification->user_id)
            ->where('telegram_enabled', true)
            ->whereNotNull('telegram_chat_id')
            ->first();
        if (! $preferences) {
            return false;
        }

        return $this->sendMessage(
            $preferences->telegram_chat_id,
            $this->formatter->format($notification),
            'HTML',
        );
    }

    public function sendMessage(string $chatId, string $message, ?string $parseMode = null): bool
    {
        $token = config('services.telegram.bot_token');
        if (! is_string($token) || $token === '') {
            return false;
        }

        try {
            $payload = [
                'chat_id' => $chatId,
                'text' => $message,
                'disable_web_page_preview' => true,
            ];
            if ($parseMode !== null) {
                $payload['parse_mode'] = $parseMode;
            }
            $response = Http::timeout(5)->post("https://api.telegram.org/bot{$token}/sendMessage", $payload);

            if (! $response->successful() || ! $response->json('ok')) {
                Log::warning('Telegram message delivery failed.', ['status' => $response->status()]);

                return false;
            }

            return true;
        } catch (\Throwable $exception) {
            Log::warning('Telegram message delivery failed.', ['exception' => $exception::class]);

            return false;
        }
    }
}
