<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Public, PII-free traction aggregates for grant / transparency pages.
 * Never returns phone numbers, private keys, or full user addresses.
 */
final class SendraTractionPublicService
{
    private const USD_LIKE = "'USD', 'USDT', 'USDC', 'USDC.E', 'DAI'";

    private const ONRAMP_TYPES = "'onramp_oneclick_centiiv', 'onramp_daya_aptos', 'onramp_daya_polymarket', 'deposit_1click_solana', 'deposit_1click_crosschain'";

    private const OFFRAMP_TYPES = "'offramp_oneclick_centiiv', 'offramp_panora_oneclick_centiiv', 'offramp_centiiv', 'offramp_daya_aptos', 'offramp_stellar_centiiv', 'offramp_arc_centiiv', 'deposit_centiiv_direct_offramp', 'offramp_kora_centiiv_va', 'offramp_boundlesspay_centiiv_va', 'offramp_boundlesspay_xof'";

    private const CONFIRMED = "'confirmed'";

    public function __construct(private PDO $db) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $inflow = $this->sumHistory('in');
        $outflow = $this->sumHistory('out');
        $onramp = $this->sumRamp(self::ONRAMP_TYPES);
        $offramp = $this->sumRamp(self::OFFRAMP_TYPES);

        $usersTotal = $this->count('SELECT COUNT(*) FROM users');
        $usersActivated = $this->count(
            "SELECT COUNT(*) FROM users
             WHERE (
                (pin_hash IS NOT NULL AND pin_hash != '' AND aptos_address IS NOT NULL AND aptos_address != '')
                OR (aptos_passkey_address IS NOT NULL AND aptos_passkey_address != '')
                OR (stellar_passkey_address IS NOT NULL AND stellar_passkey_address != '')
                OR (arc_passkey_address IS NOT NULL AND arc_passkey_address != '')
             )"
        );

        $ledgerTx = $this->count("SELECT COUNT(*) FROM transaction_history WHERE status = 'confirmed'");
        $uniqueLedgerUsers = $this->count(
            "SELECT COUNT(DISTINCT user_phone) FROM transaction_history WHERE status = 'confirmed'"
        );

        $vouchersTotal = $this->count('SELECT COUNT(*) FROM vouchers');
        $vouchersClaimed = $this->count("SELECT COUNT(*) FROM vouchers WHERE status = 'claimed'");

        $byChain = $this->volumeByChain();
        $arc = $this->arcBlock();

