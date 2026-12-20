<?php

namespace App\Http\Controllers;

use App\Models\Goal;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GoalController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Goal::query()->with(['currency', 'contributions', 'account'])->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'name' => ['required', 'string', 'max:100'],
            'target_amount' => ['required', 'numeric'],
            'currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'current_amount' => ['sometimes', 'numeric'],
            'target_date' => ['nullable', 'date'],
            'status' => ['required', 'string', 'max:20'],
            'description' => ['nullable', 'string'],
            'icon' => ['nullable', 'string', 'max:50'],
            'color' => ['nullable', 'string', 'max:7'],
            'account_id' => ['nullable', 'integer', 'exists:financial_accounts,id'],
        ]);

        $goal = Goal::query()->create($validated);

        return response()->json(['data' => $goal->load(['currency', 'contributions', 'account'])], 201);
    }

    public function show(Goal $goal): JsonResponse
    {
        return response()->json(['data' => $goal->load(['currency', 'contributions', 'account'])]);
    }

    public function update(Request $request, Goal $goal, NotificationService $notifications): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['sometimes', 'required', 'integer', 'exists:users,id'],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'target_amount' => ['sometimes', 'required', 'numeric'],
            'currency_id' => ['sometimes', 'required', 'integer', 'exists:currencies,id'],
            'current_amount' => ['sometimes', 'numeric'],
            'target_date' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'required', 'string', 'max:20'],
            'description' => ['sometimes', 'nullable', 'string'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:50'],
            'color' => ['sometimes', 'nullable', 'string', 'max:7'],
            'account_id' => ['sometimes', 'nullable', 'integer', 'exists:financial_accounts,id'],
        ]);

        $goal->update($validated);
        if ((float) $goal->current_amount >= (float) $goal->target_amount || strtolower($goal->status) === 'completed') {
            $notifications->send(
                (int) $request->user()->id,
                'savings_goal',
                'Savings goal reached',
                'Congratulations! You reached your “'.$goal->name.'” savings goal.',
                ['goal_id' => $goal->id],
                null,
                'goal:'.$goal->id.':reached',
            );
        }

        return response()->json(['data' => $goal->refresh()->load(['currency', 'contributions', 'account'])]);
    }

    public function destroy(Goal $goal): JsonResponse
    {
        $goal->delete();

        return response()->json(status: 204);
    }
}
