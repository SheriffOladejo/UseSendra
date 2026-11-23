<?php

declare(strict_types=1);

namespace AptosV2\Support;

use App\Models\User;
use AptosV2\Core\StepContext;

/**
 * Chat opt-in / opt-out for non-custodial (passkey) wallets.
 * Opt-in uses Arc-as-root unified setup (one Face ID → Arc + Aptos + Stellar).
 */
final class PasskeyPreference
{
    public const CHAIN_APTOS = 'aptos';
    public const CHAIN_STELLAR = 'stellar';
    public const CHAIN_ARC = 'arc';

    public static function normalizeCommand(string $messageLower): string
    {
        $m = strtolower(trim($messageLower));
        $m = str_replace(['-', '_'], ' ', $m);

        return preg_replace('/\s+/', ' ', $m) ?? $m;
    }

    public static function isOptInMessage(string $messageLower): bool
    {
        $m = self::normalizeCommand($messageLower);

        return $m === 'opt in passkey' || $m === 'optin passkey';
    }

    public static function isOptOutMessage(string $messageLower): bool
    {
        $m = self::normalizeCommand($messageLower);

        return $m === 'opt out passkey' || $m === 'optout passkey';
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function preferredField(string $chain): string
    {
        return match ($chain) {
            self::CHAIN_STELLAR => 'preferred_stellar_wallet',
            self::CHAIN_ARC => 'preferred_arc_wallet',
            default => 'preferred_aptos_wallet',
        };
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function prefersPasskey(array $user, string $chain): bool
    {
        $field = self::preferredField($chain);
        $preferred = strtolower(trim((string) ($user[$field] ?? 'custodial')));

        return $preferred === 'passkey';
    }

    /**
     * True when the user has opted into passkeys on any native chain.
     *
     * @param array<string, mixed> $user
     */
    public static function isOptedIn(array $user): bool
    {
        return self::prefersPasskey($user, self::CHAIN_APTOS)
            || self::prefersPasskey($user, self::CHAIN_STELLAR)
            || self::prefersPasskey($user, self::CHAIN_ARC);
    }

    public static function optIn(User $users, string $phone): void
    {
        $users->update($phone, [
            'preferred_aptos_wallet' => 'passkey',
            'preferred_stellar_wallet' => 'passkey',
            'preferred_arc_wallet' => 'passkey',
        ]);
    }

    public static function optOut(User $users, string $phone): void
    {
        $users->update($phone, [
            'preferred_aptos_wallet' => 'custodial',
            'preferred_stellar_wallet' => 'custodial',
            'preferred_arc_wallet' => 'custodial',
        ]);
    }

    /**
     * If the user prefers passkey for this chain but has not registered one yet,
     * send the unified (Arc-as-root) setup CTA and return true.
     *
     * @param array<string, mixed> $user
     */
    public static function promptSetupIfNeeded(StepContext $ctx, string $chain, ?array $user = null): bool
    {
        $user ??= $ctx->user;
        if (!self::prefersPasskey($user, $chain)) {
            return false;
        }

        $missing = match ($chain) {
            self::CHAIN_STELLAR => StellarAddress::passkeyFromUser($user) === null,
            self::CHAIN_ARC => ArcAddress::passkeyFromUser($user) === null,
            default => AptosAddress::passkeyFromUser($user) === null,
        };
        if (!$missing) {
            return false;
        }

        // Prefer unified setup whenever any chain is still missing.
        UnifiedPasskeyUrls::promptSetup($ctx->whatsapp(), $ctx->from, $user);

        return true;
    }
}
