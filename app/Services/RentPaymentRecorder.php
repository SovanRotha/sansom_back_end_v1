<?php

namespace App\Services;

use App\Models\RentalBill;
use App\Models\RentalPayment;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Saves money a tenant paid on their bills. Each payment is also an income transaction in the
 * account it went into, so the account's balance and the reports count it.
 */
class RentPaymentRecorder
{
    public function __construct(private readonly AccountBalanceService $balances) {}

    /**
     * Records every part in one change, into one account: all of it is saved or none of it.
     *
     * @param  list<array{bill: RentalBill, amount: float}>  $parts  Amounts in each bill's own currency.
     * @return list<RentalPayment>
     */
    public function record(array $parts, int $accountId, string $paidOn, ?string $notes, User $user): array
    {
        return $this->balances->guard(
            [$accountId],
            $user,
            function (Collection $accounts) use ($parts, $accountId, $paidOn, $notes): array {
                $account = $accounts->get($accountId);

                return array_map(function (array $part) use ($account, $paidOn, $notes): RentalPayment {
                    // Read again under a lock, so two payments sent at once cannot pay more than is owed.
                    $bill = RentalBill::query()
                        ->with(['payments', 'room.property', 'currency'])
                        ->lockForUpdate()
                        ->findOrFail($part['bill']->id);
                    $this->refuseMoreThanOwed($bill, (float) $part['amount']);

                    $payment = RentalPayment::query()->create([
                        'bill_id' => $bill->id,
                        'amount' => $part['amount'],
                        'paid_on' => $paidOn,
                        'account_id' => $account->id,
                        'notes' => $notes,
                    ]);
                    $transaction = Transaction::query()->create([
                        'user_id' => $bill->room->property->user_id,
                        'account_id' => $account->id,
                        'amount' => $this->balances->convert((float) $payment->amount, $account, $bill->currency_id, $payment->paid_on, 'account_id'),
                        'currency_id' => $account->currency_id,
                        'transaction_date' => $payment->paid_on->toDateString(),
                        'description' => 'Rent · '.$bill->room->property->name.' · '.$bill->room->name.' · '.$bill->period->format('F Y'),
                        'type' => 'income',
                    ]);
                    $payment->update(['transaction_id' => $transaction->id]);

                    return $payment;
                }, $parts);
            },
            'account_id',
        );
    }

    private function refuseMoreThanOwed(RentalBill $bill, float $amount): void
    {
        $due = $bill->balanceDue();
        if ($amount <= $due + 0.005) {
            return;
        }

        throw ValidationException::withMessages([
            'amount' => [$due <= 0
                ? 'This bill is already paid.'
                : 'Only '.rtrim(rtrim(number_format($due, 2, '.', ','), '0'), '.').' '.$bill->currency?->code.' is still owed on this bill.'],
        ]);
    }
}
