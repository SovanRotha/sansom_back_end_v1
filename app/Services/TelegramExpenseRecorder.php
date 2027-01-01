<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\FinancialAccount;
use App\Models\NotificationPreference;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Records spending and income sent to the bot in a private chat, and writes the reply.
 * The person is known only from their linked chat, so every lookup names them outright
 * as well as signing them in for the length of the message.
 */
class TelegramExpenseRecorder
{
    /** Riel prices are written without a sign, so a plain whole number this big means riel. */
    private const PLAIN_RIEL_FROM = 1000;

    /** Words that point to a kind of spending, by the icon its category is given on the website. */
    private const KEYWORDS = [
        'utensils' => ['food', 'meal', 'eat', 'lunch', 'dinner', 'breakfast', 'coffee', 'cafe', 'drink', 'drinks', 'rice', 'noodle', 'noodles', 'snack', 'restaurant', 'boba', 'milk tea',
            'ម្ហូប', 'អាហារ', 'បាយ', 'កាហ្វេ', 'ទឹកតែ', 'តែទឹកដោះគោ', 'ភេសជ្ជៈ', 'គុយទាវ', 'នំ', 'ញ៉ាំ', 'ផឹក', 'បបរ', 'មីឆា', 'ផ្លែឈើ', 'ទឹកក្រូច', 'សាច់', 'បន្លែ'],
        'car' => ['transport', 'taxi', 'grab', 'passapp', 'tuk tuk', 'tuktuk', 'bus', 'fuel', 'gas', 'petrol', 'parking', 'moto',
            'ឡាន', 'ម៉ូតូ', 'តុកតុក', 'រ៉ឺម៉ក', 'សាំង', 'ប្រេង', 'ចតឡាន', 'ធ្វើដំណើរ', 'ផាសអែប'],
        'shopping-cart' => ['shopping', 'shop', 'market', 'grocery', 'groceries', 'clothes', 'shoes', 'mart', 'supermarket',
            'ទិញ', 'ផ្សារ', 'ខោអាវ', 'អាវ', 'ស្បែកជើង', 'ទំនិញ', 'ម៉ាត'],
        'home' => ['rent', 'electricity', 'water bill', 'internet', 'wifi', 'house',
            'ផ្ទះ', 'ជួលផ្ទះ', 'ថ្លៃភ្លើង', 'អគ្គិសនី', 'អ៊ីនធឺណិត', 'វ៉ាយហ្វាយ', 'ថ្លៃទឹក'],
        'heart' => ['health', 'doctor', 'hospital', 'medicine', 'pharmacy', 'clinic', 'gym',
            'ពេទ្យ', 'ថ្នាំ', 'មន្ទីរពេទ្យ', 'សុខភាព', 'ឱសថ'],
        'graduation-cap' => ['school', 'book', 'books', 'course', 'class', 'tuition', 'study',
            'សាលា', 'សៀវភៅ', 'ថ្លៃសិក្សា', 'វគ្គ', 'ការសិក្សា'],
        'film' => ['movie', 'cinema', 'game', 'games', 'netflix', 'spotify', 'party', 'karaoke',
            'កុន', 'ភាពយន្ត', 'ហ្គេម', 'ខារ៉ាអូខេ', 'កម្សាន្ត'],
        'plane' => ['travel', 'trip', 'hotel', 'flight',
            'ដំណើរកម្សាន្ត', 'សណ្ឋាគារ', 'យន្តហោះ', 'ដើរលេង'],
        'gift' => ['gift', 'present', 'wedding', 'donation',
            'កាដូ', 'អំណោយ', 'មង្គលការ', 'ចងដៃ', 'បុណ្យ', 'វត្ត'],
        'briefcase' => ['salary', 'wage', 'wages', 'bonus', 'income',
            'ប្រាក់ខែ', 'ចំណូល', 'ប្រាក់រង្វាន់', 'បៀវត្ស'],
        'wallet' => ['phone', 'top up', 'topup', 'haircut',
            'ទូរស័ព្ទ', 'កាតទូរស័ព្ទ', 'កាត់សក់', 'លុយកាត'],
    ];

