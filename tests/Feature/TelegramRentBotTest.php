<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\FinancialAccount;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\RentalBill;
use App\Models\RentalPayment;
use App\Models\RentalRoom;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\RentReminders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TelegramRentBotTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT_ID = '5551234';

    private const SECRET = 'webhook-secret';

    /** A one-pixel PNG standing in for the owner's payment QR. */
    private const QR = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private User $user;

    private FinancialAccount $aba;

    private RentalRoom $room3;

    private RentalRoom $room4;

    private int $updateId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-02-10 09:00:00');
        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.webhook_secret' => self::SECRET]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        $usd = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);
        $khr = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'KHR', 'name' => 'Riel', 'symbol' => '៛', 'decimal_places' => 0]);
        ExchangeRate::query()->create(['base_code' => 'USD', 'target_code' => 'KHR', 'rate' => 4000, 'effective_date' => '2026-12-01']);
        UserSetting::query()->create(['user_id' => $this->user->id, 'language' => 'en', 'timezone' => 'Asia/Phnom_Penh', 'default_currency_id' => $usd->id]);
        NotificationPreference::query()->create(['user_id' => $this->user->id, 'telegram_enabled' => true, 'telegram_chat_id' => self::CHAT_ID]);
        $this->aba = FinancialAccount::query()->create([
            'user_id' => $this->user->id, 'currency_id' => $usd->id, 'name' => 'ABA', 'account_type' => 'bank', 'opening_balance' => 100, 'opening_balance_date' => '2026-12-01',
        ]);

        // Riverside: rent in dollars plus $5 Wi-Fi and 2,000៛ trash, so each month is $125.50 for Room 3 and $105.50 for Room 4.
        $propertyId = $this->postJson('/api/rental-properties', [
            'name' => 'Riverside', 'currency_id' => $usd->id, 'account_id' => $this->aba->id, 'utility_currency_id' => $khr->id,
            'electricity_rate' => 1000, 'water_rate' => 2500, 'payment_note' => 'ABA USD 000 111 222', 'payment_qr' => self::QR,
            'fees' => [['name' => 'Trash', 'amount' => 2000, 'currency_id' => $khr->id], ['name' => 'Wi-Fi', 'amount' => 5, 'currency_id' => $usd->id]],
        ])->assertCreated()->json('data.id');
        $this->room3 = $this->room($propertyId, 'Room 3', 120, 'Dara');
        $this->room4 = $this->room($propertyId, 'Room 4', 100, 'Vanna Chea');
        foreach ([[$this->room3, '2027-01'], [$this->room3, '2027-02'], [$this->room4, '2027-02']] as [$room, $period]) {
            $this->postJson('/api/rental-bills', ['room_id' => $room->id, 'period' => $period])->assertCreated();
        }
    }

    public function test_room_paid_pays_the_oldest_bill_first_and_sends_a_receipt_with_the_payment_qr(): void
    {
        $this->send('Room 3 paid 150')->assertOk();

        $this->assertSame([['2027-01', '125.5000'], ['2027-02', '24.5000']], $this->payments());
        $this->assertSame(
            [['income', $this->aba->id, '125.5000'], ['income', $this->aba->id, '24.5000']],
            Transaction::query()->orderBy('id')->get()->map(fn (Transaction $transaction): array => [$transaction->type, $transaction->account_id, $transaction->amount])->all(),
        );
        $confirmation = $this->messages()->last()['text'];
        $this->assertStringContainsString('Rent recorded: $150.00', $confirmation);
        $this->assertStringContainsString('January 2027 $125.50 · February 2027 $24.50', $confirmation);
        $this->assertStringContainsString('Into ABA · 10 Feb 2027', $confirmation);

        $receipt = $this->caption($this->photos()->sole());
        $this->assertStringContainsString('Received <b>$150.00</b>', $receipt);
        $this->assertStringContainsString('January 2027: $125.50 — paid in full ✓', $receipt);
        $this->assertStringContainsString('February 2027: $125.50 — paid $24.50, owes $101.00', $receipt);
        $this->assertStringContainsString('Still owed <b>$101.00</b> · please pay by 5 Feb 2027', $receipt);
        $this->assertStringContainsString('ABA USD 000 111 222', $receipt);

        // The bot's own answer says it, so no second message comes as an alert.
        $this->assertSame(0, Notification::query()->where('type', 'rent_payment')->count());

        $this->send('/undo');

        $this->assertSame(0, RentalPayment::query()->count());
        $this->assertSame(0, Transaction::query()->count());
        $this->assertStringContainsString('Rent · Riverside · Room 3 · January 2027', $this->messages()->last()['text']);
    }

    public function test_a_tenant_paid_with_no_amount_pays_everything_and_the_receipt_says_paid_in_full(): void
    {
        $this->send('Dara paid');

        $this->assertSame([['2027-01', '125.5000'], ['2027-02', '125.5000']], $this->payments());
        $this->assertCount(0, $this->photos());
        $this->assertStringContainsString('Paid in full. Thank you!', $this->messages()->last()['text']);
    }

    public function test_riel_is_worked_out_in_dollars_and_more_than_is_owed_is_refused(): void
    {
        $this->send('បន្ទប់ ៣ បង់ 200000');

        $this->assertSame([['2027-01', '50.0000']], $this->payments());
        $this->assertStringContainsString('200,000៛ ≈ $50.00', $this->messages()->get($this->messages()->count() - 1)['text']);

        $this->send('Room 4 paid 500');

        $this->assertCount(1, $this->payments());
        $this->assertStringContainsString('owes only <b>$105.50</b>', $this->messages()->last()['text']);
    }

    public function test_a_forwarded_aba_message_is_matched_to_the_tenant_and_recorded_once(): void
    {
        $aba = '$105.50 paid by CHEA VANNA (*123) on Feb 09, 08:15PM via ABA PAY at OWNER NAME. Trx. ID: 173645889900. APV: 123456.';
        $sentAt = strtotime('2027-02-09 13:15:00 UTC');

        $this->send($aba, forwardedAt: $sentAt);

        $payment = RentalPayment::query()->with('bill')->sole();
        $this->assertSame([$this->room4->id, '105.5000', '2027-02-09'], [$payment->bill->room_id, $payment->amount, $payment->paid_on->toDateString()]);
        $this->assertStringContainsString('Trx. ID 173645889900', $payment->notes);

        $this->send($aba, forwardedAt: $sentAt);

        $this->assertSame(1, RentalPayment::query()->count());
        $this->assertStringContainsString('already recorded', $this->messages()->last()['text']);
    }

    public function test_an_unknown_payer_is_asked_which_room_and_a_tap_records_it_once(): void
    {
        $this->send('$20.00 paid by SOMEONE ELSE (*999) on Feb 10 via ABA PAY. Trx. ID: 99887766', forwardedAt: now()->timestamp);

        $question = $this->messages()->last();
        $this->assertStringContainsString('$20.00 from SOMEONE ELSE — which room paid?', $question['text']);
        $buttons = collect($question['reply_markup']['inline_keyboard'])->flatten(1);
        $this->assertSame(['Room 3 · Dara · owes $251.00', 'Room 4 · Vanna Chea · owes $105.50', '✖️ Not rent'], $buttons->pluck('text')->all());
        $this->assertSame(0, RentalPayment::query()->count());

        $tap = $buttons->first()['callback_data'];
        $this->tap($tap);
        $this->tap($tap);

        $this->assertSame([['2027-01', '20.0000']], $this->payments());
        $this->assertCount(2, Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/editMessageReplyMarkup')));
    }

    public function test_a_late_rent_alert_has_a_paid_in_full_button_that_only_the_owner_can_use(): void
    {
        app(RentReminders::class)->remind();
        $january = RentalBill::query()->where('room_id', $this->room3->id)->orderBy('period')->firstOrFail();
        $alert = $this->messages()->first(fn (array $message): bool => str_contains($message['text'], 'January 2027'));
        $this->assertSame([[['text' => '✅ Paid in full $125.50', 'callback_data' => 'rf:'.$january->id]]], $alert['reply_markup']['inline_keyboard']);
        $this->assertStringContainsString('Send <code>Room 3 paid 50</code> here', $alert['text']);

        $this->tap('rf:'.$january->id, fromId: '999');
        $this->assertSame(0, RentalPayment::query()->count());

        $this->tap('rf:'.$january->id);
        $this->tap('rf:'.$january->id);

        $this->assertSame([['2027-01', '125.5000']], $this->payments());
    }

    public function test_an_owner_who_uses_khmer_gets_the_replies_and_receipt_in_khmer(): void
    {
        UserSetting::query()->where('user_id', $this->user->id)->update(['language' => 'km']);

        $this->send('បន្ទប់ ៣ បង់ 50');

        $this->assertStringContainsString('បានកត់ត្រាថ្លៃជួល៖ $50.00', $this->messages()->last()['text']);
        $receipt = $this->caption($this->photos()->sole());
        $this->assertStringContainsString('បង្កាន់ដៃបង់ប្រាក់', $receipt);
        $this->assertStringContainsString('មករា 2027: $125.50 — បានបង់ $50.00, នៅជំពាក់ $75.50', $receipt);
        $this->assertStringContainsString('សូមបង់ត្រឹម 5 មករា 2027', $receipt);
    }

    public function test_spending_and_unknown_rooms_are_not_taken_for_rent(): void
    {
        $this->send('coffee 2.5');
        $this->send('Room 9 paid 10');

        $this->assertSame(0, RentalPayment::query()->count());
        $this->assertSame(['expense', '2.5000'], [Transaction::query()->sole()->type, Transaction::query()->sole()->amount]);
        $this->assertStringContainsString('I can’t find “Room 9”. Your rooms: Room 3, Room 4', $this->messages()->last()['text']);
    }

    private function room(int $propertyId, string $name, float $rent, string $tenant): RentalRoom
    {
        $roomId = $this->postJson('/api/rental-rooms', ['property_id' => $propertyId, 'name' => $name, 'rent_amount' => $rent])->assertCreated()->json('data.id');
        $this->postJson('/api/rental-tenants', ['room_id' => $roomId, 'name' => $tenant, 'move_in_date' => '2026-12-01'])->assertCreated();

        return RentalRoom::query()->findOrFail($roomId);
    }

    /** @return list<array{0: string, 1: string}> Each payment's bill month and amount. */
    private function payments(): array
    {
        return RentalPayment::query()->with('bill')->orderBy('id')->get()
            ->map(fn (RentalPayment $payment): array => [$payment->bill->period->format('Y-m'), $payment->amount])
            ->all();
    }

    private function send(string $text, ?int $forwardedAt = null): TestResponse
    {
        $message = [
            'message_id' => $this->updateId,
            'text' => $text,
            'chat' => ['id' => (int) self::CHAT_ID, 'type' => 'private'],
            'from' => ['id' => (int) self::CHAT_ID, 'is_bot' => false],
        ];
        if ($forwardedAt !== null) {
            $message['forward_origin'] = ['type' => 'user', 'date' => $forwardedAt, 'sender_user' => ['id' => 42, 'is_bot' => true]];
        }

        return $this->webhook(['update_id' => $this->updateId++, 'message' => $message]);
    }

    private function tap(string $data, string $fromId = self::CHAT_ID): TestResponse
    {
        return $this->webhook([
            'update_id' => $this->updateId++,
            'callback_query' => [
                'id' => 'tap-'.$this->updateId,
                'from' => ['id' => (int) $fromId, 'is_bot' => false],
                'data' => $data,
                'message' => ['message_id' => 77, 'chat' => ['id' => (int) self::CHAT_ID, 'type' => 'private']],
            ],
        ]);
    }

    /** @param  array<string, mixed>  $update */
    private function webhook(array $update): TestResponse
    {
        return $this->postJson('/api/telegram/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function messages(): Collection
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'))
            ->map(fn (array $pair): array => $pair[0]->data())
            ->values();
    }

    /** @return Collection<int, Request> */
    private function photos(): Collection
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendPhoto'))
            ->map(fn (array $pair): Request => $pair[0])
            ->values();
    }

    private function caption(Request $request): string
    {
        return (string) collect($request->data())->firstWhere('name', 'caption')['contents'];
    }
}
