<?php

namespace Tests\Unit;

use App\Services\TelegramExpenseParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TelegramExpenseParserTest extends TestCase
{
    /** @return array<string, array{string, float|null, string|null, string, string, int}> */
    public static function messages(): array
    {
        return [
            'khmer word and dollars' => ['កាហ្វេ 2.5', 2.5, null, 'កាហ្វេ', 'expense', 0],
            'riel sign after' => ['ឡាន 10000៛', 10000, 'KHR', 'ឡាន', 'expense', 0],
            'riel sign before, with commas' => ['៛10,000 taxi', 10000, 'KHR', 'taxi', 'expense', 0],
            'dollar sign' => ['lunch $3.75', 3.75, 'USD', 'lunch', 'expense', 0],
            'khmer digits and thousand word' => ['បាយ ៥ពាន់', 5000, null, 'បាយ', 'expense', 0],
            'ten thousand word with no space' => ['ផ្សារ២ម៉ឺនរៀល', 20000, 'KHR', 'ផ្សារ', 'expense', 0],
            'k for thousand' => ['grab 12k', 12000, null, 'grab', 'expense', 0],
            'comma as decimal point' => ['tea 1,5', 1.5, null, 'tea', 'expense', 0],
            'plus means income' => ['+500 bonus', 500, null, 'bonus', 'income', 0],
            'salary word means income' => ['ប្រាក់ខែ $800', 800, 'USD', 'ប្រាក់ខែ', 'income', 0],
            'yesterday' => ['ម្សិលមិញ ផ្សារ $12', 12, 'USD', 'ផ្សារ', 'expense', 1],
            'last number is the amount' => ['7-Eleven 3', 3, null, '7-Eleven', 'expense', 0],
            'word dollars' => ['book 4 dollars', 4, 'USD', 'book', 'expense', 0],
            'no amount' => ['hello there', null, null, 'hello there', 'expense', 0],
        ];
    }

    #[DataProvider('messages')]
    public function test_it_reads_the_amount_currency_and_words(string $message, ?float $amount, ?string $currency, string $description, string $type, int $daysAgo): void
    {
        $entry = (new TelegramExpenseParser)->parse($message)[0];

        $this->assertSame($amount, $entry['amount'] === null ? null : (float) $entry['amount']);
        $this->assertSame($currency, $entry['currency']);
        $this->assertSame($description, $entry['description']);
        $this->assertSame($type, $entry['type']);
        $this->assertSame($daysAgo, $entry['days_ago']);
    }

    public function test_each_line_is_its_own_entry_up_to_ten(): void
    {
        $entries = (new TelegramExpenseParser)->parse("coffee 2\n\n  lunch 5  \n".str_repeat("snack 1\n", 12));

        $this->assertCount(TelegramExpenseParser::MAX_LINES, $entries);
        $this->assertSame(['coffee', 'lunch'], [$entries[0]['description'], $entries[1]['description']]);
    }
}
