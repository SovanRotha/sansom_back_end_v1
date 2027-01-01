<?php

namespace App\Providers;

use App\Http\Controllers\PasswordResetController;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('login', fn (Request $request): Limit => Limit::perMinute(10)
            ->by($request->ip())
            ->response(function (Request $request, array $headers): JsonResponse {
                $email = $request->input('email');
                $email = is_string($email) ? mb_substr($email, 0, 255) : null;

                app(ActivityLogger::class)->log(
                    $request,
                    'login_throttled',
                    $email === null ? null : User::query()->where('email', $email)->first(),
                    ['email' => $email, 'status' => 429],
                );

                return response()->json(['message' => 'Too many sign-in attempts. Wait a minute and try again.'], 429, $headers);
            }));

        // Asking for reset links: a few a minute from one place, so nobody can flood an inbox or guess tokens.
        RateLimiter::for('password-reset', fn (Request $request): Limit => Limit::perMinute(5)
            ->by($request->ip())
            ->response(fn (Request $request, array $headers): JsonResponse => response()->json(
                ['message' => 'Too many tries. Wait a minute and try again.'], 429, $headers,
            )));

        // The website asks every two seconds while someone answers in Telegram.
        RateLimiter::for('telegram-login-check', fn (Request $request): Limit => Limit::perMinute(90)->by($request->ip()));

        // The reset email opens the website's new-password form, not a page on the API.
        ResetPassword::createUrlUsing(fn (User $user, string $token): string => PasswordResetController::resetUrl($user, $token));
    }
}
