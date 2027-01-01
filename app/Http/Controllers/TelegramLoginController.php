<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\AppControls;
use App\Services\TelegramBot;
use App\Services\TelegramLogin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * "Sign in with Telegram" on the website. The person confirms in the bot chat; signing in
 * connects that chat to the account, so alerts and recording in Telegram work straight away.
 */
class TelegramLoginController extends Controller
{
    public function __construct(private readonly TelegramLogin $login) {}

    public function start(Request $request): JsonResponse
    {
        $botUsername = (string) config('services.telegram.bot_username');
        abort_if($botUsername === '' || (string) config('services.telegram.bot_token') === '', 503, 'Sign in with Telegram isn’t available right now.');

        return response()->json(['data' => $this->login->start($request, $botUsername)]);
    }

    /** The website asks every few seconds until the person has answered in Telegram. */
    public function check(Request $request, ActivityLogger $activity): JsonResponse
    {
        $validated = $request->validate([
            'key' => ['required', 'string', 'max:64'],
            'secret' => ['required', 'string', 'max:128'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $result = $this->login->check($validated['key'], $validated['secret']);
        if ($result['status'] !== 'signed_in') {
            return response()->json(['data' => $result]);
        }

        $user = $result['user'];
        if ($user->isBlocked()) {
            $activity->log($request, 'login_blocked', $user, ['method' => 'telegram', 'status' => 422]);
            throw ValidationException::withMessages(['telegram' => ['This account is blocked. Contact Sansom support.']]);
        }
        $this->connect($user, $result['chat_id'], $result['from']);
        $activity->signedIn($request, $user);

        return $this->signedIn($user, $request->boolean('remember', true));
    }

    /**
     * Telegram confirmed but has no account yet: a new email creates one, and an email that
     * already has an account links to it once its password is given.
     */
    public function finish(Request $request, ActivityLogger $activity, AppControls $controls, TelegramBot $bot): JsonResponse
    {
        $validated = $request->validate([
            'key' => ['required', 'string', 'max:64'],
            'secret' => ['required', 'string', 'max:128'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $telegram = $this->login->confirmedWithoutAccount($validated['key'], $validated['secret']);
        if ($telegram === null) {
            throw ValidationException::withMessages(['telegram' => ['This Telegram sign-in has expired. Please start again.']]);
        }

        $user = User::query()->whereRaw('lower(email) = ?', [mb_strtolower($validated['email'])])->first();
        $created = false;
        if ($user !== null) {
            if (blank($validated['password'] ?? null)) {
                // Not an error yet: the website now asks for this account's password.
                return response()->json(['data' => ['status' => 'needs_password']]);
            }
            if (! Hash::check($validated['password'], $user->password)) {
                $activity->log($request, 'login_failed', $user, ['method' => 'telegram', 'status' => 422]);
                throw ValidationException::withMessages(['password' => ['That password isn’t right for this account.']]);
            }
            if ($user->isBlocked()) {
                $activity->log($request, 'login_blocked', $user, ['method' => 'telegram', 'status' => 422]);
                throw ValidationException::withMessages(['email' => ['This account is blocked. Contact Sansom support.']]);
            }
        } else {
            abort_unless($controls->isOn('registration_enabled'), 403, 'New accounts can’t be created right now. Please try again later.');
            $user = DB::transaction(function () use ($validated): User {
                // A password nobody knows: the person can set one later with "Forgot password".
                $user = User::query()->create([
                    'name' => trim($validated['name']),
                    'email' => $validated['email'],
                    'password' => Str::password(32),
                ]);
                Currency::giveStartersTo($user);

                return $user;
            });
            $created = true;
        }

        $this->login->forget($validated['key']);
        $this->connect($user, $telegram['chat_id'], $telegram['from']);
        rescue(fn () => $bot->sendMessage($telegram['chat_id'], TelegramBot::CONNECTED_MESSAGE));
        $created
            ? $activity->log($request, 'register', $user, ['method' => 'telegram', 'status' => 201])
            : $activity->signedIn($request, $user);

        return $this->signedIn($user, $request->boolean('remember', true), $created ? 201 : 200);
    }

    /**
     * @param  array<string, mixed>  $from
     */
    private function connect(User $user, string $chatId, array $from): void
    {
        NotificationPreference::query()->firstOrCreate(['user_id' => $user->id])->connectTelegram($chatId, $from);
    }

    private function signedIn(User $user, bool $remember, int $status = 200): JsonResponse
    {
        return response()->json([
            'data' => [
                'status' => 'signed_in',
                'user' => $user->load(['profile', 'settings']),
                'token' => AuthController::issueToken($user, $remember),
                'token_type' => 'Bearer',
            ],
        ], $status);
    }
}
