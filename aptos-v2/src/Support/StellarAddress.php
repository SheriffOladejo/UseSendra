<?php

declare(strict_types=1);

namespace AptosV2\Support;

final class StellarAddress
{
    /**
     * Strip WhatsApp wrapping / paste noise (spaces, hyphens, zero-width) and uppercase.
     */
    public static function normalize(string $s): string
    {
        $s = trim($s);
        $s = preg_replace('/[\s\-_\x{200B}\x{FEFF}]+/u', '', $s) ?? $s;

        return strtoupper($s);
    }

    public static function isValid(string $s): bool
    {
        $s = self::normalize($s);

        return (bool) preg_match('/^[GC][A-Z2-7]{55}$/', $s);
    }

    public static function isContract(string $s): bool
    {
        $s = self::normalize($s);

        return self::isValid($s) && $s[0] === 'C';
    }

    public static function isClassic(string $s): bool
    {
        $s = self::normalize($s);

        return self::isValid($s) && $s[0] === 'G';
    }

    public static function fromUser(array $user): ?string
    {
        $addr = self::normalize((string) ($user['stellar_address'] ?? ''));

        return $addr !== '' && self::isValid($addr) ? $addr : null;
    }

    /**
     * OpenZeppelin Smart Account (passkey) C-address, if registered.
     *
     * @param array<string, mixed> $user
     */
    public static function passkeyFromUser(array $user): ?string
    {
        $addr = self::normalize((string) ($user['stellar_passkey_address'] ?? ''));

        return $addr !== '' && self::isContract($addr) ? $addr : null;
    }

    /**
     * Active Stellar spend address based on preferred_stellar_wallet.
     * Custodial keys are preserved even when passkey is preferred.
     * Inbound still uses shared G + memo; sweep targets this address.
     *
     * @param array<string, mixed> $user
     */
    public static function activeFromUser(array $user): ?string
    {
        $preferred = strtolower(trim((string) ($user['preferred_stellar_wallet'] ?? 'custodial')));
        if ($preferred === 'passkey') {
            return self::passkeyFromUser($user) ?? self::fromUser($user);
        }

        return self::fromUser($user) ?? self::passkeyFromUser($user);
    }
}
