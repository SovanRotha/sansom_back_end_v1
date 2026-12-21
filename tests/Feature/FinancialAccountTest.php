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

    public function test_a_new_bank_and_currency_can_be_added_while_adding_an_account(): void
    {
        Sanctum::actingAs($user = User::factory()->create());
        $account = ['name' => 'Travel', 'account_type' => 'bank', 'opening_balance_date' => '2026-12-12'];

        $this->postJson('/api/financial-accounts', [...$account, 'institution_id' => 'new', 'institution_name' => ' Wing Bank ', 'currency_code' => 'eur'])
            ->assertCreated()
            ->assertJsonPath('data.institution.name', 'Wing Bank')
            ->assertJsonPath('data.currency.name', 'Euro')
            ->assertJsonPath('data.currency.symbol', '€')
            ->assertJsonPath('data.currency_code', 'EUR');
        $this->assertDatabaseHas('financial_institutions', ['name' => 'Wing Bank', 'user_id' => $user->id]);
        $this->assertDatabaseHas('currencies', ['code' => 'EUR', 'user_id' => $user->id]);

        // The same bank and currency again are reused, not added twice.
        $second = $this->postJson('/api/financial-accounts', [...$account, 'institution_id' => 'new', 'institution_name' => 'wing bank', 'currency_code' => 'EUR'])
            ->assertCreated();
        $this->assertDatabaseCount('financial_institutions', 1);
        $this->assertDatabaseCount('currencies', 1);

        $this->patchJson("/api/financial-accounts/{$second->json('data.id')}", ['currency_code' => 'KHR'])
            ->assertOk()->assertJsonPath('data.currency.name', 'Cambodian Riel')->assertJsonPath('data.currency.decimal_places', 0);
        $this->patchJson("/api/financial-accounts/{$second->json('data.id')}", ['currency_code' => 'THB'])
            ->assertOk()->assertJsonPath('data.currency.name', 'Thai Baht')->assertJsonPath('data.currency.symbol', '฿');
    }

    public function test_a_new_bank_needs_a_name_and_a_currency_must_be_real(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/financial-accounts', ['name' => 'Cash', 'account_type' => 'cash', 'opening_balance_date' => '2026-12-12', 'institution_id' => 'new', 'currency_code' => 'KHM'])
            ->assertJsonValidationErrors(['institution_name', 'currency_code']);
        $this->postJson('/api/financial-accounts', ['name' => 'Cash', 'account_type' => 'cash', 'opening_balance_date' => '2026-12-12'])
            ->assertJsonValidationErrors(['currency_id']);
        $this->assertDatabaseCount('financial_institutions', 0);
        $this->assertDatabaseCount('currencies', 0);
    }
}
