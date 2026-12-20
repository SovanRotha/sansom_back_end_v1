<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttachmentController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Attachment::query()->with('transaction')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'transaction_id' => ['nullable', 'integer', 'exists:transactions,id'],
            'file_name' => ['required', 'string', 'max:255'],
            'file_path' => ['required', 'string', 'max:255'],
            'file_type' => ['required', 'string', 'max:100'],
            'file_size' => ['required', 'integer', 'min:0'],
            'description' => ['nullable', 'string'],
        ]);

        $attachment = Attachment::query()->create($validated);

        return response()->json(['data' => $attachment->load('transaction')], 201);
    }

    public function show(Attachment $attachment): JsonResponse
    {
        return response()->json(['data' => $attachment->load('transaction')]);
    }

    public function update(Request $request, Attachment $attachment): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['sometimes', 'required', 'integer', 'exists:users,id'],
            'transaction_id' => ['sometimes', 'nullable', 'integer', 'exists:transactions,id'],
            'file_name' => ['sometimes', 'required', 'string', 'max:255'],
            'file_path' => ['sometimes', 'required', 'string', 'max:255'],
            'file_type' => ['sometimes', 'required', 'string', 'max:100'],
            'file_size' => ['sometimes', 'required', 'integer', 'min:0'],
            'description' => ['sometimes', 'nullable', 'string'],
        ]);

        $attachment->update($validated);

        return response()->json(['data' => $attachment->refresh()->load('transaction')]);
    }

    public function destroy(Attachment $attachment): JsonResponse
    {
        $attachment->delete();

        return response()->json(status: 204);
    }
}
