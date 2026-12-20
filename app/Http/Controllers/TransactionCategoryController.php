<?php

namespace App\Http\Controllers;

use App\Models\TransactionCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TransactionCategoryController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => TransactionCategory::query()->with(['parent', 'children'])->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'name' => ['required', 'string', 'max:100'],
            'icon' => ['nullable', 'string', 'max:50'],
            'color' => ['nullable', 'string', 'max:7'],
            'type' => ['required', 'string', 'max:20'],
            'parent_id' => ['nullable', 'integer', 'exists:transaction_categories,id'],
            'is_system' => ['sometimes', 'boolean'],
        ]);

        $category = TransactionCategory::query()->create($validated);

        return response()->json(['data' => $category->load(['parent', 'children'])], 201);
    }

    public function show(TransactionCategory $transactionCategory): JsonResponse
    {
        return response()->json(['data' => $transactionCategory->load(['parent', 'children'])]);
    }

    public function update(Request $request, TransactionCategory $transactionCategory): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['sometimes', 'required', 'integer', 'exists:users,id'],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:50'],
            'color' => ['sometimes', 'nullable', 'string', 'max:7'],
            'type' => ['sometimes', 'required', 'string', 'max:20'],
            'parent_id' => ['sometimes', 'nullable', 'integer', 'exists:transaction_categories,id'],
            'is_system' => ['sometimes', 'boolean'],
        ]);

        $transactionCategory->update($validated);

        return response()->json(['data' => $transactionCategory->refresh()->load(['parent', 'children'])]);
    }

    public function destroy(TransactionCategory $transactionCategory): JsonResponse
    {
        $transactionCategory->delete();

        return response()->json(status: 204);
    }
}
