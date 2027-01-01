<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\FinancialAccount;
use App\Models\NotificationPreference;
use App\Models\RentalBill;
use App\Models\RentalPayment;
use App\Models\RentalProperty;
use App\Models\RentalRoom;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Records rent sent to the bot: "Room 3 paid 50", "Dara paid" or a forwarded bank message
 * such as ABA's "$50.00 paid by SOK DARA". It answers with what was recorded and a receipt
 * the owner can forward to the tenant. Buttons under a late-rent alert come here too.
 *
 * @phpstan-type RentRequest array{amount: float|null, currency: string|null, paid_on: string, notes: string, trx: string|null, bill_id?: int|null}
 */
class TelegramRentRecorder
{
    /** Riel is written without a sign, so a plain whole number this big is riel when the bill is not. */
    private const PLAIN_RIEL_FROM = 1000;

    /** How long the buttons that ask which room paid keep working. */
    private const CHOICE_MINUTES = 60;

    private const MAX_CHOICES = 8;

    private const FULL_WORDS = ['all', 'full', 'in full', 'everything', 'rent', 'ទាំងអស់', 'គ្រប់', 'អស់', 'ថ្លៃជួល'];

    private const KHMER_DIGITS = ['០' => '0', '១' => '1', '២' => '2', '៣' => '3', '៤' => '4', '៥' => '5', '៦' => '6', '៧' => '7', '៨' => '8', '៩' => '9'];

    private const KHMER_MONTHS = ['មករា', 'កុម្ភៈ', 'មីនា', 'មេសា', 'ឧសភា', 'មិថុនា', 'កក្កដា', 'សីហា', 'កញ្ញា', 'តុលា', 'វិច្ឆិកា', 'ធ្នូ'];

    public function __construct(
        private readonly TelegramExpenseParser $parser,
        private readonly TelegramExpenseRecorder $expenses,
        private readonly RentPaymentRecorder $payments,
        private readonly AccountBalanceService $balances,
    ) {}

    public function hasRentals(User $user): bool
    {
        return RentalProperty::query()->where('user_id', $user->id)->exists();
    }

    public function help(bool $khmer): string
    {
        return $khmer
            ? '🏠 ថ្លៃជួល៖ ផ្ញើ “បន្ទប់ 3 បង់ 50”, “Dara បង់” (បង់គ្រប់ចំនួនដែលជំពាក់) ឬបញ្ជូនសារបង់ប្រាក់ពី ABA មកខ្ញុំ។'
            : '🏠 Rent: send “Room 3 paid 50”, “Dara paid” (everything owed), or forward me the ABA payment message.';
    }

