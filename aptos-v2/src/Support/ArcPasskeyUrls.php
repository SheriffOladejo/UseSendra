<?php

declare(strict_types=1);

namespace AptosV2\Support;

use App\Services\PinConfirmTokenService;

/**
 * Signed URLs for Arc Circle Modular Wallet (passkey) setup + tx confirm.
 */
final class ArcPasskeyUrls
{
    public static function buildSetupUrl(string $phone, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 30 * 60;
        $base = V2PinConfirmUrls::publicBaseUrl();
        $token = PinConfirmTokenService::issueArcPasskey($phone, $expiresAt);

        return rtrim($base, '/') . '/arc-passkey-setup.php?token=' . rawurlencode($token);
    }

    public static function buildConfirmUrl(string $pendingId, string $phone, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 5 * 60;
        $base = V2PinConfirmUrls::publicBaseUrl();
        $token = PinConfirmTokenService::issueArcPasskeyConfirm($pendingId, $phone, $expiresAt);

        return rtrim($base, '/') . '/confirm-arc-passkey.php?token=' . rawurlencode($token);
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function userHasPasskey(array $user): bool
    {
        if (ArcAddress::passkeyFromUser($user) === null) {
            return false;
        }
        $cred = trim((string) ($user['arc_passkey_credential_json'] ?? ''));

        return $cred !== '' && $cred !== 'null' && $cred !== '{}';
    }

    /**
     * Prefer passkey for Arc send/sell (skips PIN) when the user opted in.
     *
     * @param array<string, mixed> $user
     */
    public static function shouldUsePasskeyForArc(array $user): bool
    {
        $preferred = strtolower(trim((string) ($user['preferred_arc_wallet'] ?? 'custodial')));

        return $preferred === 'passkey' && self::userHasPasskey($user);
    }
}
