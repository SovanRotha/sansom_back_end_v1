<?php

namespace App\Http\Controllers;

use App\Models\UserProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;

class UserProfileController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => UserProfile::query()->with('user')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', Rule::in([$request->user()->id]), 'unique:user_profiles,user_id'],
            'phone_number' => ['nullable', 'string', 'max:30'],
            'date_of_birth' => ['nullable', 'date', 'before_or_equal:today'],
            'gender' => ['nullable', 'string', 'max:30'],
        ]);

        $profile = UserProfile::query()->create($validated);

        return response()->json([
            'data' => $profile->load('user'),
        ], 201);
    }

    public function show(UserProfile $userProfile): JsonResponse
    {
        return response()->json([
            'data' => $userProfile->load('user'),
        ]);
    }

    public function update(Request $request, UserProfile $userProfile): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::in([$request->user()->id]),
                Rule::unique('user_profiles', 'user_id')->ignore($userProfile),
            ],
            'phone_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            'date_of_birth' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
            'gender' => ['sometimes', 'nullable', 'string', 'max:30'],
        ]);

        $userProfile->update($validated);

        return response()->json([
            'data' => $userProfile->refresh()->load('user'),
        ]);
    }

    public function uploadAvatar(Request $request, UserProfile $userProfile): JsonResponse
    {
        $validated = $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $path = $validated['avatar']->storePublicly('user-avatars', 'public');
        if (! $path) {
            throw new RuntimeException('Unable to store the profile image.');
        }

        $previousAvatar = $userProfile->avatar;
        $userProfile->update(['avatar' => $path]);
        $this->deleteStoredAvatar($previousAvatar);

        return response()->json([
            'data' => $userProfile->refresh()->load('user'),
        ]);
    }

    public function removeAvatar(UserProfile $userProfile): JsonResponse
    {
        $previousAvatar = $userProfile->avatar;
        $userProfile->update(['avatar' => null]);
        $this->deleteStoredAvatar($previousAvatar);

        return response()->json([
            'data' => $userProfile->refresh()->load('user'),
        ]);
    }

    public function destroy(UserProfile $userProfile): JsonResponse
    {
        $this->deleteStoredAvatar($userProfile->avatar);
        $userProfile->delete();

        return response()->json(status: 204);
    }

    private function deleteStoredAvatar(?string $path): void
    {
        if ($path && str_starts_with($path, 'user-avatars/')) {
            Storage::disk('public')->delete($path);
        }
    }
}
