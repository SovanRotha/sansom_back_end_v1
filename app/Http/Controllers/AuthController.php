<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\AppControls;
use App\Services\GoogleIdTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** How long a sign-in lasts when "Remember me" is not ticked. */
    private const SHORT_SIGN_IN_HOURS = 12;

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $request->user()->load(['profile', 'settings']),
        ]);
    }

    public function register(Request $request, ActivityLogger $activity): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = User::query()->create($validated);
        Currency::giveStartersTo($user);
        $token = $user->createToken('api-token')->plainTextToken;
        $activity->log($request, 'register', $user, ['status' => 201]);

        return response()->json([
            'data' => [
                'user' => $user->load(['profile', 'settings']),
                'token' => $token,
                'token_type' => 'Bearer',
            ],
        ], 201);
    }

    public function login(Request $request, ActivityLogger $activity): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $user = User::query()->where('email', $validated['email'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            $activity->log($request, 'login_failed', $user, ['email' => mb_substr($validated['email'], 0, 255), 'status' => 422]);
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }
        if ($user->isBlocked()) {
            $activity->log($request, 'login_blocked', $user, ['status' => 422]);
            throw ValidationException::withMessages([
                'email' => ['This account is blocked. Contact Sansom support.'],
            ]);
        }

        $token = self::issueToken($user, $request->boolean('remember', true));
        $activity->signedIn($request, $user);

        return response()->json([
            'data' => [
                'user' => $user->load(['profile', 'settings']),
                'token' => $token,
                'token_type' => 'Bearer',
            ],
        ]);
    }

    /**
     * "Sign in with Google" from the website: signs in the person whose Google account it is.
     * A first visit creates the account; an account that already uses that email is linked to Google.
     */
    public function google(Request $request, ActivityLogger $activity, GoogleIdTokens $google, AppControls $controls): JsonResponse
    {
        $validated = $request->validate([
            'credential' => ['required', 'string', 'max:4096'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        abort_unless($google->isConfigured(), 503, 'Sign in with Google isn’t set up yet.');

        $account = $google->verify($validated['credential']);
        if ($account === null) {
            $activity->log($request, 'login_failed', null, ['method' => 'google', 'status' => 422]);
            throw ValidationException::withMessages([
                'credential' => ['Google couldn’t confirm your account. Please try again.'],
            ]);
        }

        $user = User::query()->where('google_id', $account['id'])->first()
            ?? User::query()->whereRaw('lower(email) = ?', [$account['email']])->first();
        $created = false;

        if ($user === null) {
            abort_unless($controls->isOn('registration_enabled'), 403, 'New accounts can’t be created right now. Please try again later.');

            // A password nobody knows: the person can set one later with "Forgot password".
            $user = User::query()->create([
                'name' => $account['name'],
                'email' => $account['email'],
                'password' => Str::password(32),
            ]);
            Currency::giveStartersTo($user);
            $created = true;
        }

        // The account already belongs to a different Google account: never swap it over.
        if ($user->google_id !== null && $user->google_id !== $account['id']) {
            $activity->log($request, 'login_failed', $user, ['method' => 'google', 'status' => 422]);
            throw ValidationException::withMessages([
                'credential' => ['This email is linked to another Google account. Sign in with your password instead.'],
            ]);
        }

        if ($user->isBlocked()) {
            $activity->log($request, 'login_blocked', $user, ['method' => 'google', 'status' => 422]);
            throw ValidationException::withMessages([
                'credential' => ['This account is blocked. Contact Sansom support.'],
            ]);
        }

        // Google has checked the email, so the account is linked and its email counts as confirmed.
        $user->forceFill([
            'google_id' => $account['id'],
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();

        $token = self::issueToken($user, $request->boolean('remember', true));
        $created
            ? $activity->log($request, 'register', $user, ['method' => 'google', 'status' => 201])
            : $activity->signedIn($request, $user);

        return response()->json([
            'data' => [
                'user' => $user->load(['profile', 'settings']),
                'token' => $token,
                'token_type' => 'Bearer',
            ],
        ], $created ? 201 : 200);
    }

    public function logout(Request $request, ActivityLogger $activity): JsonResponse
    {
        $activity->log($request, 'logout', $request->user(), ['status' => 200]);
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }

    /** Without "Remember me" a sign-in ends after a few hours. Apps that do not send the choice stay signed in. */
    public static function issueToken(User $user, bool $remember): string
    {
        $expiresAt = $remember ? null : now()->addHours(self::SHORT_SIGN_IN_HOURS);

        return $user->createToken('api-token', ['*'], $expiresAt)->plainTextToken;
    }
}
