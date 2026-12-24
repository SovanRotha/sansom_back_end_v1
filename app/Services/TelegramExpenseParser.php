<?php

namespace App\Services;

/**
 * Reads what someone types to the bot, such as "កាហ្វេ 2.5", "ឡាន 10000៛", "+500 salary"
 * or "ម្សិលមិញ បាយ ៥ពាន់", one entry a line. It only reads; recording is done elsewhere.
 */
class TelegramExpenseParser
{
    public const MAX_LINES = 10;

    /** Said after a number, these multiply it: 5ពាន់ is 5,000 and 2ម៉ឺន is 20,000. */
    private const MULTIPLIERS = ['k' => 1_000, 'ពាន់' => 1_000, 'ម៉ឺន' => 10_000, 'សែន' => 100_000, 'លាន' => 1_000_000];

    private const CURRENCY_WORDS = [
        '$' => 'USD', 'usd' => 'USD', 'dollar' => 'USD', 'dollars' => 'USD', 'ដុល្លារ' => 'USD', 'ដុល្លា' => 'USD',
        '៛' => 'KHR', 'khr' => 'KHR', 'riel' => 'KHR', 'riels' => 'KHR', 'រៀល' => 'KHR',
    ];

    private const INCOME_WORDS = ['salary', 'income', 'bonus', 'wage', 'wages', 'ប្រាក់ខែ', 'ចំណូល', 'ប្រាក់រង្វាន់', 'បៀវត្ស', 'លុយចូល'];

    private const YESTERDAY_WORDS = ['yesterday', 'ម្សិលមិញ'];

    private const TODAY_WORDS = ['today', 'ថ្ងៃនេះ'];

    /**
     * @return list<array{line: string, amount: float|null, currency: string|null, description: string, type: string, days_ago: int}>
     *                                                                                                                                amount is null for a line with no amount in it.
     */
    public function parse(string $text): array
    {
        $lines = array_values(array_filter(
            array_map(fn (string $line): string => trim($line), preg_split('/\R/u', $text) ?: []),
            fn (string $line): bool => $line !== '',
        ));

        return array_map(fn (string $line): array => $this->parseLine($line), array_slice($lines, 0, self::MAX_LINES));
    }

    /** @return array{line: string, amount: float|null, currency: string|null, description: string, type: string, days_ago: int} */
    private function parseLine(string $line): array
    {
        $text = $this->westernDigits($line);
        $type = 'expense';
        if (preg_match('/^\s*\+/u', $text) === 1) {
            $type = 'income';
            $text = preg_replace('/^\s*\+/u', '', $text) ?? $text;
        }
        $text = preg_replace('/^\s*-(?=\s*[\d$៛])/u', '', $text) ?? $text;

        $daysAgo = 0;
        foreach (self::YESTERDAY_WORDS as $word) {
            if ($this->containsWord($text, $word)) {
                $daysAgo = 1;
                $text = $this->removeWord($text, $word);
            }
        }
        foreach (self::TODAY_WORDS as $word) {
            $text = $this->removeWord($text, $word);
        }

        $markers = '\$|៛|usd|khr|riels?|dollars?|រៀល|ដុល្លារ|ដុល្លា';
        $multipliers = 'k|ពាន់|ម៉ឺន|សែន|លាន';
        $pattern = '/(?<pre>'.$markers.')?\s*(?<num>\d[\d,]*(?:\.\d+)?)\s*(?<mult>'.$multipliers.')?(?![a-z])\s*(?<post>'.$markers.')?(?![a-z])/iu';
        preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        // The last number is the amount, so "7-Eleven 3" is 3 at 7-Eleven.
        $match = end($matches);
        if ($match === false) {
            return ['line' => $line, 'amount' => null, 'currency' => null, 'description' => trim($text), 'type' => $type, 'days_ago' => $daysAgo];
        }

        $amount = $this->number($match['num'][0]);
        $multiplier = strtolower($match['mult'][0] ?? '');
        if ($multiplier !== '') {
            $amount *= self::MULTIPLIERS[$multiplier];
        }
        $marker = strtolower(($match['pre'][0] ?? '') !== '' ? $match['pre'][0] : ($match['post'][0] ?? ''));
        $currency = $marker === '' ? null : self::CURRENCY_WORDS[$marker] ?? null;

        // PREG_OFFSET_CAPTURE counts bytes, so the text around the amount is cut by bytes too.
        $start = $match[0][1];
        $description = substr($text, 0, $start).' '.substr($text, $start + strlen($match[0][0]));
        $description = preg_replace('/\s+/u', ' ', $description) ?? $description;
        // Trimmed by letter, not by byte: a byte of – or · is also part of some Khmer letters.
        $description = preg_replace('/^[\s\-–—:·,.;]+|[\s\-–—:·,.;]+$/u', '', $description) ?? $description;

        if ($type === 'expense' && $this->mentionsIncome($description)) {
            $type = 'income';
        }

        return [
            'line' => $line,
            'amount' => $amount > 0 ? round($amount, 4) : null,
            'currency' => $currency,
            'description' => mb_substr($description, 0, 255),
            'type' => $type,
            'days_ago' => $daysAgo,
        ];
    }

    /** ០១២៣៤៥៦៧៨៩ become 0123456789, and the Khmer full stop between digits becomes a decimal point. */
    private function westernDigits(string $text): string
    {
        $text = strtr($text, ['០' => '0', '១' => '1', '២' => '2', '៣' => '3', '៤' => '4', '៥' => '5', '៦' => '6', '៧' => '7', '៨' => '8', '៩' => '9']);

        return preg_replace('/(?<=\d)[។៕](?=\d)/u', '.', $text) ?? $text;
    }

    /** 10,000 is ten thousand, but 2,5 is two and a half. */
    private function number(string $digits): float
    {
        if (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $digits) === 1) {
            return (float) str_replace(',', '', $digits);
        }
        if (substr_count($digits, ',') === 1 && ! str_contains($digits, '.')) {
            return (float) str_replace(',', '.', $digits);
        }

        return (float) str_replace(',', '', $digits);
    }

    private function mentionsIncome(string $description): bool
    {
        foreach (self::INCOME_WORDS as $word) {
            if ($this->containsWord($description, $word)) {
                return true;
            }
        }

        return false;
    }

    /** Khmer is written without spaces between words, so a Khmer word may sit anywhere. */
    private function containsWord(string $text, string $word): bool
    {
        if (preg_match('/^[a-z ]+$/i', $word) !== 1) {
            return mb_stripos($text, $word) !== false;
        }

        return preg_match('/\b'.preg_quote($word, '/').'\b/iu', $text) === 1;
    }

    private function removeWord(string $text, string $word): string
    {
        $pattern = preg_match('/^[a-z ]+$/i', $word) === 1 ? '/\b'.preg_quote($word, '/').'\b/iu' : '/'.preg_quote($word, '/').'/u';

        return trim(preg_replace($pattern, ' ', $text) ?? $text);
    }
}