    /** What a category of each kind is often called, for categories made without the icon. */
    private const CATEGORY_NAMES = [
        'utensils' => ['food', 'drink', 'meal', 'eat', 'អាហារ', 'ម្ហូប', 'ញ៉ាំ'],
        'car' => ['transport', 'travel', 'car', 'ដឹកជញ្ជូន', 'ធ្វើដំណើរ', 'ឡាន'],
        'shopping-cart' => ['shopping', 'shop', 'grocer', 'ទិញ', 'ទំនិញ', 'ផ្សារ'],
        'home' => ['home', 'house', 'rent', 'bill', 'utilit', 'ផ្ទះ', 'វិក្កយបត្រ'],
        'heart' => ['health', 'medical', 'សុខភាព', 'ពេទ្យ'],
        'graduation-cap' => ['education', 'school', 'study', 'សិក្សា', 'សាលា'],
        'film' => ['entertain', 'fun', 'movie', 'កម្សាន្ត'],
        'plane' => ['travel', 'trip', 'holiday', 'ដំណើរ'],
        'gift' => ['gift', 'donat', 'អំណោយ', 'កាដូ'],
        'briefcase' => ['salary', 'income', 'work', 'job', 'ប្រាក់ខែ', 'ចំណូល', 'ការងារ'],
        'wallet' => ['personal', 'phone', 'ផ្ទាល់ខ្លួន'],
    ];

    private const ICON_EMOJI = [
        'shopping-cart' => '🛒', 'home' => '🏠', 'car' => '🚗', 'utensils' => '🍽️', 'heart' => '❤️', 'briefcase' => '💼',
        'graduation-cap' => '🎓', 'film' => '🎬', 'plane' => '✈️', 'gift' => '🎁', 'wallet' => '👛',
    ];

    public function __construct(
        private readonly TelegramExpenseParser $parser,
        private readonly AccountBalanceService $balances,
    ) {}

    /** Record what the message says, and return the reply for the chat. */
    public function record(NotificationPreference $preferences, string $text): string
    {
        $user = $preferences->user;
        $khmer = $this->speaksKhmer($user, $text);

        return $this->asUser($user, function () use ($preferences, $user, $text, $khmer): string {
            $entries = $this->parser->parse($text);
            if ($entries === [] || collect($entries)->every(fn (array $entry): bool => $entry['amount'] === null)) {
                return $this->help($khmer);
            }

            $accounts = $this->usableAccounts($user);
            if ($accounts->isEmpty()) {
                return $khmer
                    ? '👛 សូមបង្កើតគណនីមួយនៅលើគេហទំព័រ Sansom ជាមុនសិន បន្ទាប់មកផ្ញើការចំណាយមកខ្ញុំម្តងទៀត។'
                    : '👛 Add an account on the Sansom website first, then send me your spending again.';
            }

            $lines = [];
            $recordedIds = [];
            foreach ($entries as $entry) {
                if ($entry['amount'] === null) {
                    $lines[] = ($khmer ? '⚠️ រកមិនឃើញចំនួនលុយក្នុង៖ ' : '⚠️ No amount found in: ').'“'.$entry['line'].'”';

                    continue;
                }
                try {
                    [$transaction, $converted] = $this->recordEntry($user, $accounts, $entry);
                    $recordedIds[] = $transaction->id;
                    $lines[] = $this->recordedLine($transaction, $user, $converted, $khmer);
                } catch (ValidationException $exception) {
                    $reason = collect($exception->errors())->flatten()->first() ?? $exception->getMessage();
                    $lines[] = ($khmer ? '❌ មិនបានកត់ត្រា “' : '❌ Not recorded: “').$entry['line'].'”'
                        .($khmer ? '។ ' : '. ').$reason;
                }
            }

            if ($recordedIds !== []) {
                $preferences->update(['telegram_last_transaction_ids' => $recordedIds]);
                $lines[] = '';
                $lines[] = $khmer ? '↩️ ខុស? ផ្ញើ /undo ដើម្បីលុបវាចេញ។' : '↩️ Wrong? Send /undo to remove it.';
            }

            return implode("\n", $lines);
        });
    }

    /** Take back what the last message recorded. */
    public function undo(NotificationPreference $preferences): string
    {
        $user = $preferences->user;
        $khmer = $this->speaksKhmer($user, '');

        return $this->asUser($user, function () use ($preferences, $user, $khmer): string {
            $transactions = Transaction::query()
                ->where('user_id', $user->id)
                ->whereKey($preferences->telegram_last_transaction_ids ?? [])
                ->get();
            if ($transactions->isEmpty()) {
                return $khmer ? '🤷 គ្មានអ្វីត្រូវលុបទេ។' : '🤷 There is nothing to undo.';
            }

            $removed = [];
            foreach ($transactions as $transaction) {
                try {
                    $this->balances->guard(
                        [$transaction->account_id],
                        $user,
                        function () use ($transaction): void {
                            // Rent sent to the bot is a payment on a bill as well, which goes with it.
                            $transaction->rentalPayment?->delete();
                            $transaction->delete();
                        },
                    );
                    $removed[] = $this->money((float) $transaction->amount, $transaction->currency).($transaction->description ? ' · '.$transaction->description : '');
                } catch (ValidationException $exception) {
                    $reason = collect($exception->errors())->flatten()->first() ?? $exception->getMessage();
                    $removed[] = '❌ '.$reason;
                }
            }
            $preferences->update(['telegram_last_transaction_ids' => null]);

            return ($khmer ? "🗑️ បានលុប៖\n" : "🗑️ Removed:\n").implode("\n", $removed);
        });
    }