    /**
     * Records the rent a message tells of. Null when it is not about rent, so it can be read as spending.
     *
     * @param  int|null  $sentAt  When a forwarded message was first sent, as a Unix time.
     * @return list<TelegramReply>|null
     */
    public function handle(NotificationPreference $preferences, string $text, bool $forwarded, ?int $sentAt = null): ?array
    {
        $user = $preferences->user;
        if (! $this->hasRentals($user)) {
            return null;
        }
        $khmer = $this->expenses->speaksKhmer($user, $text);

        return $this->expenses->asUser($user, function () use ($preferences, $user, $text, $forwarded, $sentAt, $khmer): ?array {
            $rooms = $this->rooms($user);

            $bank = $this->readBankMessage($text);
            if ($bank !== null) {
                $paidBy = $bank['payer'] === null ? collect() : $this->roomsPaidBy($rooms, $bank['payer']);
                // Someone's own "lunch from ABA $3" is spending; only a forward or a tenant's name makes it rent.
                if ($forwarded || $paidBy->isNotEmpty()) {
                    $request = [
                        'amount' => $bank['amount'],
                        'currency' => $bank['currency'],
                        'paid_on' => $this->day($user, $sentAt),
                        'notes' => 'Added from Telegram'.($bank['trx'] !== null ? ' · '.$this->trxNote($bank['trx']) : ''),
                        'trx' => $bank['trx'],
                    ];
                    if ($paidBy->count() === 1) {
                        return $this->pay($preferences, $user, $paidBy->first(), $request, $khmer);
                    }

                    return [$this->askWhichRoom($user, $paidBy->isNotEmpty() ? $paidBy : $rooms, $request, $bank['payer'], $khmer)];
                }
            }

            $said = $this->readPaidMessage($text);
            if ($said === null) {
                return null;
            }
            $named = $this->roomsNamed($rooms, $said['who']);
            if ($named->isEmpty()) {
                if (! $this->mentionsRoom($said['who'])) {
                    return null;
                }
                $names = $rooms->map(fn (RentalRoom $room): string => $room->name)->unique()->implode(', ');

                return [$this->reply($khmer
                    ? '🤔 រកមិនឃើញ “'.$this->e($said['who']).'” ទេ។ បន្ទប់របស់អ្នក៖ '.$this->e($names)
                    : '🤔 I can’t find “'.$this->e($said['who']).'”. Your rooms: '.$this->e($names))];
            }

            $request = [
                'amount' => $said['amount'],
                'currency' => $said['currency'],
                'paid_on' => $this->day($user, null, $said['days_ago']),
                'notes' => 'Added from Telegram',
                'trx' => null,
            ];

            return $named->count() === 1
                ? $this->pay($preferences, $user, $named->first(), $request, $khmer)
                : [$this->askWhichRoom($user, $named, $request, null, $khmer)];
        });
    }

    /**
     * A tap on a button the bot sent: pay a bill in full, or the room that paid.
     *
     * @return array{answer: string, replies: list<TelegramReply>, done: bool} done removes the buttons.
     */
    public function handleCallback(NotificationPreference $preferences, string $data): array
    {
        $user = $preferences->user;
        $khmer = $this->expenses->speaksKhmer($user, '');

        return $this->expenses->asUser($user, function () use ($preferences, $user, $data, $khmer): array {
            if (preg_match('/^rf:(\d+)$/', $data, $matches) === 1) {
                $bill = RentalBill::query()
                    ->with(['payments', 'room.property', 'room.currentTenant'])
                    ->whereHas('room.property', fn ($query) => $query->where('user_id', $user->id))
                    ->find((int) $matches[1]);
                if ($bill === null) {
                    return $this->answer($khmer ? 'វិក្កយបត្រនេះមិនមានទៀតទេ។' : 'That bill no longer exists.', done: true);
                }
                if ($bill->balanceDue() <= 0.005) {
                    return $this->answer($khmer ? '✅ បានបង់រួចហើយ។' : '✅ Already paid.', done: true);
                }

                $replies = $this->pay($preferences, $user, $bill->room, [
                    'amount' => null,
                    'currency' => null,
                    'paid_on' => $this->day($user),
                    'notes' => 'Added from Telegram',
                    'trx' => null,
                    'bill_id' => $bill->id,
                ], $khmer);

                return ['answer' => $khmer ? 'បានកត់ត្រា' : 'Recorded', 'replies' => $replies, 'done' => true];
            }

            if (preg_match('/^r([px]):([a-z0-9]{10})(?::(\d+))?$/', $data, $matches) === 1) {
                $request = Cache::pull('telegram-rent:'.$matches[2]);
                if (! is_array($request) || ($request['user_id'] ?? null) !== $user->id) {
                    return $this->answer($khmer ? 'ជម្រើសនេះផុតកំណត់ហើយ។ សូមផ្ញើម្តងទៀត។' : 'That choice has expired. Send it again.', done: true);
                }
                if ($matches[1] === 'x') {
                    return $this->answer($khmer ? 'មិនបានកត់ត្រាទេ។' : 'Left it. Nothing recorded.', done: true);
                }

                $room = $this->rooms($user)->firstWhere('id', (int) ($matches[3] ?? 0));
                if ($room === null) {
                    return $this->answer($khmer ? 'រកបន្ទប់នោះមិនឃើញទេ។' : 'That room no longer exists.', done: true);
                }
                unset($request['user_id']);

                return ['answer' => $room->name, 'replies' => $this->pay($preferences, $user, $room, $request, $khmer), 'done' => true];
            }

            return $this->answer('', done: false);
        });
    }

