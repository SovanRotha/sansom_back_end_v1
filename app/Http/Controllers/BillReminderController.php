<?php

namespace App\Http\Controllers;

use App\Models\BillReminder;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillReminderController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => BillReminder::query()->with(['currency', 'category', 'account'])->get()]);
    }

    public function store(Request $request, NotificationService $notifications): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'name' => ['required', 'string', 'max:100'],
            'amount' => ['nullable', 'numeric'],
            'currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'due_date' => ['required', 'date'],
            'frequency' => ['nullable', 'string', 'max:20'],
            'category_id' => ['nullable', 'integer', 'exists:transaction_categories,id'],
            'account_id' => ['nullable', 'integer', 'exists:financial_accounts,id'],
            'is_paid' => ['sometimes', 'boolean'],
            'paid_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $reminder = BillReminder::query()->create($validated);
        $notifications->send(
            (int) $request->user()->id,
            'bill_reminder',
            'Bill reminder created',
            $reminder->name.' is due on '.$reminder->due_date->toFormattedDateString().'.',
            ['bill_reminder_id' => $reminder->id, 'due_date' => $reminder->due_date->toDateString()],
            null,
            'bill:'.$reminder->id.':created',
        );

        return response()->json(['data' => $reminder->load(['currency', 'category', 'account'])], 201);
    }

    public function show(BillReminder $billReminder): JsonResponse
    {
        return response()->json(['data' => $billReminder->load(['currency', 'category', 'account'])]);
    }

    public function update(Request $request, BillReminder $billReminder, NotificationService $notifications): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['sometimes', 'required', 'integer', 'exists:users,id'],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'amount' => ['sometimes', 'nullable', 'numeric'],
            'currency_id' => ['sometimes', 'required', 'integer', 'exists:currencies,id'],
            'due_date' => ['sometimes', 'required', 'date'],
            'frequency' => ['sometimes', 'nullable', 'string', 'max:20'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:transaction_categories,id'],
            'account_id' => ['sometimes', 'nullable', 'integer', 'exists:financial_accounts,id'],
            'is_paid' => ['sometimes', 'boolean'],
            'paid_at' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        $wasPaid = $billReminder->is_paid;
        $billReminder->update($validated);
        if (! $wasPaid && $billReminder->is_paid) {
            $notifications->send(
                (int) $request->user()->id,
                'payment',
                'Bill marked as paid',
                $billReminder->name.' has been marked as paid.',
                ['bill_reminder_id' => $billReminder->id],
                null,
                'bill:'.$billReminder->id.':paid:'.$billReminder->updated_at?->timestamp,
            );
        }

        return response()->json(['data' => $billReminder->refresh()->load(['currency', 'category', 'account'])]);
    }

    public function destroy(BillReminder $billReminder): JsonResponse
    {
        $billReminder->delete();

        return response()->json(status: 204);
    }
}
