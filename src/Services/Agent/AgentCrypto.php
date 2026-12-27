<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Services\PinConfirmTokenService;

/**
 * Encrypt agent API keys at rest until the owner reveals them once.
 */
final class AgentCrypto
{
    public static function encrypt(string $plain): string
    {
        $key = hash('sha256', PinConfirmTokenService::secret(), true);
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if (!is_string($cipher) || $tag === '') {
            throw new \RuntimeException('Failed to encrypt agent key');
        }

        return rtrim(strtr(base64_encode($iv . $tag . $cipher), '+/', '-_'), '=');
    }

    public static function decrypt(string $packed): ?string
    {
        $raw = base64_decode(strtr($packed, '-_', '+/'), true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $key = hash('sha256', PinConfirmTokenService::secret(), true);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

        return is_string($plain) ? $plain : null;
    }
}
