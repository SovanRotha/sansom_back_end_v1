<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Reads Khmer text aloud with Azure AI Speech, in the same voice as Sansom's videos.
 */
class KhmerSpeech
{
    /** Longer text makes a voice message too long to listen to. */
    public const MAX_CHARACTERS = 1200;

    public function isConfigured(): bool
    {
        return filled(config('services.azure_speech.key'))
            && preg_match('/^[a-z0-9]+$/', (string) config('services.azure_speech.region')) === 1;
    }

    /**
     * The text as Ogg Opus audio, the format Telegram plays as a voice message, or null when
     * speech is not set up or the service fails.
     */
    public function synthesize(string $text): ?string
    {
        $text = trim(mb_substr($text, 0, self::MAX_CHARACTERS));
        if ($text === '' || ! $this->isConfigured()) {
            return null;
        }

        $region = config('services.azure_speech.region');
        $voice = (string) config('services.azure_speech.voice');
        $ssml = '<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" xml:lang="km-KH">'
            .'<voice name="'.htmlspecialchars($voice, ENT_XML1 | ENT_QUOTES).'">'
            .htmlspecialchars($text, ENT_XML1 | ENT_QUOTES)
            .'</voice></speak>';

        try {
            $response = Http::timeout(20)
                ->withHeaders([
                    'Ocp-Apim-Subscription-Key' => config('services.azure_speech.key'),
                    'X-Microsoft-OutputFormat' => 'ogg-48khz-16bit-mono-opus',
                    'User-Agent' => 'Sansom',
                ])
                ->withBody($ssml, 'application/ssml+xml')
                ->post("https://{$region}.tts.speech.microsoft.com/cognitiveservices/v1");

            if (! $response->successful() || $response->body() === '') {
                Log::warning('Khmer speech failed.', ['status' => $response->status()]);

                return null;
            }

            return $response->body();
        } catch (\Throwable $exception) {
            Log::warning('Khmer speech failed.', ['exception' => $exception::class]);

            return null;
        }
    }
}
