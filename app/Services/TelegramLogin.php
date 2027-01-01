<?php

namespace App\Services;

use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * "Sign in with Telegram": the website asks for a sign-in, the person confirms it in the bot chat,
 * and the website that asked (and only that one) is signed in. The chat is connected to the account
 * on the way, so the bot works straight after.
 *
 * A request lives in the cache, never in the database:
 * pending → confirmed (with the account, or none yet) or denied; once signed in it stays a short while.
 */
class TelegramLogin
{
    /** How long the website waits for a tap in Telegram. */
    public const WAIT_SECONDS = 300;

    /** After the tap, time to type a name and email for a new account. */
    private const FINISH_SECONDS = 600;

    /**
     * After signing in, how long the same browser may ask again. A phone can pause or reload the page
     * while the answer is on its way; without this the sign-in would be used up and lost.
     */
    private const ASK_AGAIN_SECONDS = 120;

    /** The start parameter: https://t.me/bot?start=login_… */
    public const START_PREFIX = 'login_';

    /**
     * Begins a sign-in for the browser that asks. Only the secret, which only that browser has,
     * can collect the result; the code lets the person check the chat is about their own screen.
     *
     * @return array{key: string, secret: string, code: string, url: string, expires_in: int}
     */
    public function start(Request $request, string $botUsername): array
    {
        $key = Str::random(32);
        $secret = Str::random(48);
        $code = (string) random_int(1000, 9999);

        Cache::put($this->cacheKey($key), [
            'secret' => hash('sha256', $secret),
            'code' => $code,
            'device' => self::deviceName((string) $request->userAgent()),
            'status' => 'pending',
            'chat_id' => null,
        ], self::WAIT_SECONDS);

        return [
            'key' => $key,
            'secret' => $secret,
            'code' => $code,
            'url' => 'https://t.me/'.ltrim($botUsername, '@').'?start='.self::START_PREFIX.$key,
            'expires_in' => self::WAIT_SECONDS,
        ];
    }

    /**
     * Someone opened the link in Telegram: asks them, in their private chat, whether it is them.
     *
     * @param  array<string, mixed>  $from
     * @return array{text: string, buttons: list<list<array{text: string, callback_data: string}>>|null}
     */
    public function askInChat(string $key, string $chatId, array $from): array
    {
        $login = $this->find($key);
        $khmer = ($from['language_code'] ?? null) === 'km';
        if ($login === null || $login['status'] !== 'pending' || ($login['chat_id'] !== null && $login['chat_id'] !== $chatId)) {
            return ['text' => $khmer
                ? '⌛ តំណចូលនេះផុតកំណត់ ឬបានប្រើរួចហើយ។ សូមត្រឡប់ទៅគេហទំព័រ ហើយចុច ចូលជាមួយ Telegram ម្ដងទៀត។'
                : '⌛ This sign-in link has expired or was already used. Go back to the website and tap Sign in with Telegram again.', 'buttons' => null];
        }

        // The first chat to open the link is the only one that can answer it.
        $login['chat_id'] = $chatId;
        $this->save($key, $login, self::WAIT_SECONDS);

        $user = $this->accountFor($chatId);
        $khmer = $user?->settings?->language === 'km' || ($user === null && $khmer);
        $who = $user === null
            ? ($khmer ? "ឆាត Telegram នេះមិនទាន់មានគណនី សន្សំ នៅឡើយទេ។ បន្ទាប់ពីចុច បាទ/ចាស អ្នកអាចបង្កើតគណនី ឬភ្ជាប់គណនីដែលមានស្រាប់ នៅលើគេហទំព័រ។\n\n" : "This Telegram has no Sansom account yet. After you tap Yes, you can create one or link the account you have, on the website.\n\n")
            : ($khmer ? 'គណនី៖ <b>'.e($user->name)."</b>\n\n" : 'Account: <b>'.e($user->name)."</b>\n\n");
        $device = e($login['device']);

        return [
            'text' => $khmer
                ? "🔐 <b>ចូល សន្សំ?</b>\n\nមាននរណាម្នាក់កំពុងចូលនៅលើ {$device}។\nលេខកូដនៅលើគេហទំព័រ៖ <b>{$login['code']}</b>\n\n{$who}ចុច បាទ/ចាស តែពេលអ្នកកំពុងចូលខ្លួនឯងឥឡូវនេះ ហើយលេខកូដដូចគ្នាប៉ុណ្ណោះ។"
                : "🔐 <b>Sign in to Sansom?</b>\n\nSomeone is signing in on {$device}.\nCode on the website: <b>{$login['code']}</b>\n\n{$who}Only tap Yes if you are signing in yourself right now and the code matches.",
            'buttons' => [[
                ['text' => $khmer ? '✅ បាទ/ចាស គឺខ្ញុំ' : '✅ Yes, it’s me', 'callback_data' => "tl:{$key}:y"],
                ['text' => $khmer ? '❌ ទេ' : '❌ No', 'callback_data' => "tl:{$key}:n"],
            ]],
        ];
    }

