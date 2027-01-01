<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Checks the sign-in token that Google's "Sign in with Google" button gives the website.
 * Google itself reads the token, so no Google library or secret is needed; only the client ID.
 */
class GoogleIdTokens
{
    private const TOKEN_INFO_URL = 'https://oauth2.googleapis.com/tokeninfo';

    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    public function isConfigured(): bool
    {
        return $this->clientId() !== '';
    }

    /**
     * The person's Google account, if the token is genuine, made for Sansom, unexpired, and for a verified email.
     *
     * @return array{id: string, email: string, name: string}|null
     */
    public function verify(string $credential): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $response = Http::timeout(8)->acceptJson()->get(self::TOKEN_INFO_URL, ['id_token' => $credential]);
        } catch (Throwable $exception) {
            Log::warning('Google sign-in could not reach Google.', ['error' => $exception->getMessage()]);

            return null;
        }

        $claims = $response->successful() ? $response->json() : null;
        if (! is_array($claims)
            || ($claims['aud'] ?? null) !== $this->clientId()
            || ! in_array($claims['iss'] ?? null, self::ISSUERS, true)
            || ! in_array($claims['email_verified'] ?? null, [true, 'true'], true)
            || (int) ($claims['exp'] ?? 0) <= time()
            || ! is_string($claims['sub'] ?? null) || $claims['sub'] === ''
            || ! is_string($claims['email'] ?? null) || ! filter_var($claims['email'], FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $email = mb_strtolower($claims['email']);
        $name = is_string($claims['name'] ?? null) && trim($claims['name']) !== '' ? trim($claims['name']) : strstr($email, '@', true);

        return ['id' => $claims['sub'], 'email' => $email, 'name' => mb_substr($name, 0, 255)];
    }

    private function clientId(): string
    {
        return (string) config('services.google.client_id');
    }
}
