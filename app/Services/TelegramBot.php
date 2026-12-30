<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\NotificationPreference;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramBot
{
    public function __construct(
        private readonly TelegramNotificationFormatter $formatter,
        private readonly TelegramExpenseRecorder $expenses,
        private readonly KhmerSpeech $speech,
    ) {}

    /**
     * Handle one update from Telegram, from the webhook or from polling. Telegram sends an
     * update again when it is not sure it arrived, so each one is only handled once.
     *
     * @param  array<string, mixed>  $update
     */
    public function handleUpdate(array $update): void
    {
        $message = $update['message'] ?? null;
        if (! is_array($message)) {
            return;
        }
        $updateId = $update['update_id'] ?? null;
        if (is_numeric($updateId) && ! Cache::add('telegram-update:'.$updateId, true, now()->addDay())) {
            return;
        }

        $this->handleMessage($message);
    }

    /** @param  array<string, mixed>  $message */
    public function handleMessage(array $message): void
    {
        $text = $message['text'] ?? null;
        $chatId = data_get($message, 'chat.id');
        if (! is_string($text) || ! is_numeric($chatId)) {
            return;
        }
        $chatId = (string) $chatId;
        $text = trim($text);
        $isLinkMessage = preg_match('/^\/start\s+([A-Za-z0-9_-]{20,64})$/', $text) === 1;

        // In a group everyone would see the alerts and could add spending, so only a private chat is used.
        if (data_get($message, 'chat.type') !== 'private' || ! NotificationPreference::isPrivateChatId($chatId)
            || (string) data_get($message, 'from.id') !== $chatId) {
            if ($isLinkMessage) {
                $this->sendMessage($chatId, '🔒 For your privacy, Sansom only connects in a private chat. Open a private chat with this bot and use the link from Notification settings there.');
            }

            return;
        }

        if ($isLinkMessage) {
            $this->handleStartMessage($text, $chatId, $message['from'] ?? []);

            return;
        }

        $preferences = NotificationPreference::query()
            ->with('user.settings')
            ->where('telegram_chat_id', $chatId)
            ->where('telegram_enabled', true)
            ->first();
        if ($preferences?->user === null) {
            $this->sendMessage($chatId, "👋 This chat is not connected to Sansom yet.\n\nSign in on the Sansom website, open Notifications, and tap Connect Telegram.\n\n👋 ឆាតនេះមិនទាន់ភ្ជាប់ជាមួយ Sansom នៅឡើយទេ។ ចូលគេហទំព័រ Sansom ទៅកាន់ ការជូនដំណឹង ហើយចុច ភ្ជាប់ Telegram។");

            return;
        }

        $command = strtolower((string) preg_replace('/@\S+$/', '', strtok($text, " \n") ?: ''));
        try {
            $reply = match ($command) {
                '/start', '/help' => $this->expenses->help($this->expenses->speaksKhmer($preferences->user, $text)),
                '/undo' => $this->expenses->undo($preferences),
                default => str_starts_with($command, '/')
                    ? $this->expenses->help($this->expenses->speaksKhmer($preferences->user, $text))
                    : $this->expenses->record($preferences, $text),
            };
        } catch (\Throwable $exception) {
            report($exception);
            $reply = $this->expenses->speaksKhmer($preferences->user, $text)
                ? '😵 មានបញ្ហាបន្តិច។ សូមព្យាយាមម្តងទៀត។'
                : '😵 Something went wrong. Please try again.';
        }

        $this->sendMessage($chatId, $reply);
    }

    /** @param  array<string, mixed>  $from  Who sent the message, as Telegram describes them. */
    public function handleStartMessage(string $text, string $chatId, array $from = []): bool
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

        $username = is_string($from['username'] ?? null) ? mb_substr($from['username'], 0, 64) : null;
        $name = trim(implode(' ', array_filter([
            is_string($from['first_name'] ?? null) ? $from['first_name'] : null,
            is_string($from['last_name'] ?? null) ? $from['last_name'] : null,
        ])));
        $preferences->update([
            'telegram_chat_id' => $chatId,
            'telegram_enabled' => true,
            'telegram_link_token' => null,
            'telegram_link_expires_at' => null,
            'telegram_username' => $username,
            'telegram_name' => $name !== '' ? mb_substr($name, 0, 128) : null,
            'telegram_last_transaction_ids' => null,
        ]);

        // Told on the website too, so a link that someone else opened does not go unnoticed.
        $account = $preferences->telegramAccountLabel() ?? 'a Telegram account';
        Notification::query()->create([
            'user_id' => $preferences->user_id,
            'type' => 'security',
            'title' => 'Telegram connected',
            'message' => "Your Sansom alerts now go to {$account} on Telegram. If this was not you, disconnect it in Notifications.",
            'data' => ['telegram_account' => $account],
        ]);

        $this->sendMessage($chatId, "✅ Sansom notifications are now connected to this Telegram chat.\n\n🟢 Money in\n🔴 Money out\n🔵 Transfer\n\n📝 You can also record spending here: send “coffee 2.5” or “កាហ្វេ 2.5”. Send /help for more.");

        return true;
    }

    public function sendNotification(Notification $notification): bool
    {
        $preferences = NotificationPreference::query()
            ->where('user_id', $notification->user_id)
            ->where('telegram_enabled', true)
            ->whereNotNull('telegram_chat_id')
            ->first();
        // A chat linked before only private chats were allowed may be a group, where others would read it.
        if (! $preferences || ! $preferences->hasPrivateTelegramChat()) {
            return false;
        }

        $sent = $this->sendMessage(
            $preferences->telegram_chat_id,
            $this->formatter->format($notification),
            'HTML',
        );

        // The AI recommendations can also be heard, in Khmer, right after the text.
        $speech = $notification->data['voice_km'] ?? null;
        if ($sent && is_string($speech) && trim($speech) !== '') {
            $audio = $this->speech->synthesize($speech);
            if ($audio !== null) {
                $this->sendVoice($preferences->telegram_chat_id, $audio);
            }
        }

        return $sent;
    }

    /** @param  string  $audio  Ogg Opus, so Telegram shows it as a voice message. */
    public function sendVoice(string $chatId, string $audio): bool
    {
        $token = config('services.telegram.bot_token');
        if (! is_string($token) || $token === '') {
            return false;
        }

        try {
            $response = Http::timeout(15)
                ->attach('voice', $audio, 'sansom.ogg', ['Content-Type' => 'audio/ogg'])
                ->post("https://api.telegram.org/bot{$token}/sendVoice", ['chat_id' => $chatId]);

            if (! $response->successful() || ! $response->json('ok')) {
                Log::warning('Telegram voice delivery failed.', ['status' => $response->status()]);

                return false;
            }

            return true;
        } catch (\Throwable $exception) {
            Log::warning('Telegram voice delivery failed.', ['exception' => $exception::class]);

            return false;
        }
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