    public function help(bool $khmer): string
    {
        return $khmer
            ? "📝 ផ្ញើការចំណាយមកខ្ញុំ ខ្ញុំនឹងកត់ត្រាវាឲ្យ៖\n\n• កាហ្វេ 2.5\n• ឡាន 10000៛\n• បាយ ៥ពាន់\n• ម្សិលមិញ ផ្សារ \$12\n• +500 ប្រាក់ខែ (ចំណូល)\n\nមួយបន្ទាត់ ការចំណាយមួយ។ ផ្ញើ /undo ដើម្បីលុបអ្វីដែលទើបកត់ត្រា។"
            : "📝 Send me your spending and I'll record it:\n\n• coffee 2.5\n• taxi 10000៛\n• lunch 5k\n• yesterday market \$12\n• +500 salary (income)\n\nOne line per item. Send /undo to remove what was just recorded.";
    }

    public function speaksKhmer(User $user, string $text): bool
    {
        $language = $user->settings?->language;
        if ($language === 'km' || $language === 'en') {
            return $language === 'km';
        }

        return preg_match('/\p{Khmer}/u', $text) === 1;
    }

    /**
     * @param  Collection<int, FinancialAccount>  $accounts
     * @param  array{line: string, amount: float|null, currency: string|null, description: string, type: string, days_ago: int}  $entry
     * @return array{0: Transaction, 1: string|null} The transaction, and what was sent when it had to be converted.
     */
    private function recordEntry(User $user, Collection $accounts, array $entry): array
    {
        $amount = (float) $entry['amount'];
        $code = $entry['currency'];
        if ($code === null && $amount >= self::PLAIN_RIEL_FROM && floor($amount) === $amount) {
            $code = 'KHR';
        }

        $account = $this->chooseAccount($accounts, $code);
        $date = $entry['days_ago'] > 0
            ? CarbonImmutable::now($user->timezone())->subDays($entry['days_ago'])->toDateString()
            : CarbonImmutable::now()->toDateTimeString();

        $converted = null;
        if ($code !== null && $code !== $account->currency?->code) {
            $currency = Currency::query()->where('user_id', $user->id)->where('code', $code)->first();
            if ($currency === null) {
                throw ValidationException::withMessages(['amount' => ["Add {$code} under Currencies & rates on the website first."]]);
            }
            $converted = $this->money($amount, $currency);
            $amount = round($this->balances->convert($amount, $account, $currency->id, $date, 'amount'), (int) ($account->currency?->decimal_places ?? 2));
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => ['That amount is too small to record.']]);
            }
        }

        $categoryId = $this->guessCategory($user, $entry['description'], $entry['type']);

        $transaction = $this->balances->guard(
            [$account->id],
            $user,
            fn (): Transaction => Transaction::query()->create([
                'user_id' => $user->id,
                'account_id' => $account->id,
                'category_id' => $categoryId,
                'amount' => $amount,
                'currency_id' => $account->currency_id,
                'transaction_date' => $date,
                'description' => $entry['description'] !== '' ? $entry['description'] : null,
                'notes' => 'Added from Telegram',
                'type' => $entry['type'],
            ]),
        );

        return [$transaction->load(['account.currency', 'category', 'currency']), $converted];
    }

    /**
     * Accounts that money can go in or out of today, the most used first.
     *
     * @return Collection<int, FinancialAccount>
     */
    public function usableAccounts(User $user): Collection
    {
        $timezone = $user->timezone();
        $lastUsed = Transaction::query()
            ->where('user_id', $user->id)
            ->selectRaw('account_id, max(created_at) as last_used')
            ->groupBy('account_id')
            ->pluck('last_used', 'account_id');

        return FinancialAccount::query()
            ->with('currency')
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query->where('is_active', true)->orWhereNull('is_active'))
            ->orderBy('id')
            ->get()
            ->reject(fn (FinancialAccount $account): bool => $account->isLocked($timezone))
            ->sortByDesc(fn (FinancialAccount $account): string => (string) ($lastUsed[$account->id] ?? ''))
            ->values();
    }

    /** @param  Collection<int, FinancialAccount>  $accounts */
    private function chooseAccount(Collection $accounts, ?string $code): FinancialAccount
    {
        if ($code !== null) {
            $sameCurrency = $accounts->first(fn (FinancialAccount $account): bool => $account->currency?->code === $code);
            if ($sameCurrency !== null) {
                return $sameCurrency;
            }
        }

        return $accounts->first();
    }

    /** The category last used for the same words, else one that fits a known word, else none. */
    private function guessCategory(User $user, string $description, string $type): ?int
    {
        if ($description === '') {
            return null;
        }

        $categories = TransactionCategory::query()
            ->where('user_id', $user->id)
            ->get()
            ->filter(fn (TransactionCategory $category): bool => $this->fitsType($category, $type));
        if ($categories->isEmpty()) {
            return null;
        }

        $previous = Transaction::query()
            ->where('user_id', $user->id)
            ->whereNotNull('category_id')
            ->whereRaw('lower(description) = ?', [mb_strtolower($description)])
            ->latest('id')
            ->value('category_id');
        if ($previous !== null && $categories->contains('id', $previous)) {
            return (int) $previous;
        }

        $named = $categories->first(fn (TransactionCategory $category): bool => mb_strlen($category->name) >= 2 && $this->mentions($description, $category->name));
        if ($named !== null) {
            return $named->id;
        }

        $icon = $this->iconFor($description);
        if ($icon === null) {
            return null;
        }
        $byIcon = $categories->first(fn (TransactionCategory $category): bool => $category->icon === $icon);
        if ($byIcon !== null) {
            return $byIcon->id;
        }

        return $categories->first(function (TransactionCategory $category) use ($icon): bool {
            $name = mb_strtolower($category->name);

            return collect(self::CATEGORY_NAMES[$icon])->contains(fn (string $word): bool => str_contains($name, $word));
        })?->id;
    }

    private function fitsType(TransactionCategory $category, string $type): bool
    {
        $categoryType = strtolower((string) $category->type);

        return $categoryType === '' || str_contains($categoryType, $type) || ! str_contains($categoryType, $type === 'income' ? 'expense' : 'income');
    }

    /** The kind of spending the longest known word in the description points to. */
    private function iconFor(string $description): ?string
    {
        $best = null;
        $bestLength = 0;
        foreach (self::KEYWORDS as $icon => $words) {
            foreach ($words as $word) {
                if (mb_strlen($word) > $bestLength && $this->mentions($description, $word)) {
                    $best = $icon;
                    $bestLength = mb_strlen($word);
                }
            }
        }

        return $best;
    }

    /** Khmer has no spaces between words, so a Khmer word counts anywhere; others must stand alone. */
    private function mentions(string $text, string $word): bool
    {
        if (preg_match('/\p{Khmer}/u', $word) === 1) {
            return mb_stripos($text, $word) !== false;
        }

        return preg_match('/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'(?![\p{L}\p{N}])/iu', $text) === 1;
    }

    private function recordedLine(Transaction $transaction, User $user, ?string $converted, bool $khmer): string
    {
        $income = $transaction->type === 'income';
        $amount = $this->money((float) $transaction->amount, $transaction->currency);
        $category = $transaction->category;
        $categoryText = $category !== null
            ? trim((self::ICON_EMOJI[$category->icon] ?? '').' '.$category->name)
            : ($khmer ? 'គ្មានប្រភេទ' : 'Uncategorized');

        $headline = ($income ? '🟢 ' : '✅ ').($khmer ? ($income ? 'បានកត់ត្រាចំណូល ' : 'បានកត់ត្រា ') : ($income ? 'Income recorded ' : 'Recorded '))
            .$amount.' · '.$categoryText;

        $balances = $this->balances->current(new Collection([$transaction->account]), $user);
        $balance = $balances[$transaction->account_id] ?? null;
        $details = array_filter([
            $transaction->description,
            $converted !== null ? $converted.' ≈ '.$amount : null,
            $transaction->transaction_date->format('H:i:s') === '00:00:00' ? $transaction->transaction_date->format('j M Y') : null,
            $transaction->account->name.($balance !== null ? ($khmer ? ' · នៅសល់ ' : ' · left ').$this->money($balance, $transaction->account->currency) : ''),
        ]);

        return $headline."\n".implode(' · ', $details);
    }

    /** Such as $2.50 or 10,000៛. */
    private function money(float $amount, ?Currency $currency): string
    {
        $shown = number_format(abs($amount), (int) ($currency?->decimal_places ?? 2));
        $sign = $amount < 0 ? '-' : '';
        $symbol = $currency?->symbol ?: ($currency?->code ?? '');

        return $symbol === '$' ? $sign.'$'.$shown : $sign.$shown.$symbol;
    }

    /**
     * Sign the person in while the message is handled, so every record lookup stays theirs.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $work
     * @return TResult
     */
    public function asUser(User $user, callable $work): mixed
    {
        $guard = Auth::guard();
        $previous = $guard->user();
        $guard->setUser($user);
        try {
            return $work();
        } finally {
            $previous !== null ? $guard->setUser($previous) : $guard->forgetUser();
        }
    }
}
