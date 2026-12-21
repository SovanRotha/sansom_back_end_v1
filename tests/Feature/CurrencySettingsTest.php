<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CurrencySettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_exchange_rates_and_user_settings_relate_to_currencies(): void
    {
        $user = User::factory()->create();
        $usd = Currency::query()->create([
            'user_id' => $user->id,
            'code' => 'USD',
            'name' => 'US Dollar',
            'symbol' => '$',
            'decimal_places' => 2,
        ]);
        $khr = Currency::query()->create([
            'user_id' => $user->id,
            'code' => 'KHR',
            'name' => 'Cambodian Riel',
            'symbol' => '៛',
            'decimal_places' => 0,
        ]);
        $rate = ExchangeRate::query()->create([
            'base_code' => 'USD',
            'target_code' => 'KHR',
            'rate' => '4100.00000000',
            'effective_date' => '2026-12-12',
        ]);
        $settings = UserSetting::query()->create([
            'user_id' => $user->id,
            'default_currency_id' => $usd->id,
        ]);

        $this->assertTrue($rate->baseCurrency->is($usd));
        $this->assertTrue($rate->targetCurrency->is($khr));
        $this->assertTrue($settings->defaultCurrency->is($usd));
        $this->assertTrue($user->settings->is($settings));
    }

    public function test_currency_routes_require_authentication(): void
    {
        $this->getJson('/api/currencies')->assertUnauthorized();
        $this->getJson('/api/exchange-rates')->assertUnauthorized();
        $this->getJson('/api/user-settings')->assertUnauthorized();
    }

    public function test_an_authenticated_user_can_create_user_settings(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $currency = Currency::query()->create([
            'code' => 'USD',
            'name' => 'US Dollar',
            'symbol' => '$',
            'decimal_places' => 2,
        ]);

        $this->postJson('/api/user-settings', [
            'user_id' => $user->id,
            'default_currency_id' => $currency->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.language', 'en')
            ->assertJsonPath('data.theme', 'dark')
            ->assertJsonPath('data.default_currency.code', 'USD');
    }

    public function test_a_user_can_create_a_currency_with_a_lowercase_code(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/currencies', [
            'code' => 'khr',
            'name' => 'Cambodian Riel',
            'symbol' => '៛',
            'decimal_places' => 0,
        ])->assertCreated()->assertJsonPath('data.code', 'KHR');

        $this->postJson('/api/currencies', [
            'code' => 'khr',
            'name' => 'Riel again',
            'symbol' => '៛',
            'decimal_places' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_a_currency_in_use_is_kept_when_a_user_tries_to_delete_it(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $currency = Currency::query()->create([
            'code' => 'USD',
            'name' => 'US Dollar',
            'symbol' => '$',
            'decimal_places' => 2,
        ]);
        UserSetting::query()->create([
            'user_id' => $user->id,
            'default_currency_id' => $currency->id,
        ]);

        $this->deleteJson("/api/currencies/{$currency->id}")
            ->assertConflict()
            ->assertJsonPath('message', 'This currency is used by your accounts or other records, so it cannot be deleted. Edit it instead, or turn off Active.');

        $this->assertModelExists($currency);
    }
}
