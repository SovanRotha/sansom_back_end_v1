<?php

namespace App\Providers;

use App\Models\User;
use App\Services\ActivityLogger;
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
    }
}
