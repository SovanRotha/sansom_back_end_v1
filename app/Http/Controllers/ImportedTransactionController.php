<?php

namespace App\Http\Controllers;

use App\Models\ImportedTransaction;
use App\Models\Transaction;
use App\Models\TransactionImport;
use App\Rules\Own;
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
            'import_id' => ['required', 'integer', new Own(TransactionImport::class)],
            'raw_data' => ['required', 'string'],
            'transaction_id' => ['nullable', 'integer', new Own(Transaction::class)],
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
            'import_id' => ['sometimes', 'required', 'integer', new Own(TransactionImport::class)],
            'raw_data' => ['sometimes', 'required', 'string'],
            'transaction_id' => ['sometimes', 'nullable', 'integer', new Own(Transaction::class)],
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
