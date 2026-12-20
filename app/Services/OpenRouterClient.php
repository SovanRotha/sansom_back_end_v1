<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

class OpenRouterClient
{
    private const MAX_ATTEMPTS = 3;

    private const TIME_BUDGET_SECONDS = 115;

    /**
     * Temporary failures are retried briefly, because free models often reject
     * a request and accept the same one a few seconds later.
     *
     * @param  array<int, array{role: string, content: string|array<int, array<string, mixed>>}>  $messages
     * @param  bool  $hasImage  Use the models that can read images.
     */
    public function complete(array $messages, int $maxTokens = 900, bool $hasImage = false): string
    {
        // All attempts together stay inside the time budget.
        ini_set('max_execution_time', '130');
        set_time_limit(130);
        $startedAt = microtime(true);

        $apiKey = config('services.openrouter.api_key');
        if (! is_string($apiKey) || $apiKey === '') {
            throw new OpenRouterException('OpenRouter is not configured. Add OPENROUTER_API_KEY to the backend environment.', 503);
        }

        $model = (string) config('services.openrouter.model', 'openrouter/auto');
        $candidates = $hasImage
            ? (array) config('services.openrouter.vision_models', [])
            : [$model, ...((array) config('services.openrouter.fallback_models', []))];
        $models = array_slice(array_values(array_unique(array_filter(
            $candidates,
            fn ($candidate) => is_string($candidate) && trim($candidate) !== '',
        ))), 0, 3);
        if ($models === []) {
            throw new OpenRouterException('No AI model is configured for this request. Check the OPENROUTER settings in the backend environment.', 503);
        }
        $model = $models[0];

        $lastFinishReason = null;
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $remainingSeconds = (int) (self::TIME_BUDGET_SECONDS - (microtime(true) - $startedAt));
            if ($remainingSeconds < 10) {
                break;
            }

            try {
                $payload = [
                    'messages' => $messages,
                    'temperature' => 0.35,
                    'max_tokens' => $lastFinishReason === 'length'
                        ? min($maxTokens * 2, 5000)
                        : $maxTokens,
                ];
                if (count($models) > 1) {
                    // OpenRouter tries the next model if the preferred one is
                    // rate-limited or temporarily unavailable.
                    $payload['models'] = $models;
                } else {
                    $payload['model'] = $model;
                }

                $response = Http::withToken($apiKey)
                    ->acceptJson()
                    ->connectTimeout(10)
                    ->timeout(min(60, $remainingSeconds))
                    ->withHeaders([
                        'HTTP-Referer' => (string) config('app.url'),
                        'X-OpenRouter-Title' => (string) config('app.name', 'Sansom'),
                    ])
                    ->post('https://openrouter.ai/api/v1/chat/completions', $payload);
            } catch (\Throwable $exception) {
                Log::warning('OpenRouter request failed.', ['exception' => $exception::class]);
                throw new OpenRouterException('The AI service could not be reached. Please try again.');
            }

            if (! $response->successful()) {
                $providerStatus = $response->status();
                $providerMessage = $response->json('error.message');
                $providerMessage = is_string($providerMessage)
                    ? mb_substr(preg_replace('/\s+/', ' ', trim($providerMessage)) ?? '', 0, 300)
                    : null;
                Log::warning('OpenRouter returned an error.', [
                    'status' => $providerStatus,
                    'models' => $models,
                    'error_code' => $response->json('error.code'),
                    'error_type' => $response->json('error.metadata.limit_source')
                        ?? $response->json('error.type'),
                    'error_message' => $providerMessage,
                ]);

                $isTemporary = $providerStatus === 429 || $response->serverError();
                if ($isTemporary && $attempt < self::MAX_ATTEMPTS) {
                    Sleep::for($attempt * 2)->seconds();

                    continue;
                }

                if ($hasImage && ($isTemporary || $providerStatus === 404)) {
                    throw new OpenRouterException('The AI models that read images are unavailable right now. Try again in a few minutes, or use Add transaction to enter it yourself.', 503);
                }

                [$message, $status] = match ($providerStatus) {
                    401, 403 => [
                        'OpenRouter rejected the API key. Check OPENROUTER_API_KEY in the backend environment.',
                        503,
                    ],
                    402 => [
                        'OpenRouter reports that this account or API key has reached a usage or credit limit.',
                        503,
                    ],
                    429 => [
                        'OpenRouter is rate-limiting this model right now. Wait a little and try again; free models can temporarily run out of capacity.',
                        503,
                    ],
                    400 => [
                        'OpenRouter rejected the request for this model.'
                            .($providerMessage ? ' '.$providerMessage : ' Check the model name and supported request settings.'),
                        502,
                    ],
                    default => [
                        'OpenRouter could not complete this request right now. Please try again shortly.',
                        502,
                    ],
                };

                throw new OpenRouterException($message, $status);
            }

            $choice = $response->json('choices.0');
            $lastFinishReason = is_array($choice) ? ($choice['finish_reason'] ?? null) : null;
            $content = $choice['message']['content'] ?? null;
            if (is_array($content)) {
                $content = collect($content)
                    ->filter(fn ($part) => is_array($part) && ($part['type'] ?? null) === 'text')
                    ->pluck('text')
                    ->filter(fn ($part) => is_string($part) && trim($part) !== '')
                    ->implode("\n");
            }
            if (is_string($content) && trim($content) !== '') {
                return trim($content);
            }
        }

        Log::warning('OpenRouter returned no text content.', [
            'model' => $model,
            'finish_reason' => $lastFinishReason,
        ]);
        throw new OpenRouterException('The selected AI model returned no text. Please try again; if it keeps happening, choose a different OPENROUTER_MODEL in the backend environment.');
    }
}
