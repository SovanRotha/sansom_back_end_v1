<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Models\TransactionTag;
use App\Models\TransactionTagAssignment;
use App\Rules\Own;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TransactionTagAssignmentController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => TransactionTagAssignment::query()->with(['transaction', 'tag'])->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'transaction_id' => ['required', 'integer', new Own(Transaction::class)],
            'tag_id' => ['required', 'integer', new Own(TransactionTag::class), Rule::unique('transaction_tag_assignments')->where(fn ($query) => $query->where('transaction_id', $request->integer('transaction_id')))],
        ]);

        $assignment = TransactionTagAssignment::query()->create($validated);

        return response()->json(['data' => $assignment->load(['transaction', 'tag'])], 201);
    }

    public function show(TransactionTagAssignment $transactionTagAssignment): JsonResponse
    {
        return response()->json(['data' => $transactionTagAssignment->load(['transaction', 'tag'])]);
    }

    public function update(Request $request, TransactionTagAssignment $transactionTagAssignment): JsonResponse
    {
        $validated = $request->validate([
            'transaction_id' => ['sometimes', 'required', 'integer', new Own(Transaction::class)],
            'tag_id' => ['sometimes', 'required', 'integer', new Own(TransactionTag::class)],
        ]);

        $transactionTagAssignment->update($validated);

        return response()->json(['data' => $transactionTagAssignment->refresh()->load(['transaction', 'tag'])]);
    }

    public function destroy(TransactionTagAssignment $transactionTagAssignment): JsonResponse
    {
        $transactionTagAssignment->delete();

        return response()->json(status: 204);
    }
}
