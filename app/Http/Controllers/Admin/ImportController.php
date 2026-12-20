<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TransactionImport;
use Illuminate\Http\JsonResponse;

class ImportController extends Controller
{
    public function index(): JsonResponse
    {
        $imports = TransactionImport::query()->with('user')->latest('created_at')->latest('id')->paginate(10);

        return response()->json([
            'data' => collect($imports->items())->map(fn (TransactionImport $import): array => [
                'id' => $import->id,
                'user' => ['id' => $import->user->id, 'name' => $import->user->name, 'email' => $import->user->email],
                'file_type' => $import->file_type,
                'status' => $import->status,
                'imported_count' => $import->imported_count,
                'error_count' => $import->error_count,
                'created_at' => $import->created_at,
            ])->all(),
            'meta' => [
                'current_page' => $imports->currentPage(),
                'last_page' => $imports->lastPage(),
                'total' => $imports->total(),
            ],
        ]);
    }
}
