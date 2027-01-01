<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\RentalBill;
use App\Models\RentalPayment;
use App\Models\RentalProperty;
use App\Models\RentalRoom;
use Carbon\CarbonImmutable;

/**
 * What a landlord is told on Telegram and in Sansom: rent due today or late, and on their
 * meter-reading day, the rooms still without this month's bill. Each comes once: rent again
 * only as it gets later (1, 3, 7, 14 and 30 days), meter day once a month. A payment recorded
 * on the website is told about too; one sent to the bot is answered there instead.
 */
class RentReminders
{
    /** @var list<int> Days late that are told about; 0 is the due date. */
    public const DAYS_LATE = [0, 1, 3, 7, 14, 30];

    public function __construct(private readonly NotificationService $notifications) {}

    public function remind(): void
    {
        RentalBill::query()
            ->unpaid()
            ->with(['room.property.user.settings', 'tenant', 'currency', 'payments'])
            ->whereDate('due_date', '<=', CarbonImmutable::tomorrow())
            ->each(fn (RentalBill $bill) => $this->remindLate($bill));

        RentalProperty::query()
            ->whereNotNull('reading_day')
            ->with([
                'user.settings',
                'rooms.currentTenant',
                'rooms.bills' => fn ($query) => $query->whereDate('period', '>=', CarbonImmutable::now()->subMonth()->startOfMonth()),
            ])
            ->each(fn (RentalProperty $property) => $this->remindMeterDay($property));
    }

    private function remindLate(RentalBill $bill): void
    {
        $property = $bill->room->property;
        $timezone = $property->user->timezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();
        // Both as calendar days where the owner lives: the due date is stored as midnight UTC.
        $daysLate = (int) CarbonImmutable::parse($bill->due_date->toDateString(), $timezone)->diffInDays($today, false);
        $step = collect(self::DAYS_LATE)->filter(fn (int $days): bool => $days <= $daysLate)->last();
        if ($step === null) {
            return;
        }

        $who = $bill->room->name.($bill->tenant ? ' ('.$bill->tenant->name.')' : '');
        $owed = $this->money($bill->balanceDue(), $bill->currency);
        $month = $bill->period->format('F Y');
        $this->notifications->send(
            (int) $property->user_id,
            'rent_reminder',
            $daysLate === 0 ? "Rent due today: {$who}" : "Rent late: {$who}",
            $daysLate === 0
                ? "{$property->name} · {$bill->room->name} owes {$owed} for {$month}, due today."
                : ($bill->tenant?->name ?? $bill->room->name)." is {$daysLate} ".($daysLate === 1 ? 'day' : 'days')." late for {$month} and still owes {$owed}. {$property->name} · {$bill->room->name}.",
            [
                'kind' => $daysLate === 0 ? 'due' : 'late',
                'rental_bill_id' => $bill->id,
                'property' => $property->name,
                'room' => $bill->room->name,
                'tenant' => $bill->tenant?->name,
                'owed' => $owed,
                'period' => $month,
                'due_date' => $bill->due_date->toDateString(),
                'days_late' => $daysLate,
            ],
            null,
            'rent:'.$bill->id.':'.$step,
        );
    }

    private function remindMeterDay(RentalProperty $property): void
    {
        $today = CarbonImmutable::now($property->user->timezone())->startOfDay();
        if ($today->day < $property->reading_day) {
            return;
        }
        $rooms = $property->rooms
            ->filter(fn (RentalRoom $room): bool => $room->currentTenant !== null
                && ! $room->bills->contains(fn (RentalBill $bill): bool => $bill->period->isSameMonth($today)))
            ->values();
        if ($rooms->isEmpty()) {
            return;
        }

        $month = $today->format('F Y');
        $count = $rooms->count();
        $this->notifications->send(
            (int) $property->user_id,
            'rent_reminder',
            "Meter day: {$property->name}",
            "{$count} ".($count === 1 ? 'room needs' : 'rooms need')." a bill for {$month}: ".$rooms->pluck('name')->implode(', ').'. Open Rentals and tap Read meters.',
            ['kind' => 'meters', 'property' => $property->name, 'rooms' => $rooms->pluck('name')->all(), 'period' => $month],
            null,
            'rent-meters:'.$property->id.':'.$today->format('Y-m'),
        );
    }

    /** Such as $120.00 or 87,500 KHR, the way the Rentals page shows money. */
    /** Tells the owner a tenant paid, how much is left on the bill, and where the money went. */
    public function paymentReceived(RentalPayment $payment): void
    {
        $payment->loadMissing(['bill.room.property', 'bill.tenant', 'bill.currency', 'bill.payments', 'account']);
        $bill = $payment->bill;
        $property = $bill->room->property;
        $tenant = $bill->tenant?->name;
        $who = $bill->room->name.($tenant ? ' ('.$tenant.')' : '');
        $paid = $this->money((float) $payment->amount, $bill->currency);
        $owed = $bill->balanceDue();
        $month = $bill->period->format('F Y');

        $this->notifications->send(
            (int) $property->user_id,
            'rent_payment',
            "Rent received: {$who}",
            ($tenant ?? $bill->room->name)." paid {$paid} for {$month}".($payment->account ? " into {$payment->account->name}" : '').'. '
                .($owed <= 0.005 ? 'The bill is paid in full.' : 'Still owes '.$this->money($owed, $bill->currency).'.'),
            [
                'rental_payment_id' => $payment->id,
                'rental_bill_id' => $bill->id,
                'property' => $property->name,
                'room' => $bill->room->name,
                'tenant' => $tenant,
                'amount' => $paid,
                'total' => $this->money((float) $bill->total_amount, $bill->currency),
                'paid_so_far' => $this->money($bill->paidAmount(), $bill->currency),
                'owed' => $owed <= 0.005 ? null : $this->money($owed, $bill->currency),
                'period' => $month,
                'account' => $payment->account?->name,
                'paid_on' => $payment->paid_on->toDateString(),
            ],
            null,
            'rent-payment:'.$payment->id,
        );
    }

    private function money(float $amount, ?Currency $currency): string
    {
        $code = Currency::normalCode($currency?->code ?? '');
        if (in_array($code, ['KHR', 'VND'], true)) {
            return number_format(round($amount), 0, '.', ',').' '.$code;
        }

        return (trim((string) $currency?->symbol) ?: $code).number_format($amount, 2, '.', ',');
    }
}
