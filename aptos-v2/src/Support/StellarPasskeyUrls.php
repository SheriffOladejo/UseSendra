<?php

declare(strict_types=1);

namespace AptosV2\Support;

use App\Services\PinConfirmTokenService;

/**
 * Signed URLs for Stellar OpenZeppelin Smart Account (passkey) setup + tx confirm.
 */
final class StellarPasskeyUrls
{
    public static function buildSetupUrl(string $phone, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 30 * 60;
        $base = V2PinConfirmUrls::publicBaseUrl();
        $token = PinConfirmTokenService::issueStellarPasskey($phone, $expiresAt);

        return rtrim($base, '/') . '/stellar-passkey-setup.php?token=' . rawurlencode($token);
    }

    public static function buildConfirmUrl(string $pendingId, string $phone, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 5 * 60;
        $base = V2PinConfirmUrls::publicBaseUrl();
        $token = PinConfirmTokenService::issueStellarPasskeyConfirm($pendingId, $phone, $expiresAt);

        return rtrim($base, '/') . '/confirm-stellar-passkey.php?token=' . rawurlencode($token);
    }

    public static function buildUnlockViewUrl(string $pendingId, string $phone, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 24 * 60 * 60;
        $base = V2PinConfirmUrls::publicBaseUrl();
        $token = PinConfirmTokenService::issueStellarX402Unlock($pendingId, $phone, $expiresAt);

        return rtrim($base, '/') . '/confirm-stellar-passkey.php?token=' . rawurlencode($token);
    }

    public static function buildUnlockOpenUrl(string $pendingId, string $phone, ?int $expiresAt = null): string
    {
        return self::buildUnlockViewUrl($pendingId, $phone, $expiresAt) . '&open=1';
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function userHasPasskey(array $user): bool
    {
        if (StellarAddress::passkeyFromUser($user) === null) {
            return false;
        }
        $credId = trim((string) ($user['stellar_passkey_credential_id'] ?? ''));

        return $credId !== '';
    }

    /**
     * Prefer passkey for Stellar send/sell (skips PIN) when the user opted in.
     *
     * @param array<string, mixed> $user
     */
    public static function shouldUsePasskeyForStellar(array $user): bool
    {
        $preferred = strtolower(trim((string) ($user['preferred_stellar_wallet'] ?? 'custodial')));

        return $preferred === 'passkey' && self::userHasPasskey($user);
    }

    /**
     * Client config for smart-account-kit (matches stellar-service network by default).
     *
     * @return array{
     *   network: string,
     *   rpcUrl: string,
     *   networkPassphrase: string,
     *   accountWasmHash: string,
     *   webauthnVerifierAddress: string,
     *   usdcSac: string,
     *   usdtSac: string,
     *   horizonUrl: string
     * }
     */
    public static function clientConfig(): array
    {
        $network = strtoupper(trim((string) (
            $_ENV['STELLAR_PASSKEY_NETWORK']
            ?? getenv('STELLAR_PASSKEY_NETWORK')
            ?: ($_ENV['STELLAR_NETWORK'] ?? getenv('STELLAR_NETWORK') ?: 'PUBLIC')
        )));
        $isMainnet = $network === 'PUBLIC' || $network === 'MAINNET';

        $rpc = trim((string) ($_ENV['STELLAR_RPC_URL'] ?? getenv('STELLAR_RPC_URL') ?: ''));
        if ($rpc === '') {
            $rpc = $isMainnet ? 'https://mainnet.sorobanrpc.com' : 'https://soroban-testnet.stellar.org';
        }

        $horizon = trim((string) ($_ENV['STELLAR_HORIZON_URL'] ?? getenv('STELLAR_HORIZON_URL') ?: ''));
        if ($horizon === '') {
            $horizon = $isMainnet ? 'https://horizon.stellar.org' : 'https://horizon-testnet.stellar.org';
        }

        $wasm = trim((string) (
            $_ENV['STELLAR_PASSKEY_ACCOUNT_WASM_HASH']
            ?? getenv('STELLAR_PASSKEY_ACCOUNT_WASM_HASH')
            ?: 'c514d35ea67eaea9bfc1fb3327854c0c06111bc1ddebd4fe217c504c1004b9e1'
        ));

        $verifier = trim((string) (
            $_ENV['STELLAR_PASSKEY_WEBAUTHN_VERIFIER']
            ?? getenv('STELLAR_PASSKEY_WEBAUTHN_VERIFIER')
            ?: ''
        ));
        if ($verifier === '') {
            // Protocol-27 shared WebAuthn verifiers (smart-account-kit deployments).
            $verifier = $isMainnet
                ? 'CB7HENHJ7NF34I5FFXQK7D5I3WWQRGB5O5XO77D3NXMT7LM7LOKRQ5YR'
                : 'CC7EKIHQP3TN4CARQDND6CEOY2UXLWWC2X5GHTD5NLAT7BG5GPZIOM3F';
        }

        $usdc = trim((string) ($_ENV['STELLAR_USDC_SAC'] ?? getenv('STELLAR_USDC_SAC') ?: ''));
        if ($usdc === '') {
            $usdc = $isMainnet
                ? 'CCW67TSZV3SSS2HXMBQ5JFGCKJNXKZM7UQUWUZPUTHXSTZLEO7SJMI75'
                : 'CBIELTK6YBZJU5UP2WWQEUCYKLPU6AUNZ2BQ4WWFEIE3USCIHMXQDAMA';
        }

        // Tether USDT0 SAC (same mainnet default as stellar-service).
        $usdt = trim((string) ($_ENV['STELLAR_USDT_SAC'] ?? getenv('STELLAR_USDT_SAC') ?: ''));
        if ($usdt === '') {
            $usdt = 'CBSJZEIO5C7KC2SF3MKSNXXJSW5G3VTNBX4ATMKUI3B2MR4JKM4R26YF';
        }

        return [
            'network' => $isMainnet ? 'PUBLIC' : 'TESTNET',
            'rpcUrl' => $rpc,
            'networkPassphrase' => $isMainnet
                ? 'Public Global Stellar Network ; September 2015'
                : 'Test SDF Network ; September 2015',
            'accountWasmHash' => strtolower(ltrim($wasm, '0x')),
            'webauthnVerifierAddress' => $verifier,
            'usdcSac' => $usdc,
            'usdtSac' => $usdt,
            'horizonUrl' => $horizon,
        ];
    }

    /**
     * SAC contract id for a pending currency (USDC or USDT/USDT0).
     */
    public static function sacForCurrency(string $currency, ?array $cfg = null): string
    {
        $cfg ??= self::clientConfig();
        if (StellarStable::isUsdt($currency)) {
            return (string) ($cfg['usdtSac'] ?? '');
        }

        return (string) ($cfg['usdcSac'] ?? '');
    }
}
