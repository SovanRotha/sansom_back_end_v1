<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\TelegramBot;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/**
 * "Forgot password": sends a link that opens the website's new-password form, then sets the new password.
 */
class PasswordResetController extends Controller
{
    /** The same answer whether or not the email has an account, so nobody can find out who uses Sansom. */
    private const LINK_SENT = 'If an account uses that email, we sent a link to reset the password.';

    public function sendLink(Request $request, ActivityLogger $activity, TelegramBot $telegram): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        Password::broker()->sendResetLink(['email' => $validated['email']], function (User $user, string $token) use ($request, $activity, $telegram): string {
            if ($user->isBlocked()) {
                // The broker has already saved a token; a blocked account must not keep one.
                Password::broker()->deleteToken($user);

                return Password::INVALID_USER;
            }

            // A mail server that is down or not set up must not stop the Telegram copy.
            rescue(fn () => $user->notify(new ResetPassword($token)));
            $this->sendToTelegram($user, $token, $telegram);
            $activity->log($request, 'password_reset_requested', $user, ['status' => 200]);

            return Password::RESET_LINK_SENT;
        });

        return response()->json(['message' => self::LINK_SENT]);
    }

    /** Sets the new password, signs out every device, and signs this one in. */
    public function reset(Request $request, ActivityLogger $activity): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $resetUser = null;
        $status = Password::broker()->reset($validated, function (User $user, string $password) use (&$resetUser): void {
            $user->forceFill(['password' => $password])->save();
            $user->tokens()->delete();
            event(new PasswordReset($user));
            $resetUser = $user;
        });

        if ($status !== Password::PASSWORD_RESET || ! $resetUser instanceof User) {
            throw ValidationException::withMessages([
                'email' => [$status === Password::RESET_THROTTLED
                    ? 'Please wait a minute before trying again.'
                    : 'This reset link is wrong or has expired. Ask for a new one.'],
            ]);
        }

        $activity->log($request, 'password_reset', $resetUser, ['status' => 200]);

        if ($resetUser->isBlocked()) {
            throw ValidationException::withMessages([
                'email' => ['This account is blocked. Contact Sansom support.'],
            ]);
        }

        return response()->json([
            'data' => [
                'user' => $resetUser->load(['profile', 'settings']),
                'token' => $resetUser->createToken('api-token')->plainTextToken,
                'token_type' => 'Bearer',
            ],
        ]);
    }

    /** People who linked Telegram also get the link there, so a reset works even when email is slow or not set up. */
    private function sendToTelegram(User $user, string $token, TelegramBot $telegram): void
    {
        $preference = $user->notificationPreference;
        if (! $preference?->hasPrivateTelegramChat()) {
            return;
        }

        $khmer = $user->settings?->language === 'km';
        $minutes = config('auth.passwords.users.expire');
        $message = $khmer
            ? "🔑 <b>ប្ដូរពាក្យសម្ងាត់ សន្សំ</b>\n\nមាននរណាម្នាក់បានសុំប្ដូរពាក្យសម្ងាត់សម្រាប់គណនីរបស់អ្នក។ ចុចប៊ូតុងខាងក្រោម ដើម្បីដាក់ពាក្យសម្ងាត់ថ្មី។ តំណនេះផុតកំណត់ក្នុងរយៈពេល {$minutes} នាទី។\n\nបើអ្នកមិនបានសុំទេ មិនចាំបាច់ធ្វើអ្វីទេ។"
            : "🔑 <b>Reset your Sansom password</b>\n\nSomeone asked to reset the password for your account. Tap the button below to choose a new one. The link works for {$minutes} minutes.\n\nIf it wasn’t you, you can ignore this message.";

        rescue(fn () => $telegram->sendMessage(
            (string) $preference->telegram_chat_id,
            $message,
            'HTML',
            [[['text' => $khmer ? 'ដាក់ពាក្យសម្ងាត់ថ្មី' : 'Choose a new password', 'url' => self::resetUrl($user, $token)]]],
        ));
    }

    /** The website page where the new password is typed. */
    public static function resetUrl(User $user, string $token): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/?'.http_build_query([
            'reset' => $token,
            'email' => $user->getEmailForPasswordReset(),
        ]);
    }
}
