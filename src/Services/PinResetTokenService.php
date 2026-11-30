<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Short-lived signed tokens for the multi-step PIN reset flow.
 */
final class PinResetTokenService
{
    private const VERSION = 1;

    public const STEP_OTP = 'otp';
    public const STEP_KYC = 'kyc';

    public static function secret(): string
    {
        $dedicated = trim((string) ($_ENV['PIN_RESET_SECRET'] ?? getenv('PIN_RESET_SECRET') ?: ''));
        if ($dedicated !== '') {
            return $dedicated;
        }

        return PinConfirmTokenService::secret();
    }

    public static function issue(string $step, string $phoneDigits, int $ttlSeconds = 1800): string
    {
        $payload = [
            'v' => self::VERSION,
            'purpose' => 'pin_reset',
            'step' => $step,
            'phone' => $phoneDigits,
            'exp' => time() + max(60, $ttlSeconds),
            'jti' => bin2hex(random_bytes(8)),
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('Failed to encode PIN reset token');
        }

        $body = self::base64UrlEncode($json);
        $sig = hash_hmac('sha256', $body, self::secret());

        return $body . '.' . $sig;
    }

    /**
     * @return ?array{step: string, phone: string, exp: int, jti: string}
     */
    public static function verify(string $token, ?string $requiredStep = null): ?array
    {
        $token = trim($token);
        if ($token === '' || !str_contains($token, '.')) {
            return null;
        }

        [$body, $sig] = explode('.', $token, 2);
        if ($body === '' || $sig === '') {
            return null;
        }

        $secret = self::secret();
        if ($secret === '') {
            return null;
        }

        $expected = hash_hmac('sha256', $body, $secret);
        if (!hash_equals($expected, $sig)) {
            return null;
        }

        $json = self::base64UrlDecode($body);
        if ($json === null) {
            return null;
        }

        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }

        if ((int) ($data['v'] ?? 0) !== self::VERSION) {
            return null;
        }
        if (($data['purpose'] ?? '') !== 'pin_reset') {
            return null;
        }

        $step = trim((string) ($data['step'] ?? ''));
        $phone = preg_replace('/\D+/', '', (string) ($data['phone'] ?? '')) ?? '';
        $exp = (int) ($data['exp'] ?? 0);
        $jti = trim((string) ($data['jti'] ?? ''));

        if ($phone === '' || $exp < time() || $jti === '') {
            return null;
        }

        if (!in_array($step, [self::STEP_OTP, self::STEP_KYC], true)) {
            return null;
        }

        if ($requiredStep !== null && $step !== $requiredStep) {
            return null;
        }

        return [
            'step' => $step,
            'phone' => $phone,
            'exp' => $exp,
            'jti' => $jti,
        ];
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): ?string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
