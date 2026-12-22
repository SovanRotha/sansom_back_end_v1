<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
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

        $token = $user->createToken('api-token')->plainTextToken;
        $activity->signedIn($request, $user);

        return response()->json([
            'data' => [
                'user' => $user->load(['profile', 'settings']),
                'token' => $token,
                'token_type' => 'Bearer',
            ],
        ]);
    }

    public function logout(Request $request, ActivityLogger $activity): JsonResponse
    {
        $activity->log($request, 'logout', $request->user(), ['status' => 200]);
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }
}
