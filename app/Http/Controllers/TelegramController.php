<?php

namespace App\Http\Controllers;

use App\Models\NotificationPreference;
use App\Services\TelegramBot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TelegramController extends Controller
{
    public function connect(Request $request): JsonResponse
    {
        $username = config('services.telegram.bot_username');
        abort_unless(
            is_string($username) && $username !== ''
                && is_string(config('services.telegram.bot_token')) && config('services.telegram.bot_token') !== ''
                && is_string(config('services.telegram.webhook_secret')) && config('services.telegram.webhook_secret') !== '',
            503,
            'Telegram bot is not configured yet.',
        );

        $preferences = NotificationPreference::query()->firstOrCreate(['user_id' => $request->user()->id]);
        $token = Str::random(40);
        $expiresAt = now()->addMinutes(15);
        $preferences->update([
            'telegram_link_token' => $token,
            'telegram_link_expires_at' => $expiresAt,
        ]);

        return response()->json([
            'data' => [
                'bot_link' => 'https://t.me/'.ltrim($username, '@').'?start='.$token,
                'expires_at' => $expiresAt->toISOString(),
            ],
        ]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $preferences = NotificationPreference::query()->firstOrCreate(['user_id' => $request->user()->id]);
        $preferences->update([
            'telegram_enabled' => false,
            'telegram_chat_id' => null,
            'telegram_link_token' => null,
            'telegram_link_expires_at' => null,
        ]);

        return response()->json(['data' => ['telegram_enabled' => false, 'telegram_linked' => false]]);
    }

    public function webhook(Request $request, TelegramBot $telegram): JsonResponse
    {
        $secret = config('services.telegram.webhook_secret');
        abort_unless(is_string($secret) && $secret !== '', 503);
        abort_unless(hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        $message = $request->input('message');
        $text = is_array($message) ? ($message['text'] ?? null) : null;
        $chatId = is_array($message) ? data_get($message, 'chat.id') : null;
        if (! is_string($text) || ! is_numeric($chatId) || ! preg_match('/^\/start\s+([A-Za-z0-9_-]{20,64})$/', trim($text), $matches)) {
            return response()->json(['ok' => true]);
        }

        $telegram->handleStartMessage($text, (string) $chatId);

        return response()->json(['ok' => true]);
    }
}
