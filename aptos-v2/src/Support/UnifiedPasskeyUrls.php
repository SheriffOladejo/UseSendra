<?php

declare(strict_types=1);

namespace AptosV2\Support;

use App\Services\PinConfirmTokenService;
use App\Services\WhatsAppService;

/**
 * Arc-as-root unified passkey: one Face ID registers Arc (Circle), then reuses
 * that credential for Aptos + Stellar.
 */
final class UnifiedPasskeyUrls
{
    /** Android: How to Set Up Google Passkeys */
    public const TUTORIAL_ANDROID_URL = 'https://youtu.be/8QIrFBdTY9c';

    /** iPhone: How to Enable AutoFill Passkeys */
    public const TUTORIAL_IOS_URL = 'https://youtu.be/xa8Gv-V3Gw4';

    public static function buildSetupUrl(string $phone, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 30 * 60;
        $base = V2PinConfirmUrls::publicBaseUrl();
        $token = PinConfirmTokenService::issueUnifiedPasskey($phone, $expiresAt);

        return rtrim($base, '/') . '/unified-passkey-setup.php?token=' . rawurlencode($token);
    }

    /**
     * Landing page that detects iOS/Android in the browser and redirects
     * to the matching YouTube tutorial.
     */
    public static function buildTutorialUrl(): string
    {
        return rtrim(V2PinConfirmUrls::publicBaseUrl(), '/') . '/passkey-tutorial.php';
    }

    /**
     * True when all three native passkey wallets are on file.
     *
     * @param array<string, mixed> $user
     */
    public static function userHasAllPasskeys(array $user): bool
    {
        return AptosAddress::passkeyFromUser($user) !== null
            && ArcAddress::passkeyFromUser($user) !== null
            && StellarAddress::passkeyFromUser($user) !== null;
    }

    /**
     * Send a tutorial CTA (browser detects OS → YouTube), then the setup CTA.
     *
     * @param array<string, mixed> $user
     */
    public static function promptSetup(WhatsAppService $whatsapp, string $phone, array $user = []): void
    {
        if ($user !== [] && self::userHasAllPasskeys($user)) {
            $whatsapp->sendMessage(
                $phone,
                "✅ Your passkey wallets are ready on *Aptos*, *Stellar*, and *Arc*.\n\n" .
                "Type *opt out passkey* to switch back to custodial PIN wallets."
            );

            return;
        }

        $whatsapp->sendCTAUrlButton(
            $phone,
            "Please take a minute to watch this tutorial on how to set up passkeys on your device.",
            'Watch tutorial',
            self::buildTutorialUrl()
        );
        usleep(350000);

        self::sendSetupCta($whatsapp, $phone);
    }

    private static function sendSetupCta(WhatsAppService $whatsapp, string $phone): void
    {
        $url = self::buildSetupUrl($phone);
        $whatsapp->sendCTAUrlButton(
            $phone,
            "Set up passkey wallets for *Aptos, Stellar & Arc* with one Face ID / fingerprint.\n\n" .
            "Sendra will not hold this private key. Your existing custodial wallets stay unchanged.",
            'Set up passkeys',
            $url
        );
    }
}
