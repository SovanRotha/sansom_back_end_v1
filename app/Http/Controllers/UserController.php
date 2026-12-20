<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function show(Request $request, User $user): JsonResponse
    {
        abort_unless($user->is($request->user()), 404);

        return response()->json([
            'data' => $user->load('profile'),
        ]);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        abort_unless($user->is($request->user()), 404);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user),
            ],
            'password' => ['sometimes', 'required', 'string', 'min:8'],
        ]);

        $user->update($validated);

        return response()->json([
            'data' => $user->refresh()->load('profile'),
        ]);
    }
}
