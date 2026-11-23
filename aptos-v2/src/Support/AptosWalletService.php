<?php

declare(strict_types=1);

namespace AptosV2\Support;

use App\Services\WhatsAppService;

/**
 * Aptos custodial helpers + passkey setup CTA.
 */
final class AptosWalletService
{
    public static function hasPasskeyAddress(array $user): bool
    {
        return AptosAddress::passkeyFromUser($user) !== null;
    }

    /**
     * WhatsApp CTA to register an AIP-66 WebAuthn passkey.
     * Does not remove or change custodial aptos_address / encrypted key.
     *
     * @param array<string, mixed> $user
     */
    public function promptPasskeySetup(WhatsAppService $whatsapp, string $phone, array $user = []): void
    {
        if ($user !== [] && self::hasPasskeyAddress($user)) {
            $addr = AptosAddress::passkeyFromUser($user);
            $whatsapp->sendMessage(
                $phone,
                "Your Aptos passkey wallet is already set up:\n`{$addr}`\n\nCustodial Aptos keys stay stored separately."
            );

            return;
        }

        $url = AptosPasskeyUrls::buildSetupUrl($phone);
        $whatsapp->sendCTAUrlButton(
            $phone,
            "Set up an Aptos passkey wallet (Face ID / fingerprint).\n\nSendra will not hold this private key. Your existing custodial Aptos wallet stays unchanged.",
            'Set up passkey',
            $url
        );
    }
}
