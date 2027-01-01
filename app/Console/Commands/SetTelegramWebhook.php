<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class SetTelegramWebhook extends Command
{
    protected $signature = 'telegram:set-webhook {url? : Public HTTPS URL for the Telegram webhook}';

    protected $description = 'Register the Sansom Telegram bot webhook.';

    public function handle(): int
    {
        $token = config('services.telegram.bot_token');
        $secret = config('services.telegram.webhook_secret');
        $url = $this->argument('url') ?: rtrim((string) config('app.url'), '/').'/api/telegram/webhook';
        if (! is_string($token) || $token === '' || ! is_string($secret) || $secret === '') {
            $this->error('Set TELEGRAM_BOT_TOKEN and TELEGRAM_WEBHOOK_SECRET before registering the webhook.');

            return self::FAILURE;
        }
        if (! str_starts_with($url, 'https://')) {
            $this->error('Telegram requires a public HTTPS webhook URL.');

            return self::FAILURE;
        }

        $response = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/setWebhook", [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'callback_query'],
        ]);
        if (! $response->successful() || ! $response->json('ok')) {
            $this->error('Telegram rejected the webhook configuration. Check the bot token and public URL.');

            return self::FAILURE;
        }

        // The menu of commands people see in the chat; the webhook works without it.
        Http::timeout(10)->post("https://api.telegram.org/bot{$token}/setMyCommands", [
            'commands' => [
                ['command' => 'help', 'description' => 'How to record spending'],
                ['command' => 'undo', 'description' => 'Remove what was just recorded'],
            ],
        ]);

        $this->info('Telegram webhook registered.');

        return self::SUCCESS;
    }
}