    /**
     * Pays the room's unpaid bills, the oldest first, and writes the replies.
     *
     * @param  RentRequest  $request  With no amount, everything owed is paid.
     * @return list<TelegramReply>
     */
    private function pay(NotificationPreference $preferences, User $user, RentalRoom $room, array $request, bool $khmer): array
    {
        $room->loadMissing(['property', 'currentTenant']);
        $label = $this->e($room->property->name.' · '.$room->name);

        if ($request['trx'] !== null && RentalPayment::query()->where('notes', 'like', '%'.$this->trxNote($request['trx']).'%')->exists()) {
            return [$this->reply($khmer
                ? '✅ ការបង់ប្រាក់នេះបានកត់ត្រារួចហើយ (Trx. ID '.$this->e($request['trx']).')។'
                : '✅ This payment is already recorded (Trx. ID '.$this->e($request['trx']).').')];
        }

        $bills = RentalBill::query()
            ->with(['payments', 'currency', 'tenant'])
            ->where('room_id', $room->id)
            ->when($request['bill_id'] ?? null, fn ($query, int $billId) => $query->whereKey($billId))
            ->unpaid()
            ->orderBy('period')
            ->get();
        if ($bills->isEmpty()) {
            return [$this->reply($khmer
                ? "✅ {$label} មិនជំពាក់អ្វីទេ។ បើជាប្រាក់ខែថ្មី សូមធ្វើវិក្កយបត្រនៅលើគេហទំព័រជាមុនសិន (ការជួល → កត់លេខកុងទ័រ)។"
                : "✅ {$label} owes nothing. If this is for a new month, make the bill on the website first (Rentals → Read meters).")];
        }

        $currency = $bills->first()->currency;
        $owed = round($bills->sum(fn (RentalBill $bill): float => $bill->balanceDue()), 4);
        $amount = $request['amount'];
        $sent = null;
        if ($amount === null) {
            $amount = $owed;
        } else {
            $code = $request['currency'];
            if ($code === null && Currency::normalCode($currency->code) !== 'KHR' && $amount >= self::PLAIN_RIEL_FROM && floor($amount) === $amount) {
                $code = 'KHR';
            }
            if ($code !== null && Currency::normalCode($code) !== Currency::normalCode($currency->code)) {
                $rate = $this->balances->exchangeRateBetweenCodes($code, $currency->code, CarbonImmutable::parse($request['paid_on']));
                if ($rate === null) {
                    return [$this->reply($khmer
                        ? "💱 មិនមានអត្រាប្ដូរប្រាក់ {$code} → {$currency->code} ទេ។ បន្ថែមវានៅ រូបិយប័ណ្ណ និងអត្រា ឬផ្ញើចំនួនជា {$currency->code}។"
                        : "💱 There is no saved {$code} → {$currency->code} rate. Add it under Currencies & rates, or send the amount in {$currency->code}.")];
                }
                $sent = $this->money($amount, $this->currencyByCode($user, $code), $code);
                $amount = round($amount * $rate, (int) $currency->decimal_places);
                // Riel is paid in round notes, so a little over the bill still pays it.
                if ($amount > $owed && $amount - $owed <= max(0.01, $owed * 0.01)) {
                    $amount = $owed;
                }
            }
        }
        if ($amount > $owed + 0.005) {
            return [$this->reply($khmer
                ? "⚠️ {$label} ជំពាក់តែ <b>{$this->money($owed, $currency)}</b> ប៉ុណ្ណោះ ដូច្នេះខ្ញុំមិនបានកត់ត្រា {$this->money($amount, $currency)} ទេ។ សូមផ្ញើចំនួននោះ ឬតិចជាងនេះ។"
                : "⚠️ {$label} owes only <b>{$this->money($owed, $currency)}</b>, so I did not record {$this->money($amount, $currency)}. Send that or less.")];
        }
        if ($amount <= 0) {
            return [$this->reply($khmer ? '⚠️ ចំនួននោះតូចពេកក្នុងការកត់ត្រា។' : '⚠️ That amount is too small to record.')];
        }

        $account = $this->chooseAccount($user, $room, $currency);
        if ($account === null) {
            return [$this->reply($khmer
                ? '👛 សូមបង្កើតគណនីមួយនៅលើគេហទំព័រ Sansom ជាមុនសិន។'
                : '👛 Add an account on the Sansom website first.')];
        }

        $parts = [];
        $left = $amount;
        foreach ($bills as $bill) {
            if ($left <= 0.005) {
                break;
            }
            $part = round(min($left, $bill->balanceDue()), 4);
            $parts[] = ['bill' => $bill, 'amount' => $part];
            $left = round($left - $part, 4);
        }

        try {
            $payments = $this->payments->record($parts, $account->id, $request['paid_on'], $request['notes'], $user);
        } catch (ValidationException $exception) {
            $reason = collect($exception->errors())->flatten()->first() ?? $exception->getMessage();

            return [$this->reply(($khmer ? '❌ មិនបានកត់ត្រា។ ' : '❌ Not recorded. ').$this->e($reason))];
        }
        $preferences->update(['telegram_last_transaction_ids' => collect($payments)->pluck('transaction_id')->filter()->values()->all()]);

        return [
            $this->confirmation($room, $payments, $account, $sent, $khmer),
            $this->receipt($room, $payments, $khmer),
        ];
    }