        return [
            'project' => 'Sendra',
            'tagline' => 'Mobile money for African cross-border payments, powered by stablecoins',
            'network_note' => 'All figures below are mainnet / production. No testnet volume is included.',
            'generated_at' => gmdate('c'),
            'product' => [
                'url' => 'https://usesendra.com',
                'whatsapp_surface' => true,
                'chains' => ['aptos', 'stellar', 'arc'],
                'launch_partners' => 6,
            ],
            'overview' => [
                'users_total' => $usersTotal,
                'users_activated' => $usersActivated,
                'unique_transacting_users' => $uniqueLedgerUsers,
                'ledger_transactions' => $ledgerTx,
                'ledger_volume_usd' => round($inflow + $outflow, 2),
                'inflow_usd' => round($inflow, 2),
                'outflow_usd' => round($outflow, 2),
                'onramp_volume_usd' => round($onramp, 2),
                'offramp_volume_usd' => round($offramp, 2),
                'estimated_ramp_revenue_usd' => round(($onramp + $offramp) * 0.005, 2),
                'vouchers_total' => $vouchersTotal,
                'vouchers_claimed' => $vouchersClaimed,
                'ngn_on_off_ramp_fee_pct' => 0.5,
            ],
            'volume_by_chain_usd' => $byChain,
            'arc' => $arc,
            'verify' => [
                'dashboard' => 'https://usesendra.com/traction/',
                'api' => 'https://usesendra.com/traction/api/',
                'arc_explorer_earnings' => 'https://explorer.arc.io/address/0x519b29D26C8063D48b9F0F3f5C9CdAa6aB348c6e',
                'arc_explorer_voucher_escrow' => 'https://explorer.arc.io/address/0xA89A196691Ffb5615629607aee0EFBeb14358730',
                'arc_usdc' => 'https://explorer.arc.io/token/0x3600000000000000000000000000000000000000',
                'agents_demo' => 'https://agents.usesendra.com/',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function arcBlock(): array
    {
        $walletsCustodial = $this->count(
            "SELECT COUNT(*) FROM users WHERE arc_address IS NOT NULL AND TRIM(arc_address) != ''"
        );
        $walletsPasskey = $this->count(
            "SELECT COUNT(*) FROM users WHERE arc_passkey_address IS NOT NULL AND TRIM(arc_passkey_address) != ''"
        );
        $preferredPasskey = $this->count(
            "SELECT COUNT(*) FROM users WHERE preferred_arc_wallet = 'passkey'"
        );

        $ledgerTx = $this->count(
            "SELECT COUNT(*) FROM transaction_history
             WHERE status = 'confirmed'
               AND (chain = 'arc' OR explorer_url LIKE '%explorer.arc%')"
        );
        $ledgerVol = $this->float(
            "SELECT COALESCE(SUM(ABS(amount)), 0) FROM transaction_history
             WHERE status = 'confirmed'
               AND (chain = 'arc' OR explorer_url LIKE '%explorer.arc%')"
        );

        $deposits = $this->count('SELECT COUNT(*) FROM arc_deposits');
        $depositVol = $this->float('SELECT COALESCE(SUM(amount), 0) FROM arc_deposits');

        $offramps = $this->count(
            "SELECT COUNT(*) FROM pending_transactions
             WHERE tx_type = 'offramp_arc_centiiv' AND status = 'confirmed'"
        );
        $offrampVol = $this->float(
            "SELECT COALESCE(SUM(amount), 0) FROM pending_transactions
             WHERE tx_type = 'offramp_arc_centiiv'
               AND status = 'confirmed'
               AND UPPER(currency) IN (" . self::USD_LIKE . ')'
        );

        return [
            'chain' => 'Arc mainnet',
            'chain_id' => 5042,
            'asset' => 'USDC',
            'usdc_address' => '0x3600000000000000000000000000000000000000',
            'entry_point_v07' => '0x0000000071727de22e5e9d8baf0edac6f37da032',
            'wallet_model' => 'Circle Modular Wallets (passkey MSCAs) + custodial EOAs',
            'wallets_custodial' => $walletsCustodial,
            'wallets_passkey' => $walletsPasskey,
            'users_preferred_passkey' => $preferredPasskey,
            'ledger_transactions' => $ledgerTx,
            'ledger_volume_usd' => round($ledgerVol, 2),
            'inbound_deposits' => $deposits,
            'inbound_deposit_volume_usd' => round($depositVol, 2),
            'offramps_confirmed' => $offramps,
            'offramp_volume_usd' => round($offrampVol, 2),
            'recent_mainnet_txs' => $this->recentArcTxs(8),
        ];
    }

    /**
     * @return list<array{amount_usd: float, currency: string, created_at: string, explorer_url: string, tx_hash_short: string}>
     */
    private function recentArcTxs(int $limit): array
    {
        $limit = max(1, min(20, $limit));
        $stmt = $this->db->query(
            "SELECT amount, currency, created_at, explorer_url, tx_hash
             FROM transaction_history
             WHERE status = 'confirmed'
               AND (chain = 'arc' OR explorer_url LIKE '%explorer.arc%')
               AND tx_hash IS NOT NULL AND tx_hash != ''
             ORDER BY created_at DESC
             LIMIT {$limit}"
        );
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $out = [];
        foreach ($rows as $r) {
            $hash = (string) ($r['tx_hash'] ?? '');
            $url = trim((string) ($r['explorer_url'] ?? ''));
            if ($url === '' && $hash !== '') {
                $url = 'https://explorer.arc.io/tx/' . $hash;
            }
            $out[] = [
                'amount_usd' => round((float) ($r['amount'] ?? 0), 4),
                'currency' => (string) ($r['currency'] ?? 'USDC'),
                'created_at' => gmdate('c', strtotime((string) ($r['created_at'] ?? 'now')) ?: time()),
                'explorer_url' => $url,
                'tx_hash_short' => $hash !== '' ? substr($hash, 0, 10) . '…' . substr($hash, -6) : '',
            ];
        }

        return $out;
    }

    /**
     * @return list<array{chain: string, transactions: int, volume_usd: float}>
     */
    private function volumeByChain(): array
    {
        $stmt = $this->db->query(
            "SELECT COALESCE(NULLIF(TRIM(chain), ''), 'unknown') AS chain,
                    COUNT(*) AS transactions,
                    COALESCE(SUM(ABS(amount)), 0) AS volume_usd
             FROM transaction_history
             WHERE status = 'confirmed'
             GROUP BY COALESCE(NULLIF(TRIM(chain), ''), 'unknown')
             ORDER BY volume_usd DESC"
        );
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return array_map(static function (array $r): array {
            return [
                'chain' => (string) $r['chain'],
                'transactions' => (int) $r['transactions'],
                'volume_usd' => round((float) $r['volume_usd'], 2),
            ];
        }, $rows);
    }

    private function sumHistory(string $direction): float
    {
        return $this->float(
            "SELECT COALESCE(SUM(amount), 0)
             FROM transaction_history
             WHERE status = 'confirmed' AND direction = " . $this->db->quote($direction)
        );
    }

    private function sumRamp(string $txTypes): float
    {
        return $this->float(
            "SELECT COALESCE(SUM(amount), 0)
             FROM pending_transactions
             WHERE status IN (" . self::CONFIRMED . ")
               AND tx_type IN ({$txTypes})
               AND UPPER(currency) IN (" . self::USD_LIKE . ')'
        );
    }

    private function count(string $sql): int
    {
        return (int) $this->db->query($sql)->fetchColumn();
    }

    private function float(string $sql): float
    {
        return (float) $this->db->query($sql)->fetchColumn();
    }
}