    /**
     * A tap on Yes or No under the question.
     *
     * @param  array<string, mixed>  $from
     * @return array{answer: string, reply: string|null}
     */
    public function answerInChat(string $data, string $chatId, array $from): array
    {
        if (! preg_match('/^tl:([A-Za-z0-9]{32}):([yn])$/', $data, $matches)) {
            return ['answer' => '', 'reply' => null];
        }
        [, $key, $choice] = $matches;
        $login = $this->find($key);
        $khmer = ($from['language_code'] ?? null) === 'km';
        if ($login === null || $login['status'] !== 'pending' || $login['chat_id'] !== $chatId) {
            return ['answer' => $khmer ? 'តំណនេះផុតកំណត់ហើយ។' : 'This sign-in has expired.', 'reply' => null];
        }

        if ($choice === 'n') {
            $this->save($key, [...$login, 'status' => 'denied'], 60);

            return [
                'answer' => $khmer ? 'មិនបានចូលទេ។' : 'Nobody was signed in.',
                'reply' => $khmer ? '🛑 មិនបានចូលទេ។ បើអ្នកមិនបានសុំទេ អាចមិនអើពើសារនេះបាន។' : '🛑 OK, nobody was signed in. If you didn’t ask for this, you can ignore it.',
            ];
        }

        $user = $this->accountFor($chatId);
        $this->save($key, [
            ...$login,
            'status' => 'confirmed',
            'user_id' => $user?->id,
            'from' => array_intersect_key($from, array_flip(['id', 'username', 'first_name', 'last_name', 'language_code'])),
        ], self::FINISH_SECONDS);

        return [
            'answer' => $khmer ? 'បានបញ្ជាក់។' : 'Confirmed.',
            'reply' => $user === null
                ? ($khmer ? '✅ បានបញ្ជាក់។ សូមត្រឡប់ទៅគេហទំព័រ ដើម្បីបញ្ចប់ការបង្កើតគណនី។' : '✅ Confirmed. Go back to the website to finish setting up your account.')
                : ($khmer ? '✅ អ្នកបានចូលនៅលើគេហទំព័រហើយ។ ការជូនដំណឹង សន្សំ នឹងមកកាន់ឆាតនេះ។' : '✅ You’re signed in on the website. Sansom alerts come to this chat.'),
        ];
    }

    /**
     * What the website learns when it checks, given its secret: still waiting, refused, or done.
     *
     * @return array{status: 'pending'|'denied'|'expired'}|array{status: 'signed_in', user: User, chat_id: string, from: array<string, mixed>}|array{status: 'needs_account', name: string}
     */
    public function check(string $key, string $secret): array
    {
        $login = $this->findFor($key, $secret);
        if ($login === null) {
            return ['status' => 'expired'];
        }
        if ($login['status'] === 'pending') {
            return ['status' => 'pending'];
        }
        if ($login['status'] === 'denied') {
            $this->forget($key);

            return ['status' => 'denied'];
        }

        $user = $login['user_id'] !== null ? User::query()->find($login['user_id']) : null;
        if ($user === null) {
            return ['status' => 'needs_account', 'name' => self::telegramName($login['from'])];
        }
        if (! isset($login['signed_in_at'])) {
            $this->save($key, [...$login, 'signed_in_at' => now()->getTimestamp()], self::ASK_AGAIN_SECONDS);
        }

        return ['status' => 'signed_in', 'user' => $user, 'chat_id' => $login['chat_id'], 'from' => $login['from']];
    }

    /**
     * A confirmed request whose Telegram has no account yet, ready to be finished with an email.
     *
     * @return array{chat_id: string, from: array<string, mixed>}|null
     */
    public function confirmedWithoutAccount(string $key, string $secret): ?array
    {
        $login = $this->findFor($key, $secret);
        if ($login === null || $login['status'] !== 'confirmed' || $login['user_id'] !== null || $this->accountFor($login['chat_id']) !== null) {
            return null;
        }

        return ['chat_id' => $login['chat_id'], 'from' => $login['from']];
    }

    public function forget(string $key): void
    {
        Cache::forget($this->cacheKey($key));
    }

    /** The account this private chat is already connected to, if any. */
    public function accountFor(string $chatId): ?User
    {
        return NotificationPreference::query()
            ->with('user.settings')
            ->where('telegram_chat_id', $chatId)
            ->first()?->user;
    }

    /** @param  array<string, mixed>  $from */
    public static function telegramName(array $from): string
    {
        $name = trim(implode(' ', array_filter([
            is_string($from['first_name'] ?? null) ? $from['first_name'] : null,
            is_string($from['last_name'] ?? null) ? $from['last_name'] : null,
        ])));

        return mb_substr($name !== '' ? $name : (is_string($from['username'] ?? null) ? $from['username'] : ''), 0, 255);
    }

    /** A short name for the browser, such as “Chrome on macOS”, shown in the Telegram question. */
    public static function deviceName(string $userAgent): string
    {
        $browser = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            str_contains($userAgent, 'OPR/') => 'Opera',
            str_contains($userAgent, 'Firefox/') => 'Firefox',
            str_contains($userAgent, 'Chrome/') || str_contains($userAgent, 'CriOS/') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => 'a browser',
        };
        $system = match (true) {
            str_contains($userAgent, 'iPhone') || str_contains($userAgent, 'iPad') => 'iPhone',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS X') || str_contains($userAgent, 'Macintosh') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => null,
        };

        return $system === null ? $browser : "{$browser} on {$system}";
    }

    /** @return array<string, mixed>|null */
    private function find(string $key): ?array
    {
        if (! preg_match('/^[A-Za-z0-9]{32}$/', $key)) {
            return null;
        }
        $login = Cache::get($this->cacheKey($key));

        return is_array($login) ? $login : null;
    }

    /** @return array<string, mixed>|null */
    private function findFor(string $key, string $secret): ?array
    {
        $login = $this->find($key);

        return $login !== null && hash_equals($login['secret'], hash('sha256', $secret)) ? $login : null;
    }

    /** @param  array<string, mixed>  $login */
    private function save(string $key, array $login, int $seconds): void
    {
        Cache::put($this->cacheKey($key), $login, $seconds);
    }

    private function cacheKey(string $key): string
    {
        return 'telegram-login:'.$key;
    }
}
