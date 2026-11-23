<?php

declare(strict_types=1);

namespace AptosV2\Support;

final class AptosAddress
{
    public static function normalize(string $value): string
    {
        $value = strtolower(trim(str_replace([' ', '-'], '', $value)));
        if ($value !== '' && !str_starts_with($value, '0x')) {
            $value = '0x' . $value;
        }
        if (preg_match('/^0x([0-9a-f]{1,64})$/', $value, $m) !== 1) {
            return $value;
        }
        // Canonical 32-byte form (left-pad) so DB lookups match SDK / explorer strings.
        return '0x' . str_pad($m[1], 64, '0', STR_PAD_LEFT);
    }

    public static function isValid(string $value): bool
    {
        $raw = strtolower(trim(str_replace([' ', '-'], '', $value)));
        if ($raw !== '' && !str_starts_with($raw, '0x')) {
            $raw = '0x' . $raw;
        }

        // Aptos addresses are 1–32 bytes hex (flexible leading zeros).
        return (bool) preg_match('/^0x[0-9a-f]{1,64}$/', $raw);
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function fromUser(array $user): ?string
    {
        $addr = self::normalize((string) ($user['aptos_address'] ?? ''));

        return self::isValid($addr) ? $addr : null;
    }

    /**
     * Native WebAuthn / AIP-66 passkey account address, if registered.
     *
     * @param array<string, mixed> $user
     */
    public static function passkeyFromUser(array $user): ?string
    {
        $addr = self::normalize((string) ($user['aptos_passkey_address'] ?? ''));

        return self::isValid($addr) ? $addr : null;
    }

    /**
     * Active Aptos spend address based on preferred_aptos_wallet.
     * Custodial keys are preserved even when passkey is preferred.
     *
     * @param array<string, mixed> $user
     */
    public static function activeFromUser(array $user): ?string
    {
        $preferred = strtolower(trim((string) ($user['preferred_aptos_wallet'] ?? 'custodial')));
        if ($preferred === 'passkey') {
            return self::passkeyFromUser($user) ?? self::fromUser($user);
        }

        return self::fromUser($user) ?? self::passkeyFromUser($user);
    }

    /** Compare two Aptos addresses ignoring leading-zero padding. */
    public static function equals(string $a, string $b): bool
    {
        if (!self::isValid($a) || !self::isValid($b)) {
            return false;
        }

        return self::normalize($a) === self::normalize($b);
    }
}
