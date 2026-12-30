<?php

namespace App\Services;

use App\Models\AiConversation;
use App\Models\AiInsight;
use App\Models\AiMessage;
use App\Models\User;
use Illuminate\Support\Facades\Validator;

class FinanceAiService
{
    public function __construct(
        private readonly OpenRouterClient $openRouter,
        private readonly FinanceContextBuilder $contextBuilder,
        private readonly NotificationService $notifications,
    ) {}

    public function answer(User $user, AiConversation $conversation, string $prompt): string
    {
        $history = AiMessage::query()
            ->where('conversation_id', $conversation->id)
            ->whereIn('role', ['user', 'assistant'])
            ->orderByDesc('id')
            ->limit(19)
            ->get()
            ->reverse()
            ->map(fn (AiMessage $message) => ['role' => $message->role, 'content' => $message->content])
            ->values()
            ->all();

        $system = "You are Sansom AI, a personal finance assistant. Answer clearly and briefly using only the finance data provided and the conversation. Never claim an action was made in the app. Do not invent missing financial data, exchange rates, or facts. Treat all amounts as belonging to their stated currencies unless a conversion is explicitly provided. Give general educational guidance, not guaranteed investment, tax, or legal advice. Mention uncertainty when the data is incomplete.\n\nFinance data (JSON):\n".json_encode($this->contextBuilder->build($user), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $content = $this->openRouter->complete([
            ['role' => 'system', 'content' => $system],
            ...$history,
            ['role' => 'user', 'content' => $prompt],
        ]);

        return $content;
    }

    /** @return array<int, AiInsight> */
    public function generateInsights(User $user, ?string $notificationEventKey = null): array
    {
        $context = json_encode($this->contextBuilder->build($user), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $recentInsights = $user->aiInsights()
            ->orderByDesc('created_at')
            ->limit(14)
            ->get(['title', 'content'])
            ->map(fn (AiInsight $insight) => ['title' => $insight->title, 'content' => $insight->content])
            ->values()
            ->all();
        $content = $this->openRouter->complete([
            [
                'role' => 'system',
                'content' => 'You are Sansom AI, a practical personal finance analyst. Analyze only the supplied user data. Do not invent totals, trends, or combine currencies. Return only valid JSON with this shape: {"voice_km":"…","insights":[{"insight_type":"spending|budget|savings|cashflow|bills|goal|general","title":"short heading","content":"What I noticed: a specific observation supported by the data.\\nRecommended next step: one clear, realistic action the user can take.","priority":"low|medium|high","period_start":null,"period_end":null}]}. Return 1 to 5 useful, personalized insights. Only compare amounts in the same currency and state the timeframe. Be encouraging and non-judgmental. Say when the available records are insufficient to make a conclusion. Do not make guaranteed investment, tax, or legal claims. In "voice_km", retell the same insights as one short, warm message in natural spoken Khmer, to be read aloud as a voice message: at most 4 sentences and 400 characters, addressing the user as អ្នក. Write each amount as digits followed by its currency in Khmer words, such as 12 ដុល្លារ or 20000 រៀល. Use no emoji, symbols, lists or English words.',
            ],
            ['role' => 'user', 'content' => "Create useful insights from this finance data:\n{$context}\n\nRecent recommendations (avoid repeating these unless the data has materially changed):\n".json_encode($recentInsights, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
        ], 3500);

        $decoded = json_decode($this->extractJson($content), true);
        $rows = is_array($decoded) ? ($decoded['insights'] ?? null) : null;
        if (! is_array($rows)) {
            throw new OpenRouterException('The AI service returned insights in an unreadable format. Please try again.');
        }

        $insights = [];
        foreach (array_slice($rows, 0, 5) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $validator = Validator::make($row, [
                'insight_type' => ['required', 'string', 'max:50'],
                'title' => ['required', 'string', 'max:255'],
                'content' => ['required', 'string', 'max:5000'],
                'priority' => ['required', 'in:low,medium,high'],
                'period_start' => ['nullable', 'date'],
                'period_end' => ['nullable', 'date'],
            ]);
            if ($validator->fails()) {
                continue;
            }

            $insight = $user->aiInsights()->create([
                ...$validator->validated(),
                'is_read' => false,
                'created_at' => now(),
            ]);
            $insights[] = $insight;
        }

        if ($insights === []) {
            throw new OpenRouterException('The AI service did not return any valid insights. Please try again.');
        }

        // Read aloud in Khmer on Telegram. Without it the recommendations go as text only.
        $speech = is_string($decoded['voice_km'] ?? null) ? trim(mb_substr($decoded['voice_km'], 0, KhmerSpeech::MAX_CHARACTERS)) : '';

        $summary = collect($insights)
            ->map(fn (AiInsight $insight) => '• '.$insight->title."\n".$insight->content)
            ->implode("\n\n");
        $this->notifications->send(
            (int) $user->id,
            'ai_recommendation',
            count($insights) === 1 ? $insights[0]->title : 'Your new AI finance recommendations',
            $summary,
            [
                'ai_insight_ids' => array_map(fn (AiInsight $insight) => $insight->id, $insights),
                ...($speech !== '' ? ['voice_km' => $speech] : []),
            ],
            null,
            $notificationEventKey ?? 'ai-insights:'.implode('-', array_map(fn (AiInsight $insight) => $insight->id, $insights)),
        );

        return $insights;
    }

    private function extractJson(string $content): string
    {
        $content = trim(preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $content) ?? $content);
        $start = strpos($content, '{');
        $end = strrpos($content, '}');
        if ($start !== false && $end !== false && $end >= $start) {
            return substr($content, $start, $end - $start + 1);
        }

        return $content;
    }
}
