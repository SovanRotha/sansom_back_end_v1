<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\FinancialAccount;
use App\Models\FinancialInstitution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FinancialAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_financial_account_relates_to_institution_and_currency(): void
    {
        $institution = FinancialInstitution::query()->create([
            'name' => 'Test Bank',
            'code' => 'TEST',
        ]);
        $currency = Currency::query()->create([
            'code' => 'USD',
            'name' => 'US Dollar',
            'symbol' => '$',
            'decimal_places' => 2,
        ]);
        $account = FinancialAccount::query()->create([
            'institution_id' => $institution->id,
            'currency_id' => $currency->id,
            'name' => 'Checking',
            'account_type' => 'bank',
            'opening_balance' => '1000.5000',
            'opening_balance_date' => '2026-01-01',
        ]);

        $this->assertTrue($account->institution->is($institution));
        $this->assertTrue($account->currency->is($currency));
        $this->assertTrue($institution->financialAccounts->first()->is($account));
    }

    public function test_financial_routes_require_authentication(): void
    {
        $this->getJson('/api/financial-institutions')->assertUnauthorized();
        $this->getJson('/api/financial-accounts')->assertUnauthorized();
    }

    public function test_an_authenticated_user_can_create_a_financial_account(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $currency = Currency::query()->create([
            'code' => 'KHR',
            'name' => 'Cambodian Riel',
            'symbol' => '៛',
            'decimal_places' => 0,
        ]);

        $this->postJson('/api/financial-accounts', [
            'currency_id' => $currency->id,
            'name' => 'Cash',
            'account_type' => 'cash',
            'opening_balance' => 100,
            'opening_balance_date' => '2026-12-12',
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Cash')
            ->assertJsonPath('data.currency.code', 'KHR');
    }
}
