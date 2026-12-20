<?php

namespace App\Http\Controllers;

use App\Models\ImportedTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ImportedTransactionController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => ImportedTransaction::query()->with(['import', 'transaction'])->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'import_id' => ['required', 'integer', 'exists:transaction_imports,id'],
            'raw_data' => ['required', 'string'],
            'transaction_id' => ['nullable', 'integer', 'exists:transactions,id'],
            'status' => ['required', 'string', 'max:20'],
            'error_message' => ['nullable', 'string'],
        ]);

        $transaction = ImportedTransaction::query()->create($validated);

        return response()->json(['data' => $transaction->load(['import', 'transaction'])], 201);
    }

    public function show(ImportedTransaction $importedTransaction): JsonResponse
    {
        return response()->json(['data' => $importedTransaction->load(['import', 'transaction'])]);
    }

    public function update(Request $request, ImportedTransaction $importedTransaction): JsonResponse
    {
        $validated = $request->validate([
            'import_id' => ['sometimes', 'required', 'integer', 'exists:transaction_imports,id'],
            'raw_data' => ['sometimes', 'required', 'string'],
            'transaction_id' => ['sometimes', 'nullable', 'integer', 'exists:transactions,id'],
            'status' => ['sometimes', 'required', 'string', 'max:20'],
            'error_message' => ['sometimes', 'nullable', 'string'],
        ]);

        $importedTransaction->update($validated);

        return response()->json(['data' => $importedTransaction->refresh()->load(['import', 'transaction'])]);
    }

    public function destroy(ImportedTransaction $importedTransaction): JsonResponse
    {
        $importedTransaction->delete();

        return response()->json(status: 204);
    }
}
