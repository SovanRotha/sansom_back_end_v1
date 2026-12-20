<?php

namespace App\Http\Controllers;

use App\Models\TransactionTag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TransactionTagController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => TransactionTag::query()->with('user')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'name' => ['required', 'string', 'max:50'],
            'color' => ['nullable', 'string', 'max:7'],
        ]);

        $tag = TransactionTag::query()->create($validated);

        return response()->json(['data' => $tag->load('user')], 201);
    }

    public function show(TransactionTag $transactionTag): JsonResponse
    {
        return response()->json(['data' => $transactionTag->load('user')]);
    }

    public function update(Request $request, TransactionTag $transactionTag): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['sometimes', 'required', 'integer', 'exists:users,id'],
            'name' => ['sometimes', 'required', 'string', 'max:50'],
            'color' => ['sometimes', 'nullable', 'string', 'max:7'],
        ]);

        $transactionTag->update($validated);

        return response()->json(['data' => $transactionTag->refresh()->load('user')]);
    }

    public function destroy(TransactionTag $transactionTag): JsonResponse
    {
        $transactionTag->delete();

        return response()->json(status: 204);
    }
}
