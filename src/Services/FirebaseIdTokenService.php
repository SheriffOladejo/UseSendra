<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Verifies Firebase Auth ID tokens (phone OTP) using Google's public certs.
 */
final class FirebaseIdTokenService
{
    private const CERTS_URL = 'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com';
    private const CERTS_CACHE_TTL = 3600;

    private string $projectId;

    public function __construct(?string $projectId = null)
    {
        $this->projectId = trim((string) (
            $projectId
            ?? ($_ENV['FIREBASE_PROJECT_ID'] ?? getenv('FIREBASE_PROJECT_ID') ?: '')
        ));
        if ($this->projectId === '') {
            $creds = $this->loadServiceAccount();
            $this->projectId = trim((string) ($creds['project_id'] ?? ''));
        }
    }

    public function isConfigured(): bool
    {
        return $this->projectId !== '';
    }

    /**
     * @return array{ok: bool, error?: string, uid?: string, phone_e164?: string, phone_digits?: string}
     */
    public function verifyIdToken(string $idToken): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'Firebase is not configured.'];
        }

        $idToken = trim($idToken);
        if ($idToken === '' || substr_count($idToken, '.') !== 2) {
            return ['ok' => false, 'error' => 'Invalid authentication token.'];
        }

        [$h64, $p64, $s64] = explode('.', $idToken, 3);
        $headerJson = $this->b64UrlDecode($h64);
        $payloadJson = $this->b64UrlDecode($p64);
        if ($headerJson === null || $payloadJson === null) {
            return ['ok' => false, 'error' => 'Invalid authentication token.'];
        }

        $header = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);
        if (!is_array($header) || !is_array($payload)) {
            return ['ok' => false, 'error' => 'Invalid authentication token.'];
        }

        if (($header['alg'] ?? '') !== 'RS256') {
            return ['ok' => false, 'error' => 'Unsupported token algorithm.'];
        }

        $kid = trim((string) ($header['kid'] ?? ''));
        if ($kid === '') {
            return ['ok' => false, 'error' => 'Invalid authentication token.'];
        }

        $certs = $this->fetchCerts();
        if ($certs === null || empty($certs[$kid])) {
            return ['ok' => false, 'error' => 'Could not validate authentication token. Try again.'];
        }

        $signature = $this->b64UrlDecodeRaw($s64);
        if ($signature === null) {
            return ['ok' => false, 'error' => 'Invalid authentication token.'];
        }

        $ok = openssl_verify(
            $h64 . '.' . $p64,
            $signature,
            $certs[$kid],
            OPENSSL_ALGO_SHA256
        );
        if ($ok !== 1) {
            return ['ok' => false, 'error' => 'Authentication token signature is invalid.'];
        }

        $now = time();
        $exp = (int) ($payload['exp'] ?? 0);
        $iat = (int) ($payload['iat'] ?? 0);
        $authTime = (int) ($payload['auth_time'] ?? 0);
        if ($exp < $now || $iat > ($now + 60) || $authTime > ($now + 60)) {
            return ['ok' => false, 'error' => 'Authentication token has expired. Request a new code.'];
        }

        $aud = (string) ($payload['aud'] ?? '');
        $iss = (string) ($payload['iss'] ?? '');
        $expectedIss = 'https://securetoken.google.com/' . $this->projectId;
        if ($aud !== $this->projectId || $iss !== $expectedIss) {
            return ['ok' => false, 'error' => 'Authentication token is for the wrong project.'];
        }

        if (empty($payload['sub']) || !is_string($payload['sub'])) {
            return ['ok' => false, 'error' => 'Authentication token is missing subject.'];
        }

        if (($payload['firebase']['sign_in_provider'] ?? '') !== 'phone'
            && empty($payload['phone_number'])) {
            return ['ok' => false, 'error' => 'Phone verification is required.'];
        }

        $phoneE164 = trim((string) ($payload['phone_number'] ?? ''));
        if ($phoneE164 === '' || !str_starts_with($phoneE164, '+')) {
            return ['ok' => false, 'error' => 'Verified phone number missing from token.'];
        }

        $digits = preg_replace('/\D+/', '', $phoneE164) ?? '';
        if ($digits === '') {
            return ['ok' => false, 'error' => 'Verified phone number is invalid.'];
        }

        return [
            'ok' => true,
            'uid' => (string) $payload['sub'],
            'phone_e164' => $phoneE164,
            'phone_digits' => $digits,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function loadServiceAccount(): array
    {
        $path = trim((string) (
            $_ENV['FIREBASE_CREDENTIALS_PATH']
            ?? getenv('FIREBASE_CREDENTIALS_PATH')
            ?: ''
        ));
        if ($path === '' || !is_readable($path)) {
            $json = trim((string) (
                $_ENV['FIREBASE_CREDENTIALS_JSON']
                ?? getenv('FIREBASE_CREDENTIALS_JSON')
                ?: ''
            ));
            if ($json === '') {
                return [];
            }
            $decoded = json_decode($json, true);

            return is_array($decoded) ? $decoded : [];
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return ?array<string, string> kid => PEM cert
     */
    private function fetchCerts(): ?array
    {
        $cacheFile = sys_get_temp_dir() . '/sendra_firebase_certs_' . md5($this->projectId) . '.json';
        if (is_readable($cacheFile) && (filemtime($cacheFile) ?: 0) > (time() - self::CERTS_CACHE_TTL)) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && $cached !== []) {
                return $cached;
            }
        }

        $ch = curl_init(self::CERTS_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($body) || $code !== 200) {
            return null;
        }

        $certs = json_decode($body, true);
        if (!is_array($certs) || $certs === []) {
            return null;
        }

        @file_put_contents($cacheFile, json_encode($certs));

        return $certs;
    }

    private function b64UrlDecode(string $data): ?string
    {
        $raw = $this->b64UrlDecodeRaw($data);

        return $raw === null ? null : $raw;
    }

    private function b64UrlDecodeRaw(string $data): ?string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
