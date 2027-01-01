<?php

namespace App\Http\Controllers;

use App\Models\FinancialAccount;
use App\Models\RentalBill;
use App\Models\RentalPayment;
use App\Rules\Own;
use App\Services\AccountBalanceService;
use App\Services\RentPaymentRecorder;
use App\Services\RentReminders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Money a tenant paid on a bill. It is also an income transaction in the account it went into,
 * so the account's balance and the reports count it.
 */
class RentalPaymentController extends Controller
{
    public function __construct(
        private readonly AccountBalanceService $balances,
        private readonly RentPaymentRecorder $payments,
    ) {}

    public function store(Request $request, RentReminders $reminders): JsonResponse
    {
        $validated = $request->validate([
            'bill_id' => ['required', 'integer', new Own(RentalBill::class)],
            'amount' => ['required', 'numeric', 'gt:0'],
            'paid_on' => ['required', 'date'],
            'account_id' => ['required', 'integer', new Own(FinancialAccount::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $bill = RentalBill::query()->findOrFail($validated['bill_id']);

        [$payment] = $this->payments->record(
            [['bill' => $bill, 'amount' => (float) $validated['amount']]],
            (int) $validated['account_id'],
            $validated['paid_on'],
            $validated['notes'] ?? null,
            $request->user(),
        );

        // The owner may have recorded it for someone else, or from another device: either way they hear of it.
        rescue(fn () => $reminders->paymentReceived($payment));

        return response()->json(['data' => $payment->load(['account', 'transaction'])], 201);
    }

    public function destroy(Request $request, RentalPayment $rentalPayment): JsonResponse
    {
        $transaction = $rentalPayment->transaction;
        $this->balances->guard(
            [$transaction?->account_id],
            $request->user(),
            function () use ($rentalPayment, $transaction): void {
                $rentalPayment->delete();
                $transaction?->delete();
            },
        );

        return response()->json(status: 204);
    }
}
