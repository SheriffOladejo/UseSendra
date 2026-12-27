<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Services\PinConfirmTokenService;

final class AgentDashboardSession
{
    public const COOKIE = 'sendra_agent_dash';
    public const TTL = 7200;

    public static function issue(string $phone): void
    {
        $exp = time() + self::TTL;
        $payload = $phone . '|' . $exp;
        $sig = hash_hmac('sha256', $payload, PinConfirmTokenService::secret());
        $value = rtrim(strtr(base64_encode($payload . '|' . $sig), '+/', '-_'), '=');
        setcookie(self::COOKIE, $value, [
            'expires' => $exp,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE] = $value;
    }

    public static function phone(): ?string
    {
        $raw = (string) ($_COOKIE[self::COOKIE] ?? '');
        if ($raw === '') {
            return null;
        }
        $pad = strlen($raw) % 4;
        if ($pad > 0) {
            $raw .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($raw, '-_', '+/'), true);
        if (!is_string($decoded)) {
            return null;
        }
        $parts = explode('|', $decoded);
        if (count($parts) !== 3) {
            return null;
        }
        [$phone, $exp, $sig] = $parts;
        if ($phone === '' || (int) $exp < time()) {
            return null;
        }
        $expected = hash_hmac('sha256', $phone . '|' . $exp, PinConfirmTokenService::secret());
        if (!hash_equals($expected, $sig)) {
            return null;
        }

        return $phone;
    }
}
