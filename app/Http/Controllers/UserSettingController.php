<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use App\Models\UserSetting;
use App\Rules\Own;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserSettingController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => UserSetting::query()->with(['user', 'defaultCurrency'])->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', Rule::in([$request->user()->id]), 'unique:user_settings,user_id'],
            'language' => ['sometimes', 'string', 'max:10'],
            'default_currency_id' => ['required', 'integer', new Own(Currency::class)],
            'theme' => ['sometimes', 'string', 'max:20'],
            'timezone' => ['sometimes', 'string', 'max:50'],
        ]);

        $settings = UserSetting::query()->create($validated);

        return response()->json([
            'data' => $settings->refresh()->load(['user', 'defaultCurrency']),
        ], 201);
    }

    public function show(UserSetting $userSetting): JsonResponse
    {
        return response()->json([
            'data' => $userSetting->load(['user', 'defaultCurrency']),
        ]);
    }

    public function update(Request $request, UserSetting $userSetting): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::in([$request->user()->id]),
                Rule::unique('user_settings', 'user_id')->ignore($userSetting),
            ],
            'language' => ['sometimes', 'string', 'max:10'],
            'default_currency_id' => ['sometimes', 'required', 'integer', new Own(Currency::class)],
            'theme' => ['sometimes', 'string', 'max:20'],
            'timezone' => ['sometimes', 'string', 'max:50'],
        ]);

        $userSetting->update($validated);

        return response()->json([
            'data' => $userSetting->refresh()->load(['user', 'defaultCurrency']),
        ]);
    }

    public function destroy(UserSetting $userSetting): JsonResponse
    {
        $userSetting->delete();

        return response()->json(status: 204);
    }
}
