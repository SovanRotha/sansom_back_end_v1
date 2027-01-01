<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\FinancialAccount;
use App\Models\NotificationPreference;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AppControls;
use App\Services\TelegramBot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class TelegramLoginTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT_ID = '555000111';

    private int $updateId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.bot_username' => 'sansom_bot']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    /** @return array{key: string, secret: string, code: string, url: string} */
    private function startOnWebsite(): array
    {
        return $this->withHeader('User-Agent', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 Chrome/140.0 Safari/537.36')
            ->postJson('/api/auth/telegram/start')->assertOk()->json('data');
    }

    private function telegramUser(string $chatId = self::CHAT_ID): array
    {
        return ['id' => (int) $chatId, 'first_name' => 'Dara', 'last_name' => 'Sok', 'username' => 'dara_sok', 'language_code' => 'en'];
    }

    private function openLinkInTelegram(string $key, string $chatId = self::CHAT_ID): void
    {
        app(TelegramBot::class)->handleUpdate(['update_id' => $this->updateId++, 'message' => [
            'message_id' => 1,
            'from' => $this->telegramUser($chatId),
            'chat' => ['id' => (int) $chatId, 'type' => 'private'],
            'text' => '/start login_'.$key,
        ]]);
    }

    private function tap(string $key, string $choice, string $chatId = self::CHAT_ID): void
    {
        app(TelegramBot::class)->handleUpdate(['update_id' => $this->updateId++, 'callback_query' => [
            'id' => 'cb'.$this->updateId,
            'from' => $this->telegramUser($chatId),
            'message' => ['message_id' => 2, 'chat' => ['id' => (int) $chatId, 'type' => 'private']],
            'data' => "tl:{$key}:{$choice}",
        ]]);
    }

    private function check(array $login, array $extra = []): TestResponse
    {
        return $this->postJson('/api/auth/telegram/check', ['key' => $login['key'], 'secret' => $login['secret'], ...$extra]);
    }

    public function test_the_website_gets_a_code_and_a_link_to_the_bot(): void
    {
        $login = $this->startOnWebsite();

        $this->assertMatchesRegularExpression('/^\d{4}$/', $login['code']);
        $this->assertSame('https://t.me/sansom_bot?start=login_'.$login['key'], $login['url']);
        $this->check($login)->assertOk()->assertJsonPath('data.status', 'pending');
    }

    public function test_a_connected_account_signs_in_with_one_tap_and_only_once(): void
    {
        $user = User::factory()->create(['name' => 'Dara Sok']);
        NotificationPreference::query()->create(['user_id' => $user->id, 'telegram_enabled' => true, 'telegram_chat_id' => self::CHAT_ID]);
        $login = $this->startOnWebsite();

        $this->openLinkInTelegram($login['key']);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'Chrome on macOS')
            && str_contains($request['text'], $login['code'])
            && str_contains($request['text'], 'Dara Sok')
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === "tl:{$login['key']}:y");
        $this->check($login)->assertJsonPath('data.status', 'pending');

        $this->tap($login['key'], 'y');
        $response = $this->check($login, ['remember' => false])->assertOk()
            ->assertJsonPath('data.status', 'signed_in')
            ->assertJsonPath('data.user.id', $user->id);
        $this->assertNotNull(PersonalAccessToken::findToken($response->json('data.token'))->expires_at);

        // A page that reloaded before the answer arrived can ask again for a short while, then never.
        $this->check($login)->assertJsonPath('data.status', 'signed_in')->assertJsonPath('data.user.id', $user->id);
        $this->travel(3)->minutes();
        $this->check($login)->assertJsonPath('data.status', 'expired');
    }

    public function test_no_in_telegram_signs_nobody_in(): void
    {
        $login = $this->startOnWebsite();
        $this->openLinkInTelegram($login['key']);
        $this->tap($login['key'], 'n');

        $this->check($login)->assertJsonPath('data.status', 'denied');
        $this->check($login)->assertJsonPath('data.status', 'expired');
    }

    public function test_only_the_browser_with_the_secret_and_the_chat_that_opened_the_link_count(): void
    {
        $user = User::factory()->create();
        NotificationPreference::query()->create(['user_id' => $user->id, 'telegram_enabled' => true, 'telegram_chat_id' => self::CHAT_ID]);
        $login = $this->startOnWebsite();
        $this->openLinkInTelegram($login['key']);

        // Someone else's chat cannot answer, and someone else's browser cannot collect.
        $this->tap($login['key'], 'y', '999888777');
        $this->check($login)->assertJsonPath('data.status', 'pending');
        $this->tap($login['key'], 'y');
        $this->check(['key' => $login['key'], 'secret' => 'guessed'])->assertJsonPath('data.status', 'expired');
        $this->check($login)->assertJsonPath('data.status', 'signed_in');
    }

    public function test_a_request_nobody_answers_expires(): void
    {
        $login = $this->startOnWebsite();

        $this->travel(6)->minutes();

        $this->check($login)->assertJsonPath('data.status', 'expired');
    }

    public function test_a_new_telegram_creates_an_account_that_can_use_the_bot_straight_away(): void
    {
        $login = $this->startOnWebsite();
        $this->openLinkInTelegram($login['key']);
        $this->tap($login['key'], 'y');
        $this->check($login)->assertJsonPath('data.status', 'needs_account')->assertJsonPath('data.name', 'Dara Sok');

        $this->postJson('/api/auth/telegram/finish', ['key' => $login['key'], 'secret' => $login['secret'], 'name' => 'Dara Sok', 'email' => 'dara@example.com'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'signed_in')
            ->assertJsonPath('data.user.email', 'dara@example.com');

        $user = User::query()->where('email', 'dara@example.com')->sole();
        $preference = $user->notificationPreference;
        $this->assertTrue($preference->telegram_enabled);
        $this->assertSame(self::CHAT_ID, $preference->telegram_chat_id);
        $this->assertSame('dara_sok', $preference->telegram_username);
        $this->assertSame(['KHR', 'USD'], Currency::query()->where('user_id', $user->id)->orderBy('code')->pluck('code')->all());

        // The bot records spending from that chat without connecting again.
        FinancialAccount::query()->create(['user_id' => $user->id, 'currency_id' => Currency::query()->where('user_id', $user->id)->where('code', 'USD')->value('id'), 'name' => 'Cash', 'account_type' => 'cash', 'opening_balance' => 100, 'opening_balance_date' => '2026-12-01']);
        app(TelegramBot::class)->handleUpdate(['update_id' => $this->updateId++, 'message' => [
            'message_id' => 3, 'from' => $this->telegramUser(), 'chat' => ['id' => (int) self::CHAT_ID, 'type' => 'private'], 'text' => 'coffee 2.5',
        ]]);
        $this->assertSame(1, Transaction::query()->where('user_id', $user->id)->count());
    }

    public function test_an_email_that_has_an_account_links_only_with_its_password(): void
    {
        $user = User::factory()->create(['email' => 'dara@example.com', 'password' => 'my-password']);
        $login = $this->startOnWebsite();
        $this->openLinkInTelegram($login['key']);
        $this->tap($login['key'], 'y');
        $finish = fn (array $extra) => $this->postJson('/api/auth/telegram/finish', ['key' => $login['key'], 'secret' => $login['secret'], 'name' => 'Dara', 'email' => 'Dara@Example.com', ...$extra]);

        $finish([])->assertOk()->assertJsonPath('data.status', 'needs_password');
        $finish(['password' => 'wrong-password'])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertNull($user->notificationPreference);

        $finish(['password' => 'my-password'])->assertOk()->assertJsonPath('data.user.id', $user->id);
        $this->assertSame(self::CHAT_ID, $user->fresh()->notificationPreference->telegram_chat_id);
        $this->assertSame(1, User::query()->count());
        $finish(['password' => 'my-password'])->assertUnprocessable()->assertJsonValidationErrors('telegram');
    }

    public function test_finishing_needs_a_confirmed_request_and_open_registration(): void
    {
        $login = $this->startOnWebsite();
        $body = ['key' => $login['key'], 'secret' => $login['secret'], 'name' => 'Dara', 'email' => 'dara@example.com'];

        // Not answered in Telegram yet.
        $this->postJson('/api/auth/telegram/finish', $body)->assertUnprocessable()->assertJsonValidationErrors('telegram');

        $this->openLinkInTelegram($login['key']);
        $this->tap($login['key'], 'y');
        app(AppControls::class)->update(['registration_enabled' => false]);
        $this->postJson('/api/auth/telegram/finish', $body)->assertForbidden();
        $this->assertSame(0, User::query()->count());
    }

    public function test_a_blocked_account_is_not_signed_in(): void
    {
        $user = User::factory()->create(['blocked_at' => now()]);
        NotificationPreference::query()->create(['user_id' => $user->id, 'telegram_enabled' => true, 'telegram_chat_id' => self::CHAT_ID]);
        $login = $this->startOnWebsite();
        $this->openLinkInTelegram($login['key']);
        $this->tap($login['key'], 'y');

        $this->check($login)->assertUnprocessable()->assertJsonValidationErrors('telegram');
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }
}
