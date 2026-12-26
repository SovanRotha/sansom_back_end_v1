<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use App\Models\FinancialAccount;
use App\Models\ImportedTransaction;
use App\Models\Transaction;
use App\Models\TransactionImport;
use App\Rules\Own;
use App\Services\AccountBalanceService;
use App\Services\ExchangeRateUpdater;
use App\Services\NotificationService;
use App\Services\OpenRouterClient;
use App\Services\OpenRouterException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TransactionImportController extends Controller
{
    private const COMMON_CURRENCY_CODES = ['USD', 'KHR', 'EUR', 'GBP', 'JPY', 'CNY', 'THB', 'VND', 'SGD', 'MYR', 'AUD', 'CAD'];

    private const KHMER_DIGITS = [
        '០' => '0', '១' => '1', '២' => '2', '៣' => '3', '៤' => '4',
        '៥' => '5', '៦' => '6', '៧' => '7', '៨' => '8', '៩' => '9',
    ];

    /** Month names without their last vowel, which is often lost when a photo is read. */
    private const KHMER_MONTHS = [
        'មករ' => 1, 'កុម្ភ' => 2, 'មីន' => 3, 'មេស' => 4, 'ឧសភ' => 5, 'មិថុន' => 6,
        'កក្កដ' => 7, 'សីហ' => 8, 'កញ្ញ' => 9, 'តុល' => 10, 'វិច្ឆិក' => 11, 'ធ្ន' => 12,
    ];

    public function analyze(Request $request, OpenRouterClient $openRouter): JsonResponse
    {
        $request->validate([
            'account_id' => ['required', 'integer', new Own(FinancialAccount::class)],
            'file' => ['required', 'file', 'max:10240', 'mimes:csv,txt,png,jpg,jpeg,webp'],
            'receipt_text' => ['nullable', 'string', 'max:10000'],
        ]);

        $file = $request->file('file');
        $account = FinancialAccount::query()->with('currency')->findOrFail($request->integer('account_id'));
        $extension = strtolower($file->getClientOriginalExtension());
        $isImage = in_array($extension, ['png', 'jpg', 'jpeg', 'webp'], true);
        try {
            $entries = $isImage
                ? array_map(
                    $this->correctReceiptYear(...),
                    $this->readReceipt($file, $request->string('receipt_text')->trim()->toString(), $account, $openRouter),
                )
                : $this->analyzeStatementEntries(
                    $this->parseCsv($file->getRealPath(), $this->currencyCode($account)),
                    $openRouter,
                );
        } catch (OpenRouterException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->status);
        }

        if ($entries === []) {
            throw ValidationException::withMessages(['file' => ['No transactions could be found in this file.']]);
        }

        $path = $file->store('transaction-imports/'.$request->user()->id, 'local');
        $import = TransactionImport::query()->create([
            'user_id' => $request->user()->id,
            'account_id' => $account->id,
            'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'file_type' => $file->getMimeType() ?: $extension,
            'file_path' => $path,
            'status' => 'review',
            'imported_count' => 0,
            'error_count' => 0,
            'started_at' => now(),
            'created_at' => now(),
        ]);

        $rows = collect($entries)->map(fn (array $entry) => $import->importedTransactions()->create([
            'raw_data' => json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'created_at' => now(),
        ]));

        return response()->json([
            'data' => [
                'import' => $import->load('account.currency'),
                'transactions' => $rows->map(fn (ImportedTransaction $row) => [
                    'id' => $row->id,
                    'status' => $row->status,
                    'transaction' => json_decode($row->raw_data, true),
                ])->values(),
            ],
        ], 201);
    }

    public function commit(Request $request, TransactionImport $transactionImport, NotificationService $notifications, AccountBalanceService $balances, ExchangeRateUpdater $rates): JsonResponse
    {
        abort_unless((int) $transactionImport->user_id === (int) $request->user()->id, 404);
        $validated = $request->validate([
            'transactions' => ['required', 'array', 'min:1'],
            'transactions.*.id' => ['required', 'integer'],
            'transactions.*.amount' => ['required', 'numeric', 'gt:0'],
            'transactions.*.type' => ['required', 'in:income,expense'],
            'transactions.*.transaction_date' => ['required', 'date'],
            'transactions.*.description' => ['nullable', 'string', 'max:255'],
            'transactions.*.reference' => ['nullable', 'string', 'max:100'],
            'transactions.*.currency_code' => ['nullable', 'string', 'size:3'],
            'transactions.*.category_id' => [
                'nullable',
                'integer',
                Rule::exists('transaction_categories', 'id')->where(
                    fn (Builder $query): Builder => $query->where(
                        fn (Builder $query): Builder => $query->where('user_id', $request->user()->id)->orWhere('is_system', true),
                    ),
                ),
            ],
            'transactions.*.category_suggestion' => ['nullable', 'string', 'max:80'],
            'transactions.*.ai_note' => ['nullable', 'string', 'max:255'],
        ]);

        $account = FinancialAccount::query()->with('currency')->findOrFail($transactionImport->account_id);
        $accountCode = $this->currencyCode($account);
        // An amount in another currency is converted into the account's. Fetch today's rates first if one is missing.
        $missingRate = collect($validated['transactions'])->contains(function (array $item) use ($balances, $accountCode): bool {
            $code = strtoupper((string) ($item['currency_code'] ?? $accountCode));

            return $balances->exchangeRateBetweenCodes($code, $accountCode, CarbonImmutable::parse($item['transaction_date'])) === null;
        });
        if ($missingRate) {
            $rates->ensureToday();
        }
        $created = $balances->guard([$account->id], $request->user(), function () use ($validated, $transactionImport, $request, $account, $accountCode, $balances): array {
            $posted = [];
            foreach ($validated['transactions'] as $item) {
                $row = ImportedTransaction::query()
                    ->where('import_id', $transactionImport->id)
                    ->whereKey($item['id'])
                    ->lockForUpdate()
                    ->firstOrFail();
                if ($row->transaction_id !== null || $row->status === 'imported') {
                    continue;
                }
                $code = strtoupper((string) ($item['currency_code'] ?? $accountCode));
                $amount = (float) $item['amount'];
                $conversion = null;
                if ($code !== $accountCode) {
                    $rate = $balances->exchangeRateBetweenCodes($code, $accountCode, CarbonImmutable::parse($item['transaction_date']));
                    if ($rate === null) {
                        throw ValidationException::withMessages([
                            'transactions' => ["There is no exchange rate from {$code} to {$accountCode} yet, so it cannot be added to {$account->name}. Rates are fetched every day, so try again later, or choose an account in {$code}."],
                        ]);
                    }
                    $converted = round($amount * $rate, (int) ($account->currency?->decimal_places ?? 2));
                    if ($converted <= 0) {
                        throw ValidationException::withMessages([
                            'transactions' => ["{$this->plainNumber($amount)} {$code} is too small to record in {$accountCode}."],
                        ]);
                    }
                    $conversion = "Converted from {$this->plainNumber($amount)} {$code} ({$this->rateText($rate, $code, $accountCode)})";
                    $amount = $converted;
                }

                $reference = trim((string) ($item['reference'] ?? ''));
                $notes = 'Imported from bank file '.$transactionImport->file_name;
                if ($conversion !== null) {
                    $notes .= ' · '.$conversion;
                }
                if ($reference !== '') {
                    $notes .= ' · Bank reference: '.$reference;
                }
                $suggestedCategory = trim((string) ($item['category_suggestion'] ?? ''));
                if ($suggestedCategory !== '' && $suggestedCategory !== 'Other' && empty($item['category_id'])) {
                    $notes .= ' · AI category suggestion: '.$suggestedCategory;
                }
                $aiNote = trim((string) ($item['ai_note'] ?? ''));
                if ($aiNote !== '') {
                    $notes .= ' · AI note: '.$aiNote;
                }
                $transaction = Transaction::query()->create([
                    'user_id' => $request->user()->id,
                    'account_id' => $account->id,
                    'category_id' => $item['category_id'] ?? null,
                    'amount' => $amount,
                    'currency_id' => $account->currency_id,
                    'transaction_date' => $item['transaction_date'],
                    'description' => $item['description'] ?? 'Bank transaction',
                    'notes' => $notes,
                    'type' => $item['type'],
                    'is_recurring' => false,
                ]);

                $row->update(['transaction_id' => $transaction->id, 'status' => 'imported', 'error_message' => null]);
                $posted[] = $transaction;
            }
            $transactionImport->update([
                'status' => 'completed',
                'imported_count' => (int) $transactionImport->imported_count + count($posted),
                'completed_at' => now(),
            ]);

            return $posted;
        }, 'transactions');

        if ($created !== []) {
            $notifications->send(
                (int) $request->user()->id,
                'transaction_import',
                'Bank transactions imported',
                count($created).' bank '.(count($created) === 1 ? 'transaction was' : 'transactions were').' added to '.$account->name.'.',
                ['transaction_import_id' => $transactionImport->id, 'transaction_ids' => collect($created)->pluck('id')->all()],
                null,
                'transaction-import:'.$transactionImport->id.':completed',
            );
        }

        return response()->json(['data' => [
            'import' => $transactionImport->refresh()->load('importedTransactions'),
            'imported_count' => count($created),
        ]]);
    }

    /** @return array<int, array<string, mixed>> */
    private function parseCsv(string $path, string $defaultCurrency): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }
        $sample = (string) fgets($handle);
        rewind($handle);
        $delimiter = substr_count($sample, ';') > substr_count($sample, ',') ? ';' : ',';
        $headers = fgetcsv($handle, 0, $delimiter);
        if (! is_array($headers)) {
            fclose($handle);

            return [];
        }
        $headers = array_map(fn ($value) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $value))), $headers);
        $find = static function (array $row, array $needles) use ($headers): ?string {
            foreach ($headers as $index => $header) {
                foreach ($needles as $needle) {
                    if (str_contains($header, $needle)) {
                        return trim((string) ($row[$index] ?? ''));
                    }
                }
            }

            return null;
        };
        $entries = [];
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            if (! array_filter($row, fn ($value) => trim((string) $value) !== '')) {
                continue;
            }
            $debit = $find($row, ['debit', 'withdrawal', 'outflow']);
            $credit = $find($row, ['credit', 'deposit', 'inflow']);
            $amountText = $find($row, ['amount', 'transaction amount', 'value']);
            $type = 'expense';
            if ($debit !== null && $debit !== '' && (float) str_replace([',', ' '], '', $debit) != 0) {
                $amountText = $debit;
                $type = 'expense';
            } elseif ($credit !== null && $credit !== '' && (float) str_replace([',', ' '], '', $credit) != 0) {
                $amountText = $credit;
                $type = 'income';
            }
            if ($amountText === null) {
                continue;
            }
            $amount = (float) preg_replace('/[^0-9.\-]/', '', str_replace(',', '', $amountText));
            if ($amount == 0) {
                continue;
            }
            if ($amount < 0) {
                $type = 'expense';
                $amount = abs($amount);
            }
            $date = $find($row, ['date', 'transaction date', 'value date', 'time']);
            $time = $find($row, ['time']);
            $entries[] = [
                'amount' => $amount,
                'type' => $type,
                'currency_code' => strtoupper((string) ($find($row, ['currency', 'ccy']) ?: $defaultCurrency)),
                'transaction_date' => $this->parseStatementDate((string) $date, (string) $time),
                'description' => $find($row, ['description', 'details', 'particular', 'narrative', 'merchant']),
                'reference' => $find($row, ['reference', 'ref', 'transaction id']),
            ];
        }
        fclose($handle);

        return $entries;
    }

    /** @param array<int, array<string, mixed>> $entries
     * @return array<int, array<string, mixed>>
     */
    private function analyzeStatementEntries(array $entries, OpenRouterClient $openRouter): array
    {
        if (count($entries) > 100) {
            throw ValidationException::withMessages([
                'file' => ['This statement contains more than 100 transactions. Split it into smaller files so the AI can review each entry.'],
            ]);
        }

        // CSV parsing already extracts the transaction facts locally. AI is
        // only used to add optional category and note suggestions, so a
        // temporary provider outage should not prevent a valid statement
        // from being imported.
        foreach ($entries as &$entry) {
            $entry['category_suggestion'] = 'Other';
            $entry['ai_note'] = '';
        }
        unset($entry);

        try {
            foreach (array_chunk($entries, 50, true) as $chunk) {
                $promptRows = [];
                foreach ($chunk as $index => $entry) {
                    $promptRows[] = ['row_id' => $index + 1] + $entry;
                }
                $prompt = 'Analyze these bank statement transactions. Return only JSON with a transactions array containing one item per input row, preserving row_id exactly. For each row add category_suggestion (short category such as Food, Transport, Bills, Shopping, Income, Transfer, or Other) and ai_note (a concise useful observation, or an empty string). Do not alter amounts, directions, currencies, dates, descriptions, or references. Do not infer facts that are not present. Input: '.json_encode($promptRows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $content = $openRouter->complete([['role' => 'user', 'content' => $prompt]], 2200);
                $json = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($content));
                $decoded = json_decode($json, true);
                $analysisRows = is_array($decoded) ? ($decoded['transactions'] ?? []) : [];
                if (! is_array($analysisRows)) {
                    throw new OpenRouterException('The AI could not analyze this bank statement. Please try again.');
                }
                $byId = [];
                foreach ($analysisRows as $analysis) {
                    if (! is_array($analysis) || ! isset($analysis['row_id'])) {
                        continue;
                    }
                    $byId[(int) $analysis['row_id']] = $analysis;
                }
                foreach ($chunk as $index => $_entry) {
                    $rowId = $index + 1;
                    $analysis = $byId[$rowId] ?? null;
                    if ($analysis === null) {
                        throw new OpenRouterException('The AI did not return an analysis for every bank transaction. Please retry this import.');
                    }
                    $entries[$index]['category_suggestion'] = isset($analysis['category_suggestion'])
                        ? mb_substr(trim((string) $analysis['category_suggestion']), 0, 80)
                        : 'Other';
                    $entries[$index]['ai_note'] = isset($analysis['ai_note'])
                        ? mb_substr(trim((string) $analysis['ai_note']), 0, 255)
                        : '';
                }
            }
        } catch (OpenRouterException $exception) {
            report($exception);
        }

        return $entries;
    }

    /**
     * Text the browser already read from the photo is used first, because the
     * free image models are often unavailable. AI is skipped when that text
     * states every detail, and the photo is only sent when the text gives no
     * transaction.
     *
     * @return array<int, array<string, mixed>>
     */
    private function readReceipt(UploadedFile $file, string $receiptText, FinancialAccount $account, OpenRouterClient $openRouter): array
    {
        if ($receiptText !== '') {
            $parsed = $this->parseReceiptText($receiptText, $account);
            if ($parsed !== [] && ! in_array(null, $parsed[0], true)) {
                return $parsed;
            }

            try {
                $entries = $this->extractReceipt("Text read from the receipt:\n".$receiptText, $openRouter);
            } catch (OpenRouterException) {
                $entries = [];
            }

            if (count($entries) === 1 && $parsed !== [] && $entries[0]['amount'] === $parsed[0]['amount']) {
                $entries[0]['currency_code'] = $parsed[0]['currency_code'];
                // The AI may add the time to the same day, but not change the day.
                if (! str_starts_with((string) $entries[0]['transaction_date'], (string) $parsed[0]['transaction_date'])) {
                    $entries[0]['transaction_date'] = $parsed[0]['transaction_date'];
                }
            }

            if ($entries !== []) {
                return $entries;
            }
            if ($parsed !== []) {
                $parsed[0]['type'] ??= 'expense';

                return $parsed;
            }
        }

        $image = base64_encode((string) file_get_contents($file->getRealPath()));

        return $this->extractReceipt(
            ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$file->getMimeType().';base64,'.$image]],
            $openRouter,
        );
    }

    /**
     * A receipt is photographed soon after the payment, so a date in the future
     * or more than a year ago means its year was misread: in Khmer, ១ and ៦ look
     * alike. The day, month and time are kept with the latest year that is not
     * in the future, and a note asks the person to check the date.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function correctReceiptYear(array $entry): array
    {
        $date = $entry['transaction_date'] ?? null;
        if (! is_string($date) || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $parts) !== 1) {
            return $entry;
        }

        [$year, $month, $day] = [(int) $parts[1], (int) $parts[2], (int) $parts[3]];
        // Tomorrow, so a receipt from a time zone ahead of the server still counts as today.
        $latest = CarbonImmutable::tomorrow();
        $read = CarbonImmutable::create($year, $month, $day);
        if ($read <= $latest && $read >= $latest->subYear()) {
            return $entry;
        }

        $likelyYear = $latest->year;
        if (! checkdate($month, $day, $likelyYear) || CarbonImmutable::create($likelyYear, $month, $day) > $latest) {
            $likelyYear--;
        }
        if (! checkdate($month, $day, $likelyYear)) {
            return $entry;
        }

        $entry['transaction_date'] = $likelyYear.substr($date, 4);
        $entry['ai_note'] = trim("The receipt's year was read as {$year}, so {$likelyYear} was used. Please check the date. ".($entry['ai_note'] ?? ''));

        return $entry;
    }

    /**
     * Finds the main amount and its details without AI. Anything the receipt
     * does not state clearly is null.
     *
     * @return array<int, array<string, mixed>>
     */
    private function parseReceiptText(string $text, FinancialAccount $account): array
    {
        $codes = Currency::query()->pluck('code')
            ->map(fn (string $code): string => strtoupper($code))
            ->filter(fn (string $code): bool => ctype_alpha($code))
            ->merge(self::COMMON_CURRENCY_CODES)
            ->mapWithKeys(fn (string $code): array => [$code => $code])
            ->all();
        $codes += ['$' => 'USD', 'ដុល្លារ' => 'USD', '៛' => 'KHR', 'រៀល' => 'KHR'];
        $text = strtr($text, self::KHMER_DIGITS);
        if ($account->currency?->symbol) {
            $codes[$account->currency->symbol] = $this->currencyCode($account);
        }
        $currency = implode('|', array_map(fn (string $code): string => preg_quote($code, '/'), array_keys($codes)));
        $number = '\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?';
        preg_match_all(
            "/(?<![\w.,])(?<sign>[+\-\x{2212}]?)\h*(?:(?<before>{$currency})\h*(?<first>{$number})|(?<second>{$number})\h*(?<after>{$currency}))(?![\w\p{M}])/u",
            $text,
            $matches,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        );

        $amounts = collect($matches)
            ->map(fn (array $match): array => [
                'amount' => (float) str_replace(',', '', (string) ($match['first'] ?? $match['second'])),
                'currency_code' => $codes[$match['before'] ?? $match['after']] ?? null,
                'sign' => $match['sign'],
            ])
            ->filter(fn (array $match): bool => $match['amount'] > 0);
        $main = $amounts->first();
        if ($main === null) {
            return [];
        }

        $sign = $amounts->where('amount', $main['amount'])->pluck('sign')->filter()->first();
        $type = match (true) {
            $sign === '+' => 'income',
            $sign !== null => 'expense',
            preg_match('/\b(received from|money received|credited)\b/i', $text) === 1 => 'income',
            default => null,
        };
        preg_match('/^\h*(?:to|from|merchant|paid to|received from|ទៅគណនី)\h*:\h*(.+)$/imu', $text, $party);
        preg_match('/(?:\b(?:ref(?:erence)?|trx|transaction)(?:\.| id| no\.?| number)?\h*[:#]|លេខយោង\h*:)\h*([a-z0-9\-]{4,})/iu', $text, $reference);

        return [[
            'amount' => $main['amount'],
            'type' => $type,
            'currency_code' => $main['currency_code'],
            'transaction_date' => $this->parseReceiptDate($text),
            'description' => isset($party[1]) ? mb_substr(trim($party[1]), 0, 255) : null,
            'reference' => isset($reference[1]) ? mb_substr($reference[1], 0, 100) : null,
            'category_suggestion' => 'Other',
            'ai_note' => '',
        ]];
    }

    /**
     * The day, followed by the time when the receipt states one. Times are as
     * printed, without a time zone, such as 2026-12-09T17:16.
     */
    private function parseReceiptDate(string $text): ?string
    {
        if (preg_match('/(?<!\d)(\d{1,2})\h*([\p{Khmer}\p{M}]+)\h*(\d{4})(?!\d)/u', $text, $khmer, PREG_OFFSET_CAPTURE) === 1) {
            foreach (self::KHMER_MONTHS as $name => $month) {
                if (str_starts_with($khmer[2][0], $name) && checkdate($month, (int) $khmer[1][0], (int) $khmer[3][0])) {
                    return sprintf('%04d-%02d-%02d', $khmer[3][0], $month, $khmer[1][0])
                        .$this->parseReceiptTime($text, $khmer[0][1] + strlen($khmer[0][0]));
                }
            }
        }

        if (preg_match('/\b(?:\d{4}-\d{2}-\d{2}|\d{1,2} [a-z]{3,9},? \d{4}|[a-z]{3,9} \d{1,2},? \d{4})(?!\d)/i', $text, $date, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $timestamp = strtotime(str_replace(',', '', $date[0][0]));

        return $timestamp === false
            ? null
            : date('Y-m-d', $timestamp).$this->parseReceiptTime($text, $date[0][1] + strlen($date[0][0]));
    }

    /**
     * Reads the time written after the date, or on a line of its own labelled
     * as the time. Returns an empty string when there is none, or when it is
     * unclear whether it is morning or evening.
     */
    private function parseReceiptTime(string $text, int $dateEnd): string
    {
        $time = '(?<hour>\d{1,2}):(?<minute>[0-5]\d)(?::[0-5]\d)?(?!\d)(?:\h*(?<half>[ap]\.?m\b|[\p{Khmer}\p{M}]+))?';
        if (
            preg_match("/^[^\d\n]{0,12}{$time}/iu", substr($text, $dateEnd), $match) !== 1
            && preg_match("/^\h*(?:time|ម៉ោង)\h*:?\h*{$time}/imu", $text, $match) !== 1
        ) {
            return '';
        }

        $hour = (int) $match['hour'];
        $half = strtolower($match['half'] ?? '');
        if ($half !== '' && $hour <= 12) {
            $hour = match (true) {
                // Evening and afternoon, with the first letters only because endings are often misread.
                $half[0] === 'p', str_starts_with($half, 'ល្ង'), str_starts_with($half, 'រសៀ') => $hour % 12 + 12,
                $half[0] === 'a', str_starts_with($half, 'ព្រ') => $hour % 12,
                default => 24,
            };
        }

        return $hour < 24 ? sprintf('T%02d:%s', $hour, $match['minute']) : '';
    }

    /** Statements often write midnight when they only know the day, so that is not kept as a time. */
    private function parseStatementDate(string $date, string $time): ?string
    {
        if (strtotime($date) === false) {
            return null;
        }
        $parsed = date_parse($date);
        if ($parsed['hour'] === false && preg_match('/^\d{1,2}:\d{2}/', $time) === 1 && strtotime($time) !== false) {
            $parsed = [...$parsed, ...array_intersect_key(date_parse($time), ['hour' => true, 'minute' => true, 'second' => true])];
        }
        $day = date('Y-m-d', strtotime($date));
        $hasTime = ! $parsed['is_localtime'] && ((int) $parsed['hour'] + (int) $parsed['minute'] + (int) $parsed['second']) > 0;

        return $hasTime ? sprintf('%sT%02d:%02d', $day, $parsed['hour'], $parsed['minute']) : $day;
    }

    /** Older currencies may hold a number as their code and the real code as their name. */
    /** 4100 as "4,100" and 2.5 as "2.5": as many decimals as the number needs, up to four. */
    private function plainNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ','), '0'), '.');
    }

    /** "1 USD = 4,100 KHR", written from the side where one unit is worth more than one of the other. */
    private function rateText(float $rate, string $from, string $to): string
    {
        return $rate >= 1
            ? "1 {$from} = {$this->plainNumber($rate)} {$to}"
            : "1 {$to} = {$this->plainNumber(1 / $rate)} {$from}";
    }

    private function currencyCode(FinancialAccount $account): string
    {
        $code = strtoupper((string) $account->currency?->code);
        $name = strtoupper(trim((string) $account->currency?->name));

        return ! ctype_alpha($code) && preg_match('/^[A-Z]{3}$/', $name) === 1 ? $name : $code;
    }

    /**
     * @param  string|array<string, mixed>  $receipt  The receipt's text, or an image message part.
     * @return array<int, array<string, mixed>>
     */
    private function extractReceipt(string|array $receipt, OpenRouterClient $openRouter): array
    {
        $prompt = 'Read this bank receipt and return only a JSON object with a transactions array. Extract actual amount as a positive number, type as income or expense from the payer account perspective, transaction_date as YYYY-MM-DDTHH:MM in 24-hour time, YYYY-MM-DD if no time is written, or null if uncertain, currency_code (ISO code), description, and reference. Also add category_suggestion (short category such as Food, Transport, Bills, Shopping, Income, Transfer, or Other) and ai_note (a concise useful observation, or an empty string). Do not guess unclear values: use null for a currency or date that is not clearly written. A debit/outgoing payment is expense; a credit/incoming payment is income. This is financial data: do not include unrelated personal details.';
        $content = $openRouter->complete([[
            'role' => 'user',
            'content' => is_string($receipt)
                ? $prompt."\n\n".$receipt
                : [['type' => 'text', 'text' => $prompt], $receipt],
        ]], 2000, hasImage: is_array($receipt));
        $json = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($content));
        $decoded = json_decode($json, true);
        $items = is_array($decoded) ? ($decoded['transactions'] ?? [$decoded]) : [];
        if (! is_array($items)) {
            return [];
        }

        return array_values(array_filter(array_map(function ($item) {
            if (! is_array($item) || ! is_numeric($item['amount'] ?? null)) {
                return null;
            }

            return [
                'amount' => abs((float) $item['amount']),
                'type' => strtolower((string) ($item['type'] ?? 'expense')) === 'income' ? 'income' : 'expense',
                'currency_code' => strtoupper((string) ($item['currency_code'] ?? '')) ?: null,
                'transaction_date' => isset($item['transaction_date']) && preg_match('/^\d{4}-\d{2}-\d{2}(?:T(?:[01]\d|2[0-3]):[0-5]\d)?$/', (string) $item['transaction_date']) ? $item['transaction_date'] : null,
                'description' => isset($item['description']) ? mb_substr((string) $item['description'], 0, 255) : null,
                'reference' => isset($item['reference']) ? mb_substr((string) $item['reference'], 0, 100) : null,
                'category_suggestion' => isset($item['category_suggestion']) ? mb_substr((string) $item['category_suggestion'], 0, 80) : 'Other',
                'ai_note' => isset($item['ai_note']) ? mb_substr((string) $item['ai_note'], 0, 255) : '',
            ];
        }, $items)));
    }

    public function index(): JsonResponse
    {
        return response()->json(['data' => TransactionImport::query()->with(['account', 'importedTransactions'])->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'account_id' => ['required', 'integer', new Own(FinancialAccount::class)],
            'file_name' => ['required', 'string', 'max:255'],
            'file_type' => ['required', 'string', 'max:50'],
            'status' => ['required', 'string', 'max:20'],
            'imported_count' => ['sometimes', 'integer', 'min:0'],
            'error_count' => ['sometimes', 'integer', 'min:0'],
            'error_log' => ['nullable', 'string'],
            'started_at' => ['nullable', 'date'],
            'completed_at' => ['nullable', 'date'],
        ]);

        $import = TransactionImport::query()->create($validated);

        return response()->json(['data' => $import->load(['account', 'importedTransactions'])], 201);
    }

    public function show(TransactionImport $transactionImport): JsonResponse
    {
        return response()->json(['data' => $transactionImport->load(['account', 'importedTransactions'])]);
    }

    public function update(Request $request, TransactionImport $transactionImport, NotificationService $notifications): JsonResponse
    {
        $validated = $request->validate([
            'account_id' => ['sometimes', 'required', 'integer', new Own(FinancialAccount::class)],
            'file_name' => ['sometimes', 'required', 'string', 'max:255'],
            'file_type' => ['sometimes', 'required', 'string', 'max:50'],
            'status' => ['sometimes', 'required', 'string', 'max:20'],
            'imported_count' => ['sometimes', 'integer', 'min:0'],
            'error_count' => ['sometimes', 'integer', 'min:0'],
            'error_log' => ['sometimes', 'nullable', 'string'],
            'started_at' => ['sometimes', 'nullable', 'date'],
            'completed_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $oldStatus = strtolower($transactionImport->status);
        $transactionImport->update($validated);
        $newStatus = strtolower($transactionImport->status);
        if ($oldStatus !== $newStatus && in_array($newStatus, ['completed', 'failed'], true)) {
            $notifications->send(
                (int) $request->user()->id,
                'transaction_import',
                $newStatus === 'completed' ? 'Transaction import complete' : 'Transaction import failed',
                $newStatus === 'completed'
                    ? $transactionImport->imported_count.' transactions were imported from '.$transactionImport->file_name.'.'
                    : 'The import of '.$transactionImport->file_name.' failed. Review the import details for more information.',
                ['transaction_import_id' => $transactionImport->id, 'status' => $newStatus],
                null,
                'transaction-import:'.$transactionImport->id.':'.$newStatus,
            );
        }

        return response()->json(['data' => $transactionImport->refresh()->load(['account', 'importedTransactions'])]);
    }

    public function destroy(TransactionImport $transactionImport): JsonResponse
    {
        $transactionImport->delete();

        return response()->json(status: 204);
    }
}
