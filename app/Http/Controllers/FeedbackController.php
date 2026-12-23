<?php

namespace App\Http\Controllers;

use App\Models\UserFeedback;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FeedbackController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => UserFeedback::query()->latest('created_at')->latest('id')->limit(50)->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in(UserFeedback::TYPES)],
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
        ]);

        $feedback = UserFeedback::query()->create($validated);

        return response()->json(['data' => $feedback->refresh()], 201);
    }
}
