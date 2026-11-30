<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Services\SendraVoucherService;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarServiceClient;
use PDO;

/**
 * WhatsApp-fee hop via the existing Stellar voucher escrow wallet.
 *
 * User passkey-sends gross (net + fee) → escrow C.
 * Escrow keeps fee and forwards net to the original destination.
 */
final class AgentWaFeeRouter
{
    public const META_FLAG = 'agent_wa_fee_hop';

    /** Bill at least 1 cent so Stellar amounts stay clean. */
    public const MIN_FEE_USD = 0.01;

    public function __construct(
        private PDO $db,
        private PendingTransactionRepository $pendingTx,
        private StellarServiceClient $stellar = new StellarServiceClient(),
    ) {
    }

    public static function escrowAddress(): string
    {
        return SendraVoucherService::escrowAddressForChain('stellar');
    }

    public static function escrowKey(): string
    {
        return SendraVoucherService::escrowKeyForChain('stellar');
    }

    public static function isConfigured(): bool
    {
        $addr = self::escrowAddress();
        $key = self::escrowKey();

        return $addr !== '' && $key !== '' && StellarAddress::isValid($addr);
    }

    /**
     * Accrued user fee rounded up to a skim-friendly 2dp amount (min $0.01).
     */
    public function billableFeeUsd(string $phone): float
    {
        $stmt = $this->db->prepare(
            'SELECT pending_agent_wa_fee_usd FROM users WHERE phone_number = :phone LIMIT 1'
        );
        $stmt->execute(['phone' => $phone]);
        $raw = $stmt->fetchColumn();
        $pending = is_numeric($raw) ? (float) $raw : 0.0;
        if ($pending <= 0) {
            return 0.0;
        }

        return max(self::MIN_FEE_USD, round($pending + 0.0000001, 2));
    }

    /**
     * After the owner’s passkey leg lands on escrow, forward net to the real destination.
     *
     * @param array<string, mixed> $pending
     * @return array{success: bool, tx_hash?: string, explorer_url?: string, error?: string, skipped?: bool}
     */
    public function forwardIfNeeded(array $pending): array
    {
        $meta = $this->pendingTx->decodeMeta($pending);
        if (empty($meta[self::META_FLAG])) {
            return ['success' => true, 'skipped' => true];
        }
        if (!empty($meta['fee_hop_forward_tx_hash'])) {
            return [
                'success' => true,
                'skipped' => true,
                'tx_hash' => (string) $meta['fee_hop_forward_tx_hash'],
            ];
        }

        $finalDest = trim((string) ($meta['final_destination'] ?? ''));
        $net = trim((string) ($meta['net_amount'] ?? ''));
        $fee = trim((string) ($meta['fee_amount'] ?? ''));
        $currency = strtoupper(trim((string) ($pending['currency'] ?? 'USDC')));
        $phone = (string) ($pending['user_phone'] ?? '');
        $pendingId = (string) ($pending['id'] ?? '');
        $intentId = trim((string) ($meta['agent_intent_id'] ?? ''));

        if (!StellarAddress::isValid($finalDest) || $net === '' || !is_numeric($net) || (float) $net <= 0) {
            return ['success' => false, 'error' => 'Invalid fee-hop forward parameters'];
        }
        if (!self::isConfigured()) {
            return ['success' => false, 'error' => 'Voucher escrow Stellar wallet not configured'];
        }

        $escrow = StellarAddress::normalize(self::escrowAddress());
        $result = $this->stellar->executeGasless([
            'sender_address' => $escrow,
            'encrypted_stellar_private_key' => self::escrowKey(),
            'recipient' => StellarAddress::normalize($finalDest),
            'amount' => number_format((float) $net, 2, '.', ''),
            'currency' => $currency !== '' ? $currency : 'USDC',
        ]);

        if (empty($result['success'])) {
            $err = (string) ($result['error'] ?? 'fee_hop_forward_failed');
            $this->pendingTx->mergeMeta($pendingId, [
                'fee_hop_forward_error' => mb_substr($err, 0, 400),
                'fee_hop_forward_failed_at' => gmdate('c'),
            ]);
            if ($intentId !== '') {
                $this->patchIntent($intentId, [
                    'status' => 'forwarding_failed',
                    'error_message' => mb_substr($err, 0, 512),
                ]);
            }

            return ['success' => false, 'error' => $err];
        }

        $hash = (string) ($result['tx_hash'] ?? '');
        $explorer = (string) ($result['explorer_url'] ?? '');
        $this->pendingTx->mergeMeta($pendingId, [
            'fee_hop_forward_tx_hash' => $hash,
            'fee_hop_forward_explorer_url' => $explorer,
            'fee_hop_forward_completed_at' => gmdate('c'),
            'fee_hop_forward_error' => null,
        ]);

        // Fee was reserved (subtracted) when the hop intent was created. Only consume
        // here if it was not reserved, so we never double-take.
        if (
            $phone !== ''
            && is_numeric($fee)
            && (float) $fee > 0
            && empty($meta['fee_reserved'])
        ) {
            $this->consumeOwnerWaFee($phone, (float) $fee);
        }

        if ($intentId !== '') {
            $this->patchIntent($intentId, [
                'status' => 'completed',
                'error_message' => null,
                'wa_fee_charged_at' => date('Y-m-d H:i:s'),
                'result_json' => json_encode([
                    'tx_hash' => (string) ($pending['tx_hash'] ?? $meta['transfer_tx_hash'] ?? ''),
                    'pending_tx_id' => $pendingId,
                    'fee_hop' => true,
                    'fee_amount' => $fee,
                    'net_amount' => $net,
                    'final_destination' => StellarAddress::normalize($finalDest),
                    'forward_tx_hash' => $hash,
                    'forward_explorer_url' => $explorer,
                ], JSON_UNESCAPED_UNICODE),
            ]);
        }

        return ['success' => true, 'tx_hash' => $hash, 'explorer_url' => $explorer];
    }

