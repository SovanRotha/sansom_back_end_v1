<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\User;
use App\Services\AppControls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class GoogleSignInTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'sansom-web.apps.googleusercontent.com';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google.client_id' => self::CLIENT_ID]);
        Http::preventStrayRequests();
    }

    /** What Google's token check answers for a token; change any part to make it wrong. */
    private function googleSays(array $changes = [], int $status = 200): void
    {
        Http::fake(['https://oauth2.googleapis.com/tokeninfo*' => Http::response(array_merge([
            'iss' => 'https://accounts.google.com',
            'aud' => self::CLIENT_ID,
            'sub' => '1122334455',
            'email' => 'Dara@Gmail.com',
            'email_verified' => 'true',
            'name' => 'Dara Sok',
            'exp' => (string) (time() + 3600),
        ], $changes), $status)]);
    }

    public function test_a_first_google_sign_in_creates_the_account(): void
    {
        $this->googleSays();

        $response = $this->postJson('/api/auth/google', ['credential' => 'google-token']);

        $response->assertCreated()
            ->assertJsonPath('data.user.email', 'dara@gmail.com')
            ->assertJsonPath('data.user.name', 'Dara Sok')
            ->assertJsonMissingPath('data.user.google_id')
            ->assertJsonStructure(['data' => ['user', 'token', 'token_type']]);
        $user = User::query()->sole();
        $this->assertSame('1122334455', $user->google_id);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame(['KHR', 'USD'], Currency::query()->where('user_id', $user->id)->orderBy('code')->pluck('code')->all());
        Http::assertSent(fn (Request $request): bool => $request['id_token'] === 'google-token');
    }

    public function test_an_existing_account_with_the_same_email_is_linked_and_keeps_its_password(): void
    {
        $this->googleSays();
        $user = User::factory()->create(['email' => 'dara@gmail.com', 'password' => 'my-password']);

        $this->postJson('/api/auth/google', ['credential' => 'google-token'])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id);

        $this->assertSame('1122334455', $user->fresh()->google_id);
        $this->assertSame(1, User::query()->count());
        $this->postJson('/api/login', ['email' => 'dara@gmail.com', 'password' => 'my-password'])->assertOk();

        // Next time Google finds it by the linked account, even after the email changed in Sansom.
        $user->update(['email' => 'dara.new@example.com']);
        $this->postJson('/api/auth/google', ['credential' => 'google-token'])->assertOk()->assertJsonPath('data.user.id', $user->id);
    }

    public function test_tokens_google_does_not_vouch_for_are_refused(): void
    {
        $cases = [
            'made for another app' => [['aud' => 'someone-else.apps.googleusercontent.com'], 200],
            'unverified email' => [['email_verified' => 'false'], 200],
            'expired' => [['exp' => (string) (time() - 10)], 200],
            'wrong issuer' => [['iss' => 'https://evil.example'], 200],
            'rejected by Google' => [['error' => 'invalid_token'], 400],
        ];

        foreach ($cases as $case => [$changes, $status]) {
            $this->googleSays($changes, $status);
            $this->postJson('/api/auth/google', ['credential' => 'google-token'])
                ->assertUnprocessable()
                ->assertJsonPath('errors.credential.0', 'Google couldn’t confirm your account. Please try again.');
            $this->assertSame(0, User::query()->count(), $case);
        }
    }

    public function test_blocked_accounts_another_google_account_and_closed_registration_are_refused(): void
    {
        $this->googleSays();
        User::factory()->create(['email' => 'dara@gmail.com', 'blocked_at' => now()]);
        $this->postJson('/api/auth/google', ['credential' => 'google-token'])
            ->assertUnprocessable()->assertJsonPath('errors.credential.0', 'This account is blocked. Contact Sansom support.');

        User::query()->delete();
        User::factory()->create(['email' => 'dara@gmail.com', 'google_id' => '999']);
        $this->postJson('/api/auth/google', ['credential' => 'google-token'])
            ->assertUnprocessable()->assertJsonPath('errors.credential.0', 'This email is linked to another Google account. Sign in with your password instead.');

        User::query()->delete();
        app(AppControls::class)->update(['registration_enabled' => false]);
        $this->postJson('/api/auth/google', ['credential' => 'google-token'])->assertForbidden();
        $this->assertSame(0, User::query()->count());
    }

    public function test_remember_me_applies_and_it_needs_a_client_id(): void
    {
        $this->googleSays();
        $response = $this->postJson('/api/auth/google', ['credential' => 'google-token', 'remember' => false])->assertCreated();
        $this->assertNotNull(PersonalAccessToken::findToken($response->json('data.token'))->expires_at);

        config(['services.google.client_id' => null]);
        $this->postJson('/api/auth/google', ['credential' => 'google-token'])->assertStatus(503);
    }
}
