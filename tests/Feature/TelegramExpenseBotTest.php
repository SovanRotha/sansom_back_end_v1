<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\FinancialAccount;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TelegramExpenseBotTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT_ID = '5551234';

    private const SECRET = 'webhook-secret';

    private User $user;

    private Currency $usd;

    private FinancialAccount $wallet;

    private int $updateId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.webhook_secret' => self::SECRET]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->user = User::factory()->create();
        $this->usd = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);
        UserSetting::query()->create(['user_id' => $this->user->id, 'language' => 'en', 'timezone' => 'Asia/Phnom_Penh', 'default_currency_id' => $this->usd->id]);
        NotificationPreference::query()->create([
            'user_id' => $this->user->id,
            'telegram_enabled' => true,
            'telegram_chat_id' => self::CHAT_ID,
        ]);
        $this->wallet = $this->account($this->user, $this->usd, 'Wallet', '100');
    }

    public function test_a_link_opened_in_a_group_is_refused_and_still_works_in_a_private_chat(): void
    {
        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $link = $this->postJson('/api/telegram/connect')->json('data.bot_link');
        config(['services.telegram.bot_username' => 'sansom_bot']);
        $token = substr((string) $link, strpos((string) $link, 'start=') + 6);

        $this->sendFromChat('/start '.$token, chatId: '-100200', type: 'group', fromId: '777');

        $this->assertNull(NotificationPreference::query()->where('user_id', $other->id)->value('telegram_chat_id'));
        $this->assertStringContainsString('only connects in a private chat', $this->lastReply());

        $this->sendFromChat('/start '.$token, chatId: '777', fromId: '777', from: ['username' => 'dara_k', 'first_name' => 'Dara']);

        $preferences = NotificationPreference::query()->where('user_id', $other->id)->firstOrFail();
        $this->assertSame('777', $preferences->telegram_chat_id);
        $this->assertSame('@dara_k', $this->getJson('/api/notification-preferences')->json('data.telegram_account'));
        $this->assertTrue(Notification::query()->where('user_id', $other->id)->where('type', 'security')->where('message', 'like', '%@dara_k%')->exists());
    }

    public function test_alerts_are_not_sent_to_a_group_chat_linked_before_groups_were_refused(): void
    {
        NotificationPreference::query()->where('user_id', $this->user->id)->update(['telegram_chat_id' => '-100200']);

        app(NotificationService::class)->send($this->user->id, 'transaction', 'Expense recorded', 'Coffee of 2 was recorded.');

        Http::assertNothingSent();
        Sanctum::actingAs($this->user);
        $this->assertFalse($this->getJson('/api/notification-preferences')->json('data.telegram_linked'));
    }

    public function test_spending_sent_in_a_group_is_ignored(): void
    {
        $this->sendFromChat('coffee 2', chatId: '-100200', type: 'group', fromId: self::CHAT_ID);

        $this->assertSame(0, Transaction::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_message_records_an_expense_in_the_right_category_and_replies(): void
    {
        $food = $this->category($this->user, 'Food', 'utensils');
        $this->category($this->user, 'Transport', 'car');

        $this->send('កាហ្វេ 2.5')->assertOk();

        $transaction = Transaction::query()->sole();
        $this->assertSame([$this->wallet->id, $food->id, 'expense', '2.5000', 'កាហ្វេ'], [
            $transaction->account_id, $transaction->category_id, $transaction->type, $transaction->amount, $transaction->description,
        ]);
        $reply = $this->lastReply();
        $this->assertStringContainsString('Recorded $2.50 · 🍽️ Food', $reply);
        $this->assertStringContainsString('Wallet · left $97.50', $reply);
        $this->assertStringContainsString('/undo', $reply);
    }

    public function test_the_category_used_before_for_the_same_words_comes_first(): void
    {
        $this->category($this->user, 'Food', 'utensils');
        $treats = $this->category($this->user, 'Treats', 'gift');
        $this->createTransaction('coffee', $treats);

        $this->send('coffee 3');

        $this->assertSame($treats->id, Transaction::query()->latest('id')->value('category_id'));
    }

    public function test_riel_goes_to_a_riel_account_and_a_plain_big_number_counts_as_riel(): void
    {
        $khr = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'KHR', 'name' => 'Riel', 'symbol' => '៛', 'decimal_places' => 0]);
        $cash = $this->account($this->user, $khr, 'Cash', '50000');

        $this->send("ឡាន 10000៛\nបាយ 5000");

        $this->assertSame([$cash->id, $cash->id], Transaction::query()->orderBy('id')->pluck('account_id')->all());
        $this->assertStringContainsString('Recorded 10,000៛', $this->lastReply());
        $this->assertStringContainsString('Cash · left 35,000៛', $this->lastReply());
    }

    public function test_riel_is_converted_when_there_is_only_a_dollar_account(): void
    {
        Currency::query()->create(['user_id' => $this->user->id, 'code' => 'KHR', 'name' => 'Riel', 'symbol' => '៛', 'decimal_places' => 0]);
        ExchangeRate::query()->create(['base_code' => 'USD', 'target_code' => 'KHR', 'rate' => 4000, 'effective_date' => '2026-01-01', 'source' => 'test']);

        $this->send('taxi 10000៛');

        $transaction = Transaction::query()->sole();
        $this->assertSame([$this->wallet->id, '2.5000', $this->usd->id], [$transaction->account_id, $transaction->amount, $transaction->currency_id]);
        $this->assertStringContainsString('10,000៛ ≈ $2.50', $this->lastReply());
    }

    public function test_income_and_yesterday_are_understood(): void
    {
        $this->travelTo('2026-12-25 03:00:00');

        $this->send("+500 bonus\nyesterday lunch 4");

        [$bonus, $lunch] = Transaction::query()->orderBy('id')->get()->all();
        $this->assertSame('income', $bonus->type);
        $this->assertSame(['expense', '2026-12-24'], [$lunch->type, $lunch->transaction_date->toDateString()]);
        $this->assertStringContainsString('Income recorded $500.00', $this->lastReply());
    }

    public function test_spending_more_than_the_account_holds_is_not_recorded(): void
    {
        $this->send('phone 150');

        $this->assertSame(0, Transaction::query()->count());
        $this->assertStringContainsString('Not enough money in Wallet', $this->lastReply());
    }

    public function test_undo_removes_what_the_last_message_recorded(): void
    {
        $kept = $this->createTransaction('rent');
        $this->send("coffee 2\nlunch 4");

        $this->send('/undo');

        $this->assertSame([$kept->id], Transaction::query()->pluck('id')->all());
        $this->assertStringContainsString('Removed', $this->lastReply());

        $this->send('/undo');
        $this->assertStringContainsString('nothing to undo', $this->lastReply());
    }

    public function test_only_the_linked_persons_own_accounts_and_categories_are_used(): void
    {
        $stranger = User::factory()->create();
        $strangerUsd = Currency::query()->create(['user_id' => $stranger->id, 'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);
        $strangerAccount = $this->account($stranger, $strangerUsd, 'Stranger wallet', '1000');
        Transaction::query()->create(['user_id' => $stranger->id, 'account_id' => $strangerAccount->id, 'amount' => 1, 'currency_id' => $strangerUsd->id, 'transaction_date' => now(), 'description' => 'coffee', 'type' => 'expense', 'category_id' => $this->category($stranger, 'Food', 'utensils')->id]);
        $this->wallet->delete();

        $this->send('coffee 2');

        $this->assertSame(0, Transaction::query()->where('user_id', $this->user->id)->count());
        $this->assertSame(1, Transaction::query()->where('user_id', $stranger->id)->count());
        $this->assertStringContainsString('Add an account on the Sansom website first', $this->lastReply());
    }

    public function test_a_chat_that_is_not_linked_is_told_how_to_connect(): void
    {
        $this->sendFromChat('coffee 2', chatId: '999', fromId: '999');

        $this->assertSame(0, Transaction::query()->count());
        $this->assertStringContainsString('not connected to Sansom yet', $this->lastReply());
    }

    public function test_an_update_that_telegram_sends_twice_is_recorded_once(): void
    {
        $update = $this->update('coffee 2', self::CHAT_ID, 'private', self::CHAT_ID);

        $this->webhook($update)->assertOk();
        $this->webhook($update)->assertOk();

        $this->assertSame(1, Transaction::query()->count());
    }

    public function test_a_message_without_an_amount_gets_the_examples_in_khmer_for_a_khmer_user(): void
    {
        UserSetting::query()->where('user_id', $this->user->id)->update(['language' => 'km']);

        $this->send('សួស្តី');

        $this->assertSame(0, Transaction::query()->count());
        $this->assertStringContainsString('កាហ្វេ 2.5', $this->lastReply());
    }

    public function test_a_request_without_the_webhook_secret_is_refused(): void
    {
        $this->postJson('/api/telegram/webhook', $this->update('coffee 2', self::CHAT_ID, 'private', self::CHAT_ID))->assertForbidden();

        $this->assertSame(0, Transaction::query()->count());
    }

    private function send(string $text): TestResponse
    {
        return $this->sendFromChat($text, chatId: self::CHAT_ID, fromId: self::CHAT_ID);
    }

    /** @param  array<string, string>  $from */
    private function sendFromChat(string $text, string $chatId, string $type = 'private', ?string $fromId = null, array $from = []): TestResponse
    {
        return $this->webhook($this->update($text, $chatId, $type, $fromId ?? $chatId, $from));
    }

    /**
     * @param  array<string, string>  $from
     * @return array<string, mixed>
     */
    private function update(string $text, string $chatId, string $type, string $fromId, array $from = []): array
    {
        return [
            'update_id' => $this->updateId++,
            'message' => [
                'message_id' => 1,
                'text' => $text,
                'chat' => ['id' => (int) $chatId, 'type' => $type],
                'from' => ['id' => (int) $fromId, 'is_bot' => false, ...$from],
            ],
        ];
    }

    /** @param  array<string, mixed>  $update */
    private function webhook(array $update): TestResponse
    {
        return $this->postJson('/api/telegram/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET]);
    }

    private function lastReply(): string
    {
        $replies = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'));

        return (string) $replies->last()[0]['text'];
    }

    private function account(User $owner, Currency $currency, string $name, string $openingBalance): FinancialAccount
    {
        return FinancialAccount::query()->create([
            'user_id' => $owner->id,
            'currency_id' => $currency->id,
            'name' => $name,
            'account_type' => 'wallet',
            'opening_balance' => $openingBalance,
            'opening_balance_date' => '2026-01-01',
        ]);
    }

    private function category(User $owner, string $name, string $icon): TransactionCategory
    {
        return TransactionCategory::query()->create(['user_id' => $owner->id, 'name' => $name, 'icon' => $icon, 'type' => 'expense']);
    }

    private function createTransaction(string $description, ?TransactionCategory $category = null): Transaction
    {
        return Transaction::query()->create([
            'user_id' => $this->user->id,
            'account_id' => $this->wallet->id,
            'category_id' => $category?->id,
            'amount' => 1,
            'currency_id' => $this->usd->id,
            'transaction_date' => now(),
            'description' => $description,
            'type' => 'expense',
        ]);
    }
}
