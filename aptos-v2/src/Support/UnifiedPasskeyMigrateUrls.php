<?php

declare(strict_types=1);

namespace AptosV2\Support;

use App\Services\PinConfirmTokenService;

/**
 * Tokenized URL for forced custodial→passkey migration setup.
 */
final class UnifiedPasskeyMigrateUrls
{
    public static function buildSetupUrl(string $phone, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 30 * 60;
        $base = V2PinConfirmUrls::publicBaseUrl();
        $token = PinConfirmTokenService::issueUnifiedPasskeyMigrate($phone, $expiresAt);

        return rtrim($base, '/') . '/unified-passkey-setup.php?token=' . rawurlencode($token);
    }
}
