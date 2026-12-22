<?php

namespace App\Console\Commands;

use App\Services\TelegramBot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class PollTelegramUpdates extends Command
{
    protected $signature = 'telegram:poll {--delete-webhook : Remove an existing webhook before polling} {--once : Process one batch of updates and exit}';

    protected $description = 'Listen for Telegram account-linking messages using long polling.';

    public function handle(TelegramBot $telegram): int
    {
        $token = config('services.telegram.bot_token');
        if (! is_string($token) || $token === '') {
            $this->error('Set TELEGRAM_BOT_TOKEN before starting Telegram polling.');

            return self::FAILURE;
        }

        $baseUrl = "https://api.telegram.org/bot{$token}";
        if ($this->option('delete-webhook')) {
            $response = Http::timeout(10)->post($baseUrl.'/deleteWebhook', ['drop_pending_updates' => false]);
            if (! $response->successful() || ! $response->json('ok')) {
                $this->error('Telegram could not remove the webhook.');

                return self::FAILURE;
            }
        }

        $offset = null;
        $this->info('Listening for Telegram account links. Press Ctrl+C to stop.');
        do {
            try {
                $response = Http::timeout(40)->get($baseUrl.'/getUpdates', array_filter([
                    'offset' => $offset,
                    'timeout' => 30,
                    'allowed_updates' => json_encode(['message']),
                ], fn ($value) => $value !== null));
                if (! $response->successful() || ! $response->json('ok')) {
                    $this->error('Telegram polling failed. Check the bot token. If the live server uses this bot, its webhook blocks polling: use a separate bot locally rather than --delete-webhook, which stops the live server from linking accounts.');

                    return self::FAILURE;
                }

                foreach ($response->json('result', []) as $update) {
                    $offset = ((int) ($update['update_id'] ?? 0)) + 1;
                    $message = $update['message'] ?? null;
                    $text = is_array($message) ? ($message['text'] ?? null) : null;
                    $chatId = is_array($message) ? data_get($message, 'chat.id') : null;
                    if (is_string($text) && is_numeric($chatId)) {
                        $telegram->handleStartMessage($text, (string) $chatId);
                    }
                }
            } catch (\Throwable) {
                $this->warn('Telegram connection interrupted; retrying shortly.');
                sleep(2);
            }
        } while (! $this->option('once'));

        return self::SUCCESS;
    }
}
