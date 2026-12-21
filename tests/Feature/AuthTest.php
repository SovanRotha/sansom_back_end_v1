<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_can_register_and_receive_a_token(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.user.email', 'test@example.com')
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonStructure(['data' => ['user', 'token', 'token_type']]);
        $this->assertSame(['KHR', 'USD'], Currency::query()->where('user_id', $response->json('data.user.id'))->orderBy('code')->pluck('code')->all());

        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $response->json('data.user.id'),
        ]);
    }

    public function test_a_user_can_login_and_receive_a_token(): void
    {
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'password' => 'password123',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password123',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonStructure(['data' => ['user', 'token', 'token_type']]);
    }

    public function test_login_returns_the_saved_profile_and_settings(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        $currency = Currency::query()->create([
            'user_id' => $user->id,
            'code' => 'USD',
            'name' => 'US Dollar',
            'symbol' => '$',
            'decimal_places' => 2,
        ]);
        $profile = UserProfile::query()->create(['user_id' => $user->id, 'phone_number' => '012345678']);
        $settings = UserSetting::query()->create(['user_id' => $user->id, 'default_currency_id' => $currency->id]);

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password123'])
            ->assertOk()
            ->assertJsonPath('data.user.profile.id', $profile->id)
            ->assertJsonPath('data.user.profile.phone_number', '012345678')
            ->assertJsonPath('data.user.settings.id', $settings->id);
    }

    public function test_api_resources_require_authentication(): void
    {
        $this->getJson('/api/admin/users')->assertUnauthorized();
        $this->getJson('/api/user-profiles')->assertUnauthorized();
    }

    public function test_an_authenticated_user_can_logout(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/logout')
            ->assertOk()
            ->assertJsonPath('message', 'Logged out successfully.');
    }
}
