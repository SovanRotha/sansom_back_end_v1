<?php

namespace Tests\Feature;

use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.frontend_url' => 'https://sansom.test', 'services.telegram.bot_token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    public function test_a_reset_link_to_the_website_is_emailed(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'dara@example.com']);

        $this->postJson('/api/forgot-password', ['email' => 'dara@example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'If an account uses that email, we sent a link to reset the password.');

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $url = $notification->toMail($user)->actionUrl;

            return $url === 'https://sansom.test/?reset='.$notification->token.'&email=dara%40example.com';
        });
        Http::assertNothingSent();
    }

    public function test_an_unknown_or_blocked_email_gets_the_same_answer_and_nothing_is_sent(): void
    {
        Notification::fake();
        $blocked = User::factory()->create(['email' => 'blocked@example.com', 'blocked_at' => now()]);

        foreach (['nobody@example.com', 'blocked@example.com'] as $email) {
            $this->postJson('/api/forgot-password', ['email' => $email])
                ->assertOk()
                ->assertJsonPath('message', 'If an account uses that email, we sent a link to reset the password.');
        }

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $blocked->email]);
    }

    public function test_the_link_also_goes_to_a_linked_telegram_chat_even_if_email_fails(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $user = User::factory()->create(['email' => 'dara@example.com']);
        NotificationPreference::query()->create(['user_id' => $user->id, 'telegram_enabled' => true, 'telegram_chat_id' => '100']);

        $this->postJson('/api/forgot-password', ['email' => 'dara@example.com'])->assertOk();

        Http::assertSent(function (Request $request): bool {
            $button = $request['reply_markup']['inline_keyboard'][0][0] ?? [];

            return $request['chat_id'] === '100'
                && str_contains($request['text'], 'Reset your Sansom password')
                && str_starts_with($button['url'] ?? '', 'https://sansom.test/?reset=')
                && str_ends_with($button['url'], '&email=dara%40example.com');
        });
    }

    public function test_a_valid_link_sets_the_new_password_signs_out_other_devices_and_signs_in(): void
    {
        $user = User::factory()->create(['email' => 'dara@example.com', 'password' => 'old-password']);
        $oldToken = $user->createToken('api-token')->plainTextToken;
        $resetToken = Password::broker()->createToken($user);

        $response = $this->postJson('/api/reset-password', [
            'token' => $resetToken,
            'email' => 'dara@example.com',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonStructure(['data' => ['user', 'token', 'token_type']]);
        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
        $this->assertNull(PersonalAccessToken::findToken($oldToken));
        $this->assertNotNull(PersonalAccessToken::findToken($response->json('data.token')));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'dara@example.com']);

        // The link works only once.
        $this->postJson('/api/reset-password', [
            'token' => $resetToken,
            'email' => 'dara@example.com',
            'password' => 'another-password',
            'password_confirmation' => 'another-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_a_wrong_token_or_another_persons_email_is_refused(): void
    {
        $user = User::factory()->create(['email' => 'dara@example.com', 'password' => 'old-password']);
        User::factory()->create(['email' => 'vanna@example.com']);
        $resetToken = Password::broker()->createToken($user);

        foreach ([['wrong-token', 'dara@example.com'], [$resetToken, 'vanna@example.com']] as [$token, $email]) {
            $this->postJson('/api/reset-password', [
                'token' => $token,
                'email' => $email,
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])->assertUnprocessable()->assertJsonPath('errors.email.0', 'This reset link is wrong or has expired. Ask for a new one.');
        }

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_asking_for_links_is_rate_limited(): void
    {
        Notification::fake();

        for ($try = 0; $try < 5; $try++) {
            $this->postJson('/api/forgot-password', ['email' => "person{$try}@example.com"])->assertOk();
        }

        $this->postJson('/api/forgot-password', ['email' => 'person9@example.com'])->assertTooManyRequests();
    }

    public function test_signing_in_without_remember_me_ends_after_twelve_hours(): void
    {
        $user = User::factory()->create(['password' => 'password123']);

        $short = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password123', 'remember' => false])->assertOk();
        $remembered = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password123', 'remember' => true])->assertOk();
        $unsaid = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password123'])->assertOk();

        $expiry = fn ($response) => PersonalAccessToken::findToken($response->json('data.token'))->expires_at;
        $this->assertEqualsWithDelta(now()->addHours(12)->timestamp, $expiry($short)->timestamp, 5);
        $this->assertNull($expiry($remembered));
        $this->assertNull($expiry($unsaid));

        $this->app['auth']->forgetGuards();
        $this->travel(13)->hours();
        $this->withToken($short->json('data.token'))->getJson('/api/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($remembered->json('data.token'))->getJson('/api/me')->assertOk();
    }
}
