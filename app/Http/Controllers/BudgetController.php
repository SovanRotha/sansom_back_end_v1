<?php

namespace App\Http\Controllers;

use App\Models\Budget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BudgetController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Budget::query()->with(['currency', 'categories.category'])->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'name' => ['required', 'string', 'max:100'],
            'period_type' => ['required', 'string', 'max:20'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'total_amount' => ['required', 'numeric'],
            'currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $budget = Budget::query()->create($validated);

        return response()->json(['data' => $budget->load(['currency', 'categories.category'])], 201);
    }

    public function show(Budget $budget): JsonResponse
    {
        return response()->json(['data' => $budget->load(['currency', 'categories.category'])]);
    }

    public function update(Request $request, Budget $budget): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['sometimes', 'required', 'integer', 'exists:users,id'],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'period_type' => ['sometimes', 'required', 'string', 'max:20'],
            'start_date' => ['sometimes', 'required', 'date'],
            'end_date' => ['sometimes', 'required', 'date', 'after_or_equal:start_date'],
            'total_amount' => ['sometimes', 'required', 'numeric'],
            'currency_id' => ['sometimes', 'required', 'integer', 'exists:currencies,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $budget->update($validated);

        return response()->json(['data' => $budget->refresh()->load(['currency', 'categories.category'])]);
    }

    public function destroy(Budget $budget): JsonResponse
    {
        $budget->delete();

        return response()->json(status: 204);
    }
}
