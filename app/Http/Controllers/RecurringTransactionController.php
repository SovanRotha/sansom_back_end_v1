<?php

namespace App\Http\Controllers;

use App\Models\RecurringTransaction;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RecurringTransactionController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => RecurringTransaction::query()->with(['account', 'category', 'currency'])->get()]);
    }

    public function store(Request $request, NotificationService $notifications): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'account_id' => ['required', 'integer', 'exists:financial_accounts,id'],
            'category_id' => ['nullable', 'integer', 'exists:transaction_categories,id'],
            'amount' => ['required', 'numeric'],
            'currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'type' => ['required', 'string', 'max:20'],
            'frequency' => ['required', 'string', 'max:20'],
            'interval' => ['sometimes', 'integer', 'min:1'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'next_due_date' => ['required', 'date'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'last_processed_at' => ['nullable', 'date'],
        ]);

        $rule = RecurringTransaction::query()->create($validated);
        $notifications->send(
            (int) $request->user()->id,
            'recurring_transaction',
            'Recurring transaction scheduled',
            ($rule->description ?: ucfirst($rule->type)).' will repeat '.$rule->frequency.'. Next due '.$rule->next_due_date->toFormattedDateString().'.',
            ['recurring_transaction_id' => $rule->id, 'next_due_date' => $rule->next_due_date->toDateString()],
            null,
            'recurring:'.$rule->id.':created',
        );

        return response()->json(['data' => $rule->load(['account', 'category', 'currency'])], 201);
    }

    public function show(RecurringTransaction $recurringTransaction): JsonResponse
    {
        return response()->json(['data' => $recurringTransaction->load(['account', 'category', 'currency'])]);
    }

    public function update(Request $request, RecurringTransaction $recurringTransaction): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['sometimes', 'required', 'integer', 'exists:users,id'],
            'account_id' => ['sometimes', 'required', 'integer', 'exists:financial_accounts,id'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:transaction_categories,id'],
            'amount' => ['sometimes', 'required', 'numeric'],
            'currency_id' => ['sometimes', 'required', 'integer', 'exists:currencies,id'],
            'type' => ['sometimes', 'required', 'string', 'max:20'],
            'frequency' => ['sometimes', 'required', 'string', 'max:20'],
            'interval' => ['sometimes', 'integer', 'min:1'],
            'start_date' => ['sometimes', 'required', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:start_date'],
            'next_due_date' => ['sometimes', 'required', 'date'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'last_processed_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $recurringTransaction->update($validated);

        return response()->json(['data' => $recurringTransaction->refresh()->load(['account', 'category', 'currency'])]);
    }

    public function destroy(RecurringTransaction $recurringTransaction): JsonResponse
    {
        $recurringTransaction->delete();

        return response()->json(status: 204);
    }
}