    /**
     * Reserve fee when creating a hop so a second intent cannot bill the same balance.
     */
    public function reserveOwnerWaFee(string $phone, float $feeUsd): void
    {
        $this->consumeOwnerWaFee($phone, $feeUsd);
    }

    /** Restore reserved fee if the owner cancels before paying. */
    public function restoreOwnerWaFee(string $phone, float $feeUsd): void
    {
        $feeUsd = max(0.0, $feeUsd);
        if ($feeUsd <= 0 || $phone === '') {
            return;
        }
        $stmt = $this->db->prepare(
            'UPDATE users
             SET pending_agent_wa_fee_usd = pending_agent_wa_fee_usd + :fee
             WHERE phone_number = :phone
             LIMIT 1'
        );
        $stmt->execute([
            'fee' => number_format($feeUsd, 6, '.', ''),
            'phone' => $phone,
        ]);
    }

    private function consumeOwnerWaFee(string $phone, float $feeUsd): void
    {
        $feeUsd = max(0.0, $feeUsd);
        if ($feeUsd <= 0 || $phone === '') {
            return;
        }
        $stmt = $this->db->prepare(
            'UPDATE users
             SET pending_agent_wa_fee_usd = GREATEST(0, pending_agent_wa_fee_usd - :fee)
             WHERE phone_number = :phone
             LIMIT 1'
        );
        $stmt->execute([
            'fee' => number_format($feeUsd, 6, '.', ''),
            'phone' => $phone,
        ]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function patchIntent(string $intentId, array $fields): void
    {
        $allowed = [
            'status' => true,
            'error_message' => true,
            'result_json' => true,
            'wa_fee_charged_at' => true,
        ];
        $sets = [];
        $params = ['id' => $intentId];
        foreach ($fields as $k => $v) {
            if (!isset($allowed[$k])) {
                continue;
            }
            $sets[] = "{$k} = :{$k}";
            $params[$k] = $v;
        }
        if ($sets === []) {
            return;
        }
        $sql = 'UPDATE agent_intents SET ' . implode(', ', $sets) . ' WHERE id = :id LIMIT 1';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
    }
}
