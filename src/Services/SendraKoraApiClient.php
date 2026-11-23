<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Kora (Korapay) merchant API client.
 *
 * Cloudflare WAF blocks the default libcurl User-Agent ("curl/…") with
 * HTTP 403 "Access temporarily unavailable". Every request must send
 * {@see self::USER_AGENT}.
 *
 * Base: https://api.korapay.com/merchant/api/v1
 * Auth: Authorization: Bearer sk_… (secret) or pk_… (public; misc utilities)
 */
final class SendraKoraApiClient
{
    public const BASE_URL = 'https://api.korapay.com/merchant/api/v1';

    /** Stable UA — required to pass Kora's Cloudflare edge. */
    public const USER_AGENT = 'Mozilla/5.0 (compatible; UseSendra/1.0; +https://usesendra.com)';

    public static function isConfigured(): bool
    {
        return self::secretKey() !== '' && self::publicKey() !== '';
    }

    public static function secretKey(): string
    {
        return trim((string) (getenv('KORA_SECRET_KEY') ?: ($_ENV['KORA_SECRET_KEY'] ?? '')));
    }

    public static function publicKey(): string
    {
        return trim((string) (getenv('KORA_PUBLIC_KEY') ?: ($_ENV['KORA_PUBLIC_KEY'] ?? '')));
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $extraHeaders
     * @return array{success: bool, http_status: int, data?: array<string, mixed>, error?: string, raw?: string}
     */
    public static function request(
        string $method,
        string $path,
        ?array $body = null,
        string $auth = 'secret',
        array $extraHeaders = []
    ): array {
        $token = $auth === 'public' ? self::publicKey() : self::secretKey();
        if ($token === '') {
            return ['success' => false, 'http_status' => 0, 'error' => 'Kora API key not configured'];
        }

        $url = self::BASE_URL . (str_starts_with($path, '/') ? $path : '/' . $path);
        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: ' . self::USER_AGENT,
        ];
        foreach ($extraHeaders as $k => $v) {
            $headers[] = $k . ': ' . $v;
        }

        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_CONNECTTIMEOUT => 15,
            // Prefer IPv4 (dashboard whitelist historically started with the VPS IPv4).
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES);
        }
        curl_setopt_array($ch, $opts);

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            return ['success' => false, 'http_status' => $status, 'error' => 'curl: ' . $err];
        }

        $rawStr = is_string($raw) ? $raw : '';
        if ($status === 403 && str_contains($rawStr, 'Access temporarily unavailable')) {
            return [
                'success' => false,
                'http_status' => 403,
                'error' => 'Cloudflare blocked request (check User-Agent / IP allowlist)',
                'raw' => substr($rawStr, 0, 300),
            ];
        }

        $decoded = $rawStr !== '' ? json_decode($rawStr, true) : null;
        if (!is_array($decoded)) {
            return [
                'success' => false,
                'http_status' => $status,
                'error' => 'Invalid JSON response',
                'raw' => substr($rawStr, 0, 500),
            ];
        }

        if ($status >= 200 && $status < 300 && ($decoded['status'] ?? true) !== false) {
            return ['success' => true, 'http_status' => $status, 'data' => $decoded];
        }

        $message = (string) ($decoded['message'] ?? $decoded['error'] ?? 'Kora error');

        return [
            'success' => false,
            'http_status' => $status,
            'error' => $message,
            'data' => $decoded,
        ];
    }

    /** @return array{success: bool, http_status: int, data?: array<string, mixed>, error?: string} */
    public static function balances(): array
    {
        return self::request('GET', '/balances', null, 'secret');
    }

    /**
     * List banks for a country (uses public key).
     *
     * @return array{success: bool, http_status: int, data?: array<string, mixed>, error?: string}
     */
    public static function listBanks(string $countryCode): array
    {
        $cc = strtoupper(trim($countryCode));

        return self::request('GET', '/misc/banks?countryCode=' . rawurlencode($cc), null, 'public');
    }

    /**
     * List mobile-money operators for a country (uses public key).
     *
     * @return array{success: bool, http_status: int, data?: array<string, mixed>, error?: string}
     */
    public static function listMobileMoney(string $countryCode): array
    {
        $cc = strtoupper(trim($countryCode));

        return self::request('GET', '/misc/mobile-money?countryCode=' . rawurlencode($cc), null, 'public');
    }

    /**
     * Fetch a conversion rate quote (secret key). Reference is required by Kora.
     *
     * @return array{success: bool, http_status: int, data?: array<string, mixed>, error?: string}
     */
    public static function conversionRates(
        string $fromCurrency,
        string $toCurrency,
        float|int|string $amount,
        ?string $reference = null
    ): array {
        $reference = $reference ?? ('sendra-rate-' . bin2hex(random_bytes(8)));

        return self::request('POST', '/conversions/rates', [
            'reference' => $reference,
            'from_currency' => strtoupper($fromCurrency),
            'to_currency' => strtoupper($toCurrency),
            'amount' => $amount,
        ], 'secret');
    }

    /**
     * Initiate a payout / disburse (secret key).
     *
     * @param array<string, mixed> $payload
     * @return array{success: bool, http_status: int, data?: array<string, mixed>, error?: string}
     */
    public static function disburse(array $payload): array
    {
        return self::request('POST', '/transactions/disburse', $payload, 'secret');
    }
}
