<?php

namespace App\Services;

use Illuminate\Http\Request;

/**
 * What a request came from: a computer, phone or tablet, its system and browser. The Sansom
 * app says so itself in the X-Sansom-Device header, with the phone's model; for browsers the
 * user agent is read.
 */
class DeviceDetector
{
    public const HEADER = 'X-Sansom-Device';

    public const TYPES = ['computer', 'phone', 'tablet', 'other'];

    /** @return array{device_type: string, device_name: string|null, os: string|null, browser: string|null, user_agent: string|null} */
    public function describe(Request $request): array
    {
        $agent = $this->clean((string) $request->userAgent(), 500);
        $fromApp = $this->fromAppHeader((string) $request->header(self::HEADER));

        return [...$this->fromUserAgent($agent), ...array_filter($fromApp), 'user_agent' => $agent];
    }

    /**
     * Such as "type=phone; model=iPhone 15 Pro; os=iOS 18.2; app=Sansom app".
     *
     * @return array{device_type?: string, device_name?: string|null, os?: string|null, browser?: string|null}
     */
    private function fromAppHeader(string $header): array
    {
        if (trim($header) === '') {
            return [];
        }

        $parts = [];
        foreach (explode(';', $header) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $parts[strtolower(trim($key))] = $this->clean($value, 100);
        }
        $type = in_array($parts['type'] ?? null, self::TYPES, true) ? $parts['type'] : null;

        return array_filter([
            'device_type' => $type,
            'device_name' => $parts['model'] ?? null,
            'os' => $this->clean($parts['os'] ?? '', 50),
            'browser' => $this->clean($parts['app'] ?? '', 50),
        ], fn (?string $value): bool => $value !== null);
    }

    /** @return array{device_type: string, device_name: string|null, os: string|null, browser: string|null} */
    private function fromUserAgent(?string $agent): array
    {
        $agent ??= '';

        // The Sansom app before it sent its own header: React Native's network libraries.
        if (preg_match('/okhttp/i', $agent)) {
            return ['device_type' => 'phone', 'device_name' => 'Android phone', 'os' => 'Android', 'browser' => 'Sansom app'];
        }
        if (preg_match('/CFNetwork.*Darwin/i', $agent)) {
            return ['device_type' => 'phone', 'device_name' => 'iPhone', 'os' => 'iOS', 'browser' => 'Sansom app'];
        }

        $os = $this->os($agent);
        $type = match (true) {
            $agent === '' || (bool) preg_match('/bot|crawl|spider|curl|wget|python|postman|insomnia|axios|go-http|java\//i', $agent) => 'other',
            (bool) preg_match('/iPad|Tablet|PlayBook|Silk|Kindle/i', $agent),
            preg_match('/Android/i', $agent) && ! preg_match('/Mobile/i', $agent) => 'tablet',
            (bool) preg_match('/Mobi|iPhone|iPod|Android|Windows Phone/i', $agent) => 'phone',
            default => 'computer',
        };

        return ['device_type' => $type, 'device_name' => $this->deviceName($agent, $type), 'os' => $os, 'browser' => $this->browser($agent)];
    }

    private function os(string $agent): ?string
    {
        return match (true) {
            (bool) preg_match('/iPhone OS (\d+)[_.](\d+)/', $agent, $m) => "iOS {$m[1]}.{$m[2]}",
            (bool) preg_match('/iPad.*CPU OS (\d+)[_.](\d+)/', $agent, $m) => "iPadOS {$m[1]}.{$m[2]}",
            (bool) preg_match('/Android (\d+(?:\.\d+)?)/', $agent, $m) => "Android {$m[1]}",
            str_contains($agent, 'Windows NT') => 'Windows',
            str_contains($agent, 'CrOS') => 'ChromeOS',
            str_contains($agent, 'Mac OS X') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };
    }

    private function browser(string $agent): ?string
    {
        return match (true) {
            str_contains($agent, 'Edg') => 'Edge',
            (bool) preg_match('/OPR\/|Opera/', $agent) => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            (bool) preg_match('/Firefox|FxiOS/', $agent) => 'Firefox',
            (bool) preg_match('/CriOS|Chrome\//', $agent) => 'Chrome',
            (bool) preg_match('/Version\/[\d.]+.*Safari/', $agent) => 'Safari',
            default => null,
        };
    }

    private function deviceName(string $agent, string $type): ?string
    {
        return match (true) {
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Android') => $type === 'tablet' ? 'Android tablet' : 'Android phone',
            str_contains($agent, 'CrOS') => 'Chromebook',
            str_contains($agent, 'Macintosh') => 'Mac',
            str_contains($agent, 'Windows NT') => 'Windows PC',
            str_contains($agent, 'Linux') && $type === 'computer' => 'Linux computer',
            default => null,
        };
    }

    /** Plain text only, and not longer than the column. */
    private function clean(string $value, int $length): ?string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