    /** @param  list<RentalPayment>  $payments */
    private function confirmation(RentalRoom $room, array $payments, FinancialAccount $account, ?string $sent, bool $khmer): TelegramReply
    {
        $bills = RentalBill::query()->with('currency')->whereKey(collect($payments)->pluck('bill_id'))->get()->keyBy('id');
        $currency = $bills->first()->currency;
        $total = collect($payments)->sum(fn (RentalPayment $payment): float => (float) $payment->amount);
        $tenant = $room->currentTenant?->name ?? $bills->first()->tenant?->name;
        $paidOn = $payments[0]->paid_on;
        $months = collect($payments)->map(fn (RentalPayment $payment): string => $this->month($bills[$payment->bill_id]->period, $khmer).' '.$this->money((float) $payment->amount, $currency))->implode(' · ');

        $lines = [
            ($khmer ? '✅ <b>បានកត់ត្រាថ្លៃជួល៖ ' : '✅ <b>Rent recorded: ').$this->money($total, $currency).'</b>',
            '🏠 '.$this->e(collect([$room->property->name, $room->name, $tenant])->filter()->implode(' · ')),
            '🧾 '.$months,
            '💰 '.($khmer ? 'ចូល ' : 'Into ').$this->e($account->name).' · '.$this->date($paidOn, $khmer),
        ];
        if ($sent !== null) {
            $lines[] = '💱 '.$sent.' ≈ '.$this->money($total, $currency);
        }
        $lines[] = '';
        $lines[] = $khmer
            ? '📤 បញ្ជូនបង្កាន់ដៃខាងក្រោមទៅ'.($tenant ? ' '.$this->e($tenant) : 'អ្នកជួល').'។'
            : '📤 Forward the receipt below to '.($tenant ? $this->e($tenant) : 'the tenant').'.';
        $lines[] = $khmer ? '↩️ ខុស? ផ្ញើ /undo ដើម្បីលុបវាចេញ។' : '↩️ Wrong? Send /undo to remove it.';

        return $this->reply(implode("\n", $lines));
    }

