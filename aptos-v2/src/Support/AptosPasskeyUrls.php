<?php

declare(strict_types=1);

namespace AptosV2\Support;

use App\Services\PinConfirmTokenService;

/**
 * Signed URLs for Aptos native WebAuthn (AIP-66) passkey setup + tx confirm.
 */
final class AptosPasskeyUrls
{
    public static function buildSetupUrl(string $phone, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 30 * 60;
        $base = V2PinConfirmUrls::publicBaseUrl();
        $token = PinConfirmTokenService::issueAptosPasskey($phone, $expiresAt);

        return rtrim($base, '/') . '/aptos-passkey-setup.php?token=' . rawurlencode($token);
    }

    public static function buildConfirmUrl(string $pendingId, string $phone, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 5 * 60;
        $base = V2PinConfirmUrls::publicBaseUrl();
        $token = PinConfirmTokenService::issueAptosPasskeyConfirm($pendingId, $phone, $expiresAt);

        return rtrim($base, '/') . '/confirm-aptos-passkey.php?token=' . rawurlencode($token);
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function userHasPasskey(array $user): bool
    {
        if (AptosAddress::passkeyFromUser($user) === null) {
            return false;
        }
        $credId = trim((string) ($user['aptos_passkey_credential_id'] ?? ''));
        $cred = trim((string) ($user['aptos_passkey_credential_json'] ?? ''));

        return $credId !== '' && $cred !== '' && $cred !== 'null' && $cred !== '{}';
    }

    /**
     * Prefer passkey for Aptos send/sell (skips PIN) when the user opted in.
     *
     * @param array<string, mixed> $user
     */
    public static function shouldUsePasskeyForAptos(array $user): bool
    {
        $preferred = strtolower(trim((string) ($user['preferred_aptos_wallet'] ?? 'custodial')));

        return $preferred === 'passkey' && self::userHasPasskey($user);
    }

    /**
     * Same-origin SmoothSend submit proxy (token-gated).
     */
    public static function relayerUrl(string $token): string
    {
        $base = V2PinConfirmUrls::publicBaseUrl();

        return rtrim($base, '/') . '/aptos-passkey-relayer.php?token=' . rawurlencode($token);
    }

    /**
     * Client config for setup/confirm pages (network + FA metadata).
     *
     * @return array{
     *   network: string,
     *   fullnodeUrl: string,
     *   explorerBase: string,
     *   usdcMetadata: string,
     *   usdtMetadata: string,
     *   decimals: int
     * }
     */
    public static function clientConfig(): array
    {
        $network = strtoupper(trim((string) (
            $_ENV['APTOS_NETWORK']
            ?? getenv('APTOS_NETWORK')
            ?: ($_ENV['NODIT_APTOS_NETWORK'] ?? getenv('NODIT_APTOS_NETWORK') ?: 'MAINNET')
        )));
        $isMainnet = $network === 'MAINNET' || $network === 'MAIN';

        $fullnode = trim((string) ($_ENV['APTOS_FULLNODE_URL'] ?? getenv('APTOS_FULLNODE_URL') ?: ''));
        if ($fullnode === '') {
            $fullnode = $isMainnet
                ? 'https://fullnode.mainnet.aptoslabs.com/v1'
                : 'https://fullnode.testnet.aptoslabs.com/v1';
        }

        $usdc = trim((string) ($_ENV['APTOS_USDC_METADATA_ADDRESS'] ?? getenv('APTOS_USDC_METADATA_ADDRESS') ?: ''));
        if ($usdc === '') {
            $usdc = $isMainnet
                ? '0xbae207659db88bea0cbead6da0ed00aac12edcdda169e591cd41c94180b46f3b'
                : '0x69091fbab5f7d635ee7ac5098cf0c1efbe31d68fec0f2cd565e8d168daf52832';
        }

        $usdt = trim((string) ($_ENV['APTOS_USDT_METADATA_ADDRESS'] ?? getenv('APTOS_USDT_METADATA_ADDRESS') ?: ''));
        if ($usdt === '') {
            $usdt = $isMainnet
                ? '0x357b0b74bc833e95a115ad22604854d6b0fca151cecd94111770e5d6ffc9dc2b'
                : '0x5724aca06f8bd505e9eaf2337d16d6fc310c96ecfd331269bf2f76840d3f355a';
        }

        return [
            'network' => $isMainnet ? 'MAINNET' : 'TESTNET',
            'fullnodeUrl' => rtrim($fullnode, '/'),
            'explorerBase' => 'https://explorer.aptoslabs.com',
            'usdcMetadata' => $usdc,
            'usdtMetadata' => $usdt,
            'decimals' => 6,
        ];
    }

    public static function metadataForCurrency(string $currency, ?array $cfg = null): string
    {
        $cfg ??= self::clientConfig();
        $c = strtoupper(trim($currency));
        if ($c === 'USDT') {
            return (string) ($cfg['usdtMetadata'] ?? '');
        }

        return (string) ($cfg['usdcMetadata'] ?? '');
    }
}
