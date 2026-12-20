<?php

namespace App\Http\Controllers;

use App\Models\Budget;
use App\Models\BudgetCategory;
use App\Models\TransactionCategory;
use App\Rules\Own;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BudgetCategoryController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => BudgetCategory::query()->with(['budget', 'category'])->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'budget_id' => ['required', 'integer', new Own(Budget::class)],
            'category_id' => ['required', 'integer', new Own(TransactionCategory::class)],
            'allocated_amount' => ['required', 'numeric'],
            'spent_amount' => ['sometimes', 'numeric'],
        ]);

        $budgetCategory = BudgetCategory::query()->create($validated);

        return response()->json(['data' => $budgetCategory->load(['budget', 'category'])], 201);
    }

    public function show(BudgetCategory $budgetCategory): JsonResponse
    {
        return response()->json(['data' => $budgetCategory->load(['budget', 'category'])]);
    }

    public function update(Request $request, BudgetCategory $budgetCategory): JsonResponse
    {
        $validated = $request->validate([
            'budget_id' => ['sometimes', 'required', 'integer', new Own(Budget::class)],
            'category_id' => ['sometimes', 'required', 'integer', new Own(TransactionCategory::class)],
            'allocated_amount' => ['sometimes', 'required', 'numeric'],
            'spent_amount' => ['sometimes', 'required', 'numeric'],
        ]);

        $budgetCategory->update($validated);

        return response()->json(['data' => $budgetCategory->refresh()->load(['budget', 'category'])]);
    }

    public function destroy(BudgetCategory $budgetCategory): JsonResponse
    {
        $budgetCategory->delete();

        return response()->json(status: 204);
    }
}