    /**
     * What the tenant is sent: what they paid, what each bill still needs, and while something is owed,
     * how to pay with the owner's payment QR as the picture.
     *
     * @param  list<RentalPayment>  $payments
     */
    private function receipt(RentalRoom $room, array $payments, bool $khmer): TelegramReply
    {
        $paidBills = RentalBill::query()->with(['payments', 'currency', 'tenant'])->whereKey(collect($payments)->pluck('bill_id'))->orderBy('period')->get();
        $stillOwed = RentalBill::query()->with(['payments', 'currency'])->where('room_id', $room->id)->unpaid()->orderBy('period')->get();
        $currency = $paidBills->first()->currency;
        $received = collect($payments)->sum(fn (RentalPayment $payment): float => (float) $payment->amount);
        $owed = $stillOwed->sum(fn (RentalBill $bill): float => $bill->balanceDue());
        $tenant = $paidBills->last()->tenant?->name ?? $room->currentTenant?->name;
        $property = $room->property;

        $lines = [
            $khmer ? '🧾 <b>បង្កាន់ដៃបង់ប្រាក់</b>' : '🧾 <b>Payment receipt</b>',
            '🏠 '.$this->e($property->name.' · '.$room->name),
        ];
        if ($tenant) {
            $lines[] = '👤 '.$this->e($tenant);
        }
        $lines[] = '';
        $lines[] = ($khmer ? '✅ បានទទួល <b>' : '✅ Received <b>').$this->money($received, $currency).'</b> · '.$this->date($payments[0]->paid_on, $khmer);
        $lines[] = '';
        foreach ($paidBills as $bill) {
            $due = $bill->balanceDue();
            $lines[] = '• '.$this->month($bill->period, $khmer).': '.$this->money((float) $bill->total_amount, $bill->currency).' — '.($due <= 0.005
                ? ($khmer ? 'បង់គ្រប់ ✓' : 'paid in full ✓')
                : ($khmer ? 'បានបង់ ' : 'paid ').$this->money($bill->paidAmount(), $bill->currency).($khmer ? ', នៅជំពាក់ ' : ', owes ').$this->money($due, $bill->currency));
        }
        $lines[] = '';

        $photo = null;
        if ($owed <= 0.005) {
            $lines[] = $khmer ? '🎉 បានបង់គ្រប់ហើយ។ សូមអរគុណ!' : '🎉 Paid in full. Thank you!';
        } else {
            $lines[] = ($khmer ? '⏳ នៅជំពាក់ <b>' : '⏳ Still owed <b>').$this->money($owed, $currency).'</b> · '
                .($khmer ? 'សូមបង់ត្រឹម ' : 'please pay by ').$this->date($stillOwed->first()->due_date, $khmer);
            if ($property->payment_note) {
                $lines[] = '💳 '.$this->e($property->payment_note);
            }
            $photo = $this->picture($property->payment_qr);
            $lines[] = '';
            $lines[] = $khmer ? 'សូមអរគុណ! 🙏' : 'Thank you! 🙏';
        }

        $text = implode("\n", $lines);

        // A picture's caption holds at most 1,024 characters.
        return new TelegramReply($text, photo: mb_strlen($text) <= 1000 ? $photo : null);
    }

