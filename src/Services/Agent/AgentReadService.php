<?php

declare(strict_types=1);

namespace App\Services\Agent;

use AptosV2\Support\AptosAddress;
use AptosV2\Support\AptosBalanceService;
use AptosV2\Support\ArcAddress;
use AptosV2\Support\ArcBalanceService;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarBalanceService;
use AptosV2\Support\StellarPasskeyUrls;

/**
 * Read-only agent surfaces: balances + deposit addresses.
 */
final class AgentReadService
{
    public function __construct(
        private AptosBalanceService $aptosBalances = new AptosBalanceService(),
        private StellarBalanceService $stellarBalances = new StellarBalanceService(),
        private ArcBalanceService $arcBalances = new ArcBalanceService(),
    ) {
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public function balances(array $user): array
    {
        $out = [
            'totals' => ['USDC' => '0.00', 'USDT' => '0.00'],
            'wallets' => [],
        ];
        $usdc = 0.0;
        $usdt = 0.0;

        $aptos = AptosAddress::activeFromUser($user);
        if ($aptos !== null) {
            $row = $this->aptosBalances->fetch($aptos);
            $wUsdc = self::parseAmount(is_array($row) ? (string) ($row['USDC'] ?? '0') : '0');
            $wUsdt = self::parseAmount(is_array($row) ? (string) ($row['USDT'] ?? '0') : '0');
            $usdc += $wUsdc;
            $usdt += $wUsdt;
            $out['wallets'][] = [
                'chain' => 'aptos',
                'address' => $aptos,
                'USDC' => AgentAmount::display($wUsdc),
                'USDT' => AgentAmount::display($wUsdt),
                'ok' => is_array($row),
            ];
        }

        $stellar = StellarAddress::activeFromUser($user);
        if ($stellar !== null) {
            $row = $this->stellarBalances->fetch($stellar);
            $wUsdc = self::parseAmount(is_array($row) ? (string) ($row['USDC'] ?? '0') : '0');
            $wUsdt = self::parseAmount(is_array($row) ? (string) ($row['USDT'] ?? '0') : '0');
            $usdc += $wUsdc;
            $usdt += $wUsdt;
            $out['wallets'][] = [
                'chain' => 'stellar',
                'address' => $stellar,
                'USDC' => AgentAmount::display($wUsdc),
                'USDT' => AgentAmount::display($wUsdt),
                'passkey' => StellarPasskeyUrls::userHasPasskey($user),
                'preferred' => strtolower(trim((string) ($user['preferred_stellar_wallet'] ?? 'custodial'))),
                'ok' => is_array($row),
            ];
        }

        $arc = ArcAddress::activeFromUser($user);
        if ($arc !== null) {
            $row = $this->arcBalances->fetch($arc);
            $wUsdc = self::parseAmount(is_array($row) ? (string) ($row['USDC'] ?? '0') : '0');
            $usdc += $wUsdc;
            $out['wallets'][] = [
                'chain' => 'arc',
                'address' => $arc,
                'USDC' => AgentAmount::display($wUsdc),
                'USDT' => '0.00',
                'ok' => is_array($row),
            ];
        }

        $out['totals'] = [
            'USDC' => AgentAmount::display($usdc),
            'USDT' => AgentAmount::display($usdt),
        ];
        $out['pending_agent_wa_fee_usd'] = number_format(
            (float) ($user['pending_agent_wa_fee_usd'] ?? 0),
            6,
            '.',
            ''
        );

        return $out;
    }

    /**
     * @param array<string, mixed> $agent
     * @return array<string, mixed>
     */
    public function agentWallet(array $agent, AgentWalletService $wallets): array
    {
        return $wallets->present((string) ($agent['agent_id'] ?? ''));
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public function addresses(array $user): array
    {
        $stellarPasskey = StellarAddress::passkeyFromUser($user);
        $stellarCustodial = StellarAddress::fromUser($user);

        return [
            'aptos' => AptosAddress::activeFromUser($user),
            'stellar' => [
                'active' => StellarAddress::activeFromUser($user),
                'passkey' => $stellarPasskey,
                'custodial' => $stellarCustodial,
                'preferred' => strtolower(trim((string) ($user['preferred_stellar_wallet'] ?? 'custodial'))),
                'deposit_memo' => trim((string) ($user['stellar_deposit_memo'] ?? '')) ?: null,
            ],
            'arc' => ArcAddress::activeFromUser($user),
        ];
    }

    private static function parseAmount(string $raw): float
    {
        return (float) str_replace(',', '', $raw);
    }
}
