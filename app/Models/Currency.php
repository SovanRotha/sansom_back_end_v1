<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A currency someone uses for their own records. Nobody else sees it.
 */
#[Fillable(['user_id', 'code', 'name', 'symbol', 'decimal_places', 'is_active'])]
class Currency extends Model
{
    use BelongsToOwner;

    /** What everyone starts with, so a new person can add an account straight away. */
    public const array STARTERS = [
        ['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2],
        ['code' => 'KHR', 'name' => 'Cambodian Riel', 'symbol' => '៛', 'decimal_places' => 0],
    ];

    protected function casts(): array
    {
        return [
            'decimal_places' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public static function giveStartersTo(User $user): void
    {
        foreach (self::STARTERS as $currency) {
            self::query()->create([...$currency, 'user_id' => $user->id]);
        }
    }

    /**
     * The name, symbol and decimal places of a real currency code, or null for a code that does not exist.
     *
     * @return array{code: string, name: string, symbol: string, decimal_places: int}|null
     */
    public static function details(string $code): ?array
    {
        $code = self::normalCode($code);
        foreach (self::STARTERS as $starter) {
            if ($starter['code'] === $code) {
                return $starter;
            }
        }
        $bundle = \ResourceBundle::create('en', 'ICUDATA-curr');
        $names = $bundle?->get('Currencies');
        $known = preg_match('/^[A-Z]{3}$/', $code) === 1 ? $names?->get($code) : null;
        if (! $known instanceof \ResourceBundle) {
            return null;
        }
        $format = new \NumberFormatter("en@currency={$code}", \NumberFormatter::CURRENCY);

        return [
            'code' => $code,
            'name' => (string) $known->get(1),
            // The short sign people write, such as ฿ for THB, when there is one.
            'symbol' => $bundle?->get('Currencies%narrow')?->get($code) ?? $format->getSymbol(\NumberFormatter::CURRENCY_SYMBOL),
            'decimal_places' => $format->getAttribute(\NumberFormatter::FRACTION_DIGITS),
        ];
    }

    /** The code as FastForex and the saved exchange rates use it. */
    public static function normalCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function financialAccounts(): HasMany
    {
        return $this->hasMany(FinancialAccount::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function budgets(): HasMany
    {
        return $this->hasMany(Budget::class);
    }

    public function goals(): HasMany
    {
        return $this->hasMany(Goal::class);
    }
}
