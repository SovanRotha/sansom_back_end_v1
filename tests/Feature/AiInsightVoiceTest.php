<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\User;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiInsightVoiceTest extends TestCase
{
    use RefreshDatabase;

    private const SPEECH_URL = 'https://southeastasia.tts.speech.microsoft.com/*';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.bot_token' => 'test-token',
            'services.openrouter.api_key' => 'test-key',
            'services.openrouter.fallback_models' => [],
            'services.azure_speech.key' => 'speech-key',
            'services.azure_speech.region' => 'southeastasia',
            'services.azure_speech.voice' => 'km-KH-SreymomNeural',
        ]);
        Http::preventStrayRequests();

        $user = User::factory()->create();
        NotificationPreference::query()->create(['user_id' => $user->id, 'telegram_enabled' => true, 'telegram_chat_id' => '100']);
    }

    public function test_daily_recommendations_are_sent_as_text_and_then_read_aloud_in_khmer(): void
    {
        Http::fake([
            'https://openrouter.ai/*' => $this->insights('អ្នកចាយលើម្ហូប 12 ដុល្លារ <ច្រើន> & ល្អ'),
            self::SPEECH_URL => Http::response('OggS voice'),
            'https://api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $this->artisan('ai:insights:daily')->assertSuccessful();

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'tts.speech.microsoft.com')
            && $request->hasHeader('Ocp-Apim-Subscription-Key', 'speech-key')
            && $request->hasHeader('X-Microsoft-OutputFormat', 'ogg-48khz-16bit-mono-opus')
            && str_contains($request->body(), '<voice name="km-KH-SreymomNeural">អ្នកចាយលើម្ហូប 12 ដុល្លារ &lt;ច្រើន&gt; &amp; ល្អ</voice>'));
        $this->assertSame(['sendMessage', 'sendVoice'], $this->telegramMethods());
        $voice = collect($this->telegramRequests()[1]->data())->pluck('contents', 'name');
        $this->assertEquals(['voice' => 'OggS voice', 'chat_id' => '100'], $voice->all());
    }

    public function test_recommendations_without_khmer_speech_are_sent_as_text_only(): void
    {
        Http::fake([
            'https://openrouter.ai/*' => $this->insights(null),
            'https://api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $this->artisan('ai:insights:daily')->assertSuccessful();

        $this->assertSame(['sendMessage'], $this->telegramMethods());
        $this->assertArrayNotHasKey('voice_km', Notification::query()->sole()->data);
    }

    public function test_without_a_speech_key_the_recommendations_are_sent_as_text_only(): void
    {
        config(['services.azure_speech.key' => null]);
        Http::fake([
            'https://openrouter.ai/*' => $this->insights('អ្នកសន្សំបានល្អ'),
            'https://api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $this->artisan('ai:insights:daily')->assertSuccessful();

        $this->assertSame(['sendMessage'], $this->telegramMethods());
    }

    public function test_the_text_still_arrives_when_speech_fails(): void
    {
        Http::fake([
            'https://openrouter.ai/*' => $this->insights('អ្នកសន្សំបានល្អ'),
            self::SPEECH_URL => Http::response('', 500),
            'https://api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $this->artisan('ai:insights:daily')->assertSuccessful();

        $this->assertSame(['sendMessage'], $this->telegramMethods());
    }

    private function insights(?string $speech): PromiseInterface
    {
        $content = [
            ...($speech === null ? [] : ['voice_km' => $speech]),
            'insights' => [[
                'insight_type' => 'spending', 'title' => 'Food is rising', 'content' => 'What I noticed: more on food.', 'priority' => 'medium',
                'period_start' => null, 'period_end' => null,
            ]],
        ];

        return Http::response(['choices' => [['message' => ['content' => json_encode($content, JSON_UNESCAPED_UNICODE)]]]]);
    }

    /** @return list<Request> */
    private function telegramRequests(): array
    {
        return Http::recorded(fn (Request $request) => str_starts_with($request->url(), 'https://api.telegram.org/'))
            ->map(fn (array $pair) => $pair[0])
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function telegramMethods(): array
    {
        return array_map(fn (Request $request) => basename(parse_url($request->url(), PHP_URL_PATH)), $this->telegramRequests());
    }
}
