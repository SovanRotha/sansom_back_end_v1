<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\NotificationPreference;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramBot
{
    /** Sent when a chat is connected, by the link from Notification settings or by signing in with Telegram. */
    public const CONNECTED_MESSAGE = "✅ Sansom notifications are now connected to this Telegram chat.\n\n🟢 Money in\n🔴 Money out\n🔵 Transfer\n\n📝 You can also record spending here: send “coffee 2.5” or “កាហ្វេ 2.5”. Send /help for more.";

    public function __construct(
        private readonly TelegramNotificationFormatter $formatter,
        private readonly TelegramExpenseRecorder $expenses,
        private readonly TelegramRentRecorder $rent,
        private readonly TelegramLogin $login,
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
        $callback = $update['callback_query'] ?? null;
        if (! is_array($message) && ! is_array($callback)) {
            return;
        }
        $updateId = $update['update_id'] ?? null;
        if (is_numeric($updateId) && ! Cache::add('telegram-update:'.$updateId, true, now()->addDay())) {
            return;
        }

        is_array($callback) ? $this->handleCallback($callback) : $this->handleMessage($message);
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

        // "Sign in with Telegram" on the website opens the bot with a login code.
        if (preg_match('/^\/start\s+'.TelegramLogin::START_PREFIX.'([A-Za-z0-9]{32})$/', $text, $login) === 1) {
            $question = $this->login->askInChat($login[1], $chatId, (array) ($message['from'] ?? []));
            $this->sendMessage($chatId, $question['text'], 'HTML', $question['buttons']);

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
        $forwarded = isset($message['forward_origin']) || isset($message['forward_date']);
        $sentAt = data_get($message, 'forward_origin.date') ?? data_get($message, 'forward_date');
        try {
            $reply = match (true) {
                $command === '/undo' => $this->expenses->undo($preferences),
                str_starts_with($command, '/') => $this->help($preferences, $text),
                // Rent first, because "Room 3 paid 50" would otherwise be spending of 50.
                default => $this->rent->handle($preferences, $text, $forwarded, is_numeric($sentAt) ? (int) $sentAt : null)
                    ?? $this->expenses->record($preferences, $text),
            };
        } catch (\Throwable $exception) {
            report($exception);
            $reply = $this->expenses->speaksKhmer($preferences->user, $text)
                ? '😵 មានបញ្ហាបន្តិច។ សូមព្យាយាមម្តងទៀត។'
                : '😵 Something went wrong. Please try again.';
        }

        if (is_string($reply)) {
            $this->sendMessage($chatId, $reply);

            return;
        }
        foreach ($reply as $message) {
            $this->sendReply($chatId, $message);
        }
    }

    /**
     * A tap on a button under one of the bot's messages. Only the linked person's own private chat counts.
     *
     * @param  array<string, mixed>  $callback
     */
    public function handleCallback(array $callback): void
    {
        $callbackId = (string) ($callback['id'] ?? '');
        $data = $callback['data'] ?? null;
        $chatId = data_get($callback, 'message.chat.id');
        if (! is_string($data) || ! is_numeric($chatId) || data_get($callback, 'message.chat.type') !== 'private'
            || (string) data_get($callback, 'from.id') !== (string) $chatId) {
            $this->answerCallback($callbackId);

            return;
        }
        $chatId = (string) $chatId;

        // Yes or No to signing in on the website; the chat may not have an account yet.
        if (str_starts_with($data, 'tl:')) {
            $result = $this->login->answerInChat($data, $chatId, (array) ($callback['from'] ?? []));
            $this->answerCallback($callbackId, $result['answer']);
            $this->removeButtons($chatId, $callback);
            if ($result['reply'] !== null) {
                $this->sendMessage($chatId, $result['reply']);
            }

            return;
        }

        $preferences = NotificationPreference::query()
            ->with('user.settings')
            ->where('telegram_chat_id', $chatId)
            ->where('telegram_enabled', true)
            ->first();
        if ($preferences?->user === null) {
            $this->answerCallback($callbackId, 'This chat is not connected to Sansom.');

            return;
        }

        try {
            $result = $this->rent->handleCallback($preferences, $data);
        } catch (\Throwable $exception) {
            report($exception);
            $result = ['answer' => 'Something went wrong. Please try again.', 'replies' => [], 'done' => false];
        }

        $this->answerCallback($callbackId, $result['answer']);
        if ($result['done']) {
            $this->removeButtons($chatId, $callback);
        }
        foreach ($result['replies'] as $reply) {
            $this->sendReply($chatId, $reply);
        }
    }

    /**
     * So the same button cannot be tapped twice.
     *
     * @param  array<string, mixed>  $callback
     */
    private function removeButtons(string $chatId, array $callback): void
    {
        if (! is_numeric(data_get($callback, 'message.message_id'))) {
            return;
        }
        $this->call('editMessageReplyMarkup', [
            'chat_id' => $chatId,
            'message_id' => (int) data_get($callback, 'message.message_id'),
            'reply_markup' => ['inline_keyboard' => []],
        ]);
    }

    private function help(NotificationPreference $preferences, string $text): string
    {
        $khmer = $this->expenses->speaksKhmer($preferences->user, $text);
        $help = $this->expenses->help($khmer);

        return $this->rent->hasRentals($preferences->user) ? $help."\n\n".$this->rent->help($khmer) : $help;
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

        $preferences->connectTelegram($chatId, $from);

        $this->sendMessage($chatId, self::CONNECTED_MESSAGE);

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

        return $this->sendMessage(
            $preferences->telegram_chat_id,
            $this->formatter->format($notification),
            'HTML',
            $this->formatter->buttons($notification),
        );
    }

    /** Sends a reply: a picture with the text as its caption, or the text alone. */
    public function sendReply(string $chatId, TelegramReply $reply): bool
    {
        if ($reply->photo === null) {
            return $this->sendMessage($chatId, $reply->text, $reply->html ? 'HTML' : null, $reply->buttons);
        }

        $token = config('services.telegram.bot_token');
        if (! is_string($token) || $token === '') {
            return false;
        }
        try {
            $fields = array_filter([
                'chat_id' => $chatId,
                'caption' => $reply->text,
                'parse_mode' => $reply->html ? 'HTML' : null,
                'reply_markup' => $reply->buttons !== null ? json_encode(['inline_keyboard' => $reply->buttons]) : null,
            ], fn ($value): bool => $value !== null);
            $response = Http::timeout(15)->attach('photo', $reply->photo, 'payment-qr.jpg')
                ->post("https://api.telegram.org/bot{$token}/sendPhoto", $fields);
            if ($response->successful() && $response->json('ok')) {
                return true;
            }
            Log::warning('Telegram photo delivery failed.', ['status' => $response->status()]);
        } catch (\Throwable $exception) {
            Log::warning('Telegram photo delivery failed.', ['exception' => $exception::class]);
        }

        // The words matter more than the picture.
        return $this->sendMessage($chatId, $reply->text, $reply->html ? 'HTML' : null, $reply->buttons);
    }

    /** @param  list<list<array{text: string, callback_data: string}>>|null  $buttons */
    public function sendMessage(string $chatId, string $message, ?string $parseMode = null, ?array $buttons = null): bool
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
            if ($buttons !== null) {
                $payload['reply_markup'] = ['inline_keyboard' => $buttons];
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

    /** Stops the spinner on a tapped button, with a short note when there is one. */
    private function answerCallback(string $callbackId, string $text = ''): void
    {
        if ($callbackId !== '') {
            $this->call('answerCallbackQuery', array_filter(['callback_query_id' => $callbackId, 'text' => $text]));
        }
    }

    /** @param  array<string, mixed>  $payload */
    private function call(string $method, array $payload): void
    {
        $token = config('services.telegram.bot_token');
        if (! is_string($token) || $token === '') {
            return;
        }
        try {
            Http::timeout(5)->post("https://api.telegram.org/bot{$token}/{$method}", $payload);
        } catch (\Throwable $exception) {
            Log::warning('Telegram call failed.', ['method' => $method, 'exception' => $exception::class]);
        }
    }
}