    /**
     * @param  Collection<int, RentalRoom>  $rooms
     * @param  RentRequest  $request
     */
    private function askWhichRoom(User $user, Collection $rooms, array $request, ?string $payer, bool $khmer): TelegramReply
    {
        $owing = RentalBill::query()->with(['payments', 'currency'])->whereIn('room_id', $rooms->pluck('id'))->unpaid()->get()->groupBy('room_id');
        $choices = $rooms->filter(fn (RentalRoom $room): bool => $owing->has($room->id))->take(self::MAX_CHOICES);
        $amount = $request['amount'] === null ? '' : $this->money($request['amount'], $this->currencyByCode($user, $request['currency']), $request['currency']);
        if ($choices->isEmpty()) {
            return $this->reply($khmer
                ? "🤷 គ្មានបន្ទប់ណាជំពាក់ថ្លៃជួលទេ ដូច្នេះខ្ញុំមិនបានកត់ត្រា {$amount} ទេ។"
                : "🤷 No room owes rent right now, so I did not record {$amount}.");
        }

        $key = Str::lower(Str::random(10));
        Cache::put('telegram-rent:'.$key, ['user_id' => $user->id, ...$request], now()->addMinutes(self::CHOICE_MINUTES));
        $buttons = $choices->map(function (RentalRoom $room) use ($owing, $key, $khmer): array {
            $bills = $owing[$room->id];
            $owed = $this->money($bills->sum(fn (RentalBill $bill): float => $bill->balanceDue()), $bills->first()->currency);
            $text = collect([$room->name, $room->currentTenant?->name])->filter()->implode(' · ').($khmer ? ' · ជំពាក់ ' : ' · owes ').$owed;

            return [['text' => Str::limit($text, 60), 'callback_data' => "rp:{$key}:{$room->id}"]];
        })->values()->all();
        $buttons[] = [['text' => $khmer ? '✖️ មិនមែនថ្លៃជួលទេ' : '✖️ Not rent', 'callback_data' => "rx:{$key}"]];

        $who = $payer !== null ? ' '.($khmer ? 'ពី ' : 'from ').$this->e($payer) : '';

        return $this->reply($khmer
            ? "🏠 {$amount}{$who} — បន្ទប់ណាបានបង់?"
            : "🏠 {$amount}{$who} — which room paid?", $buttons);
    }

