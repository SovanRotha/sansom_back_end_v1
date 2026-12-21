<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\User;
use App\Services\AccountBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExchangeRateTest extends TestCase
{
    use RefreshDatabase;

    private Currency $usd;

    private Currency $khr;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.fastforex.api_key' => 'test-key']);
        Http::preventStrayRequests();
        $this->person = User::factory()->create();
        $this->usd = Currency::query()->create(['user_id' => $this->person->id, 'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);
        $this->khr = Currency::query()->create(['user_id' => $this->person->id, 'code' => 'KHR', 'name' => 'Riel', 'symbol' => '៛', 'decimal_places' => 0]);
    }

    public function test_the_list_gets_todays_rates_from_the_api_once(): void
    {
        Currency::query()->create(['user_id' => $this->person->id, 'code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'decimal_places' => 2]);
        $this->fakeRates(['KHR' => 4000, 'EUR' => 0.8, 'JPY' => 150]);
        Sanctum::actingAs($this->person);

        $this->getJson('/api/exchange-rates')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/exchange-rates')->assertOk()->assertJsonCount(3, 'data');

        Http::assertSentCount(1);
        $this->assertDatabaseHas('exchange_rates', ['base_code' => 'USD', 'target_code' => 'KHR', 'rate' => 4000, 'source' => 'FastForex']);
        $balances = app(AccountBalanceService::class);
        $today = CarbonImmutable::today();
        $euro = Currency::query()->where('code', 'EUR')->value('id');
        $this->assertEqualsWithDelta(5000, $balances->exchangeRate($euro, $this->khr->id, $today), 0.001);
        $this->assertEqualsWithDelta(1 / 4000, $balances->exchangeRate($this->khr->id, $this->usd->id, $today), 0.0000001);
        // A day before the first saved rate uses that first rate.
        $this->assertEqualsWithDelta(4000, $balances->exchangeRate($this->usd->id, $this->khr->id, $today->subMonth()), 0.001);
    }

    public function test_opening_the_rates_page_updates_todays_saved_rate(): void
    {
        $this->rate(3900, today()->toDateString());
        $this->rate(3800, today()->subDay()->toDateString());
        $this->fakeRates(['KHR' => 4010]);
        Sanctum::actingAs($this->person);

        $this->getJson('/api/exchange-rates/usd')->assertOk()->assertJsonPath('meta.source', 'FastForex');

        $this->assertDatabaseCount('exchange_rates', 2);
        $this->assertDatabaseHas('exchange_rates', ['rate' => 4010]);
        $this->assertDatabaseHas('exchange_rates', ['rate' => 3800]);
    }

    public function test_the_last_saved_rates_stay_when_the_api_does_not_answer(): void
    {
        $this->rate(3900, today()->subDay()->toDateString());
        Http::fake(['https://api.fastforex.io/*' => Http::response([], 500)]);
        Sanctum::actingAs($this->person);

        $this->getJson('/api/exchange-rates')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/exchange-rates')->assertOk()->assertJsonCount(1, 'data');

        Http::assertSentCount(1);
        $this->artisan('exchange-rates:update')->assertFailed();
    }

    public function test_the_daily_command_saves_the_rates(): void
    {
        $this->fakeRates(['KHR' => 4000]);

        $this->artisan('exchange-rates:update')->assertSuccessful();

        $this->assertDatabaseCount('exchange_rates', 1);
    }

    public function test_nobody_can_enter_change_or_delete_a_rate(): void
    {
        $rate = $this->rate(4000, '2026-12-01');
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/exchange-rates', ['rate' => 1])->assertMethodNotAllowed();
        $this->patchJson("/api/exchange-rates/{$rate->id}", ['rate' => 1])->assertMethodNotAllowed();
        $this->deleteJson("/api/exchange-rates/{$rate->id}")->assertMethodNotAllowed();

        $this->assertDatabaseHas('exchange_rates', ['id' => $rate->id, 'rate' => 4000]);
    }

    /** @param  array<string, float|int>  $rates */
    private function fakeRates(array $rates): void
    {
        Http::fake(['https://api.fastforex.io/fetch-all*' => Http::response(['base' => 'USD', 'results' => $rates, 'updated' => '2026-12-20 00:00:00'])]);
    }

    private function rate(float $rate, string $date): ExchangeRate
    {
        return ExchangeRate::query()->create(['base_code' => 'USD', 'target_code' => 'KHR', 'rate' => $rate, 'effective_date' => $date]);
    }
}
