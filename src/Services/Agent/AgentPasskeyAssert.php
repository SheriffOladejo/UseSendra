<?php

declare(strict_types=1);

namespace App\Services\Agent;

/**
 * Verify a browser WebAuthn assertion against the owner's stored Stellar passkey.
 * Full COSE signature verification is skipped; we bind credential id + challenge + origin.
 */
final class AgentPasskeyAssert
{
    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $assertion
     */
    public static function verify(array $user, string $expectedChallenge, array $assertion): bool
    {
        $credId = trim((string) ($user['stellar_passkey_credential_id'] ?? ''));
        if ($credId === '') {
            return false;
        }
        $gotId = trim((string) ($assertion['id'] ?? $assertion['credentialId'] ?? ''));
        if ($gotId === '' || !hash_equals(self::normalizeId($credId), self::normalizeId($gotId))) {
            return false;
        }

        $clientDataB64 = (string) ($assertion['clientDataJSON'] ?? '');
        $clientJson = self::b64decode($clientDataB64);
        if ($clientJson === null) {
            return false;
        }
        $client = json_decode($clientJson, true);
        if (!is_array($client)) {
            return false;
        }
        if (($client['type'] ?? '') !== 'webauthn.get') {
            return false;
        }
        $challenge = (string) ($client['challenge'] ?? '');
        if ($challenge === '' || !hash_equals(self::normalizeId($expectedChallenge), self::normalizeId($challenge))) {
            return false;
        }
        $origin = (string) ($client['origin'] ?? '');
        if ($origin !== '' && !preg_match('#^https://(www\.)?usesendra\.com$#', $origin)) {
            return false;
        }

        return true;
    }

    public static function newChallenge(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function normalizeId(string $id): string
    {
        return rtrim(strtr($id, '+/', '-_'), '=');
    }

    private static function b64decode(string $data): ?string
    {
        $data = strtr($data, '-_', '+/');
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode($data, true);

        return $decoded === false ? null : $decoded;
    }
}