    /** @return Collection<int, RentalRoom> */
    private function rooms(User $user): Collection
    {
        return RentalRoom::query()
            ->with(['property', 'currentTenant'])
            ->whereHas('property', fn ($query) => $query->where('user_id', $user->id))
            ->orderBy('property_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * Rooms the words name, by room name ("Room 3", "3", "បន្ទប់៣") or by tenant; a property name narrows them.
     *
     * @param  Collection<int, RentalRoom>  $rooms
     * @return Collection<int, RentalRoom>
     */
    private function roomsNamed(Collection $rooms, string $who): Collection
    {
        $words = $this->normal($who);
        $property = $rooms->map(fn (RentalRoom $room): string => $this->normal($room->property->name))
            ->unique()
            ->filter(fn (string $name): bool => $name !== '' && str_contains(" {$words} ", " {$name} "))
            ->sortByDesc(fn (string $name): int => mb_strlen($name))
            ->first();
        if ($property !== null) {
            $rooms = $rooms->filter(fn (RentalRoom $room): bool => $this->normal($room->property->name) === $property);
            $words = trim((string) preg_replace('/\s+/u', ' ', str_replace($property, ' ', $words)));
        }
        $roomKey = $this->withoutRoomWords($words);
        if ($roomKey === '') {
            return collect();
        }

        return $rooms->filter(function (RentalRoom $room) use ($words, $roomKey): bool {
            if ($this->withoutRoomWords($this->normal($room->name)) === $roomKey) {
                return true;
            }
            $tenant = $room->currentTenant?->name;
            if ($tenant === null) {
                return false;
            }
            $tenantWords = $this->normal($tenant);

            return $tenantWords === $words || (mb_strlen($words) >= 2 && in_array($words, explode(' ', $tenantWords), true));
        })->values();
    }

    /**
     * Rooms whose tenant the bank names. Banks write names in capitals and in either order, so
     * "SOK DARA" is paid by Dara, Sok Dara or Dara Sok. The closest names win.
     *
     * @param  Collection<int, RentalRoom>  $rooms
     * @return Collection<int, RentalRoom>
     */
    private function roomsPaidBy(Collection $rooms, string $payer): Collection
    {
        $payerWords = array_filter(explode(' ', $this->normal($payer)), fn (string $word): bool => mb_strlen($word) >= 2);
        $scores = $rooms->mapWithKeys(function (RentalRoom $room) use ($payerWords): array {
            $tenantWords = array_filter(explode(' ', $this->normal((string) $room->currentTenant?->name)), fn (string $word): bool => mb_strlen($word) >= 2);
            $matches = count(array_intersect($tenantWords, $payerWords));

            return [$room->id => $tenantWords !== [] && $matches === count($tenantWords) ? $matches : 0];
        })->filter();
        if ($scores->isEmpty()) {
            return collect();
        }
        $best = $scores->max();

        return $rooms->filter(fn (RentalRoom $room): bool => ($scores[$room->id] ?? 0) === $best)->values();
    }

    /**
     * "Room 3 paid 50", "Dara paid", "បន្ទប់ 3 បង់ 50$", one line.
     *
     * @return array{who: string, amount: float|null, currency: string|null, days_ago: int}|null
     */
    private function readPaidMessage(string $text): ?array
    {
        $line = trim(strtr($text, self::KHMER_DIGITS));
        if ($line === '' || preg_match('/\R/u', $line) === 1) {
            return null;
        }
        $pattern = '/^(?<who>.+?)\s*(?:(?<![\p{L}\p{M}])(?:has\s+)?(?:paid|pays|pay)(?![\p{L}\p{M}])|បានបង់ប្រាក់|បានបង់|បង់ប្រាក់|បង់)\s*(?<rest>.*)$/iu';
        if (preg_match($pattern, $line, $matches) !== 1) {
            return null;
        }
        $who = trim($matches['who']);
        $rest = trim($matches['rest']);
        if ($who === '') {
            return null;
        }

        $entry = $rest === '' ? null : ($this->parser->parse($rest)[0] ?? null);
        $full = $entry === null || $entry['amount'] === null || in_array(mb_strtolower($rest), self::FULL_WORDS, true);

        return [
            'who' => $who,
            'amount' => $full ? null : (float) $entry['amount'],
            'currency' => $full ? null : $entry['currency'],
            'days_ago' => $entry['days_ago'] ?? 0,
        ];
    }

    /**
     * A bank's payment message, such as ABA's "$50.00 paid by SOK DARA (*123) on Jan 05 … Trx. ID: 1736…".
     *
     * @return array{amount: float, currency: string, payer: string|null, trx: string|null}|null
     */
    private function readBankMessage(string $text): ?array
    {
        $plain = strtr($text, self::KHMER_DIGITS);
        if (preg_match('/(?<![\p{L}])(?:paid\s+by|received|from|sender|ABA|KHQR|PayWay|Bakong|ACLEDA|Wing|trx)(?![\p{L}])/iu', $plain) !== 1) {
            return null;
        }
        $number = '\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?';
        if (preg_match('/(?<code>\$|៛|USD|KHR)\s?(?<amount>'.$number.')/iu', $plain, $money) !== 1
            && preg_match('/(?<amount>'.$number.')\s?(?<code>USD|KHR|riels?|៛|\$)(?![\p{L}])/iu', $plain, $money) !== 1) {
            return null;
        }
        $amount = (float) str_replace(',', '', $money['amount']);
        if ($amount <= 0) {
            return null;
        }

        $payer = null;
        if (preg_match('/(?:paid\s+by|received\s+from|from|sender\s*:?)\s+(?<name>[\p{L}\p{M}][\p{L}\p{M} .\'-]*?)\s*(?=\(|,|\n|\.\s|\.$| on | via | at | to |$)/iu', $plain, $name) === 1) {
            $payer = trim($name['name'], ' .');
        }
        $trx = preg_match('/(?:trx\.?\s*id|transaction\s*id|ref(?:erence)?\.?\s*(?:no\.?|id)?)\s*[:#.]?\s*(?<id>[A-Za-z0-9-]{5,})/iu', $plain, $id) === 1
            ? $id['id']
            : null;

        return [
            'amount' => $amount,
            'currency' => in_array(strtolower($money['code']), ['$', 'usd'], true) ? 'USD' : 'KHR',
            'payer' => $payer !== '' ? $payer : null,
            'trx' => $trx,
        ];
    }

    /** The property's own account for rent, else the one its rent last went into, else one in the bill's currency. */
    private function chooseAccount(User $user, RentalRoom $room, Currency $currency): ?FinancialAccount
    {
        $accounts = $this->expenses->usableAccounts($user);
        $lastUsed = RentalPayment::query()
            ->whereHas('bill.room', fn ($query) => $query->where('property_id', $room->property_id))
            ->latest('id')
            ->value('account_id');
        foreach (array_filter([$room->property->account_id, $lastUsed]) as $accountId) {
            $account = $accounts->firstWhere('id', $accountId);
            if ($account !== null) {
                return $account;
            }
        }

        return $accounts->firstWhere('currency_id', $currency->id) ?? $accounts->first();
    }

    private function mentionsRoom(string $who): bool
    {
        return preg_match('/(?<![\p{L}])(?:room|rm)(?![\p{L}])|បន្ទប់/iu', strtr($who, self::KHMER_DIGITS)) === 1
            || preg_match('/(?<![\p{L}])room\d/iu', $who) === 1;
    }

    /** Lower case, western digits, and only letters and numbers, one space apart. */
    private function normal(string $text): string
    {
        $text = mb_strtolower(strtr($text, self::KHMER_DIGITS));
        $text = (string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function withoutRoomWords(string $normal): string
    {
        $text = (string) preg_replace('/(?<![\p{L}\p{M}])(?:room|rm)(?=\s|\d|$)|បន្ទប់/u', ' ', $normal);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function trxNote(string $trx): string
    {
        return 'Trx. ID '.$trx;
    }

    /** Today where the owner lives, or the day a forwarded message was sent. */
    private function day(User $user, ?int $sentAt = null, int $daysAgo = 0): string
    {
        $timezone = $user->timezone();
        $day = $sentAt !== null ? CarbonImmutable::createFromTimestamp($sentAt, $timezone) : CarbonImmutable::now($timezone);

        return $day->subDays($daysAgo)->toDateString();
    }

    private function currencyByCode(User $user, ?string $code): ?Currency
    {
        return $code === null ? null : Currency::query()->where('user_id', $user->id)->where('code', $code)->first();
    }

    /** The picture in a data URL, as bytes. */
    private function picture(?string $dataUrl): ?string
    {
        if ($dataUrl === null || preg_match('/\Adata:image\/(?:png|jpeg|webp);base64,(?<data>.+)\z/s', $dataUrl, $matches) !== 1) {
            return null;
        }
        $bytes = base64_decode($matches['data'], true);

        return $bytes === false ? null : $bytes;
    }

    /** Such as $50.00 or 200,000៛. */
    private function money(float $amount, ?Currency $currency, ?string $code = null): string
    {
        $decimals = (int) ($currency?->decimal_places ?? ($code === 'KHR' ? 0 : 2));
        $symbol = $currency?->symbol ?: ($currency?->code ?? ($code === 'USD' ? '$' : ($code === 'KHR' ? '៛' : (string) $code)));
        $shown = number_format(abs($amount), $decimals);

        return $symbol === '$' ? '$'.$shown : $shown.$symbol;
    }

    private function month(CarbonInterface $period, bool $khmer): string
    {
        return $khmer ? self::KHMER_MONTHS[$period->month - 1].' '.$period->year : $period->format('F Y');
    }

    private function date(CarbonInterface $date, bool $khmer): string
    {
        return $khmer ? $date->day.' '.self::KHMER_MONTHS[$date->month - 1].' '.$date->year : $date->format('j M Y');
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param  list<list<array{text: string, callback_data: string}>>|null  $buttons */
    private function reply(string $text, ?array $buttons = null): TelegramReply
    {
        return new TelegramReply($text, $buttons);
    }

    /** @return array{answer: string, replies: list<TelegramReply>, done: bool} */
    private function answer(string $text, bool $done): array
    {
        return ['answer' => $text, 'replies' => [], 'done' => $done];
    }
}
