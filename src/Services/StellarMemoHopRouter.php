<?php

declare(strict_types=1);

namespace App\Services;

use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarReceive;
use AptosV2\Support\StellarServiceClient;

/**
 * Passkey (Soroban) cannot attach classic Stellar memos.
 *
 * Hop: user passkey-sends C → Sendra pool G (no memo), then pool G classic-pays
 * final destination with the memo.
 */
final class StellarMemoHopRouter
{
    public const META_FLAG = 'stellar_memo_hop';

    public function __construct(
        private PendingTransactionRepository $pendingTx,
        private StellarServiceClient $stellar = new StellarServiceClient(),
    ) {
    }

    public static function poolAddress(): string
    {
        return StellarReceive::sharedAddress();
    }

    public static function isConfigured(): bool
    {
        $addr = self::poolAddress();

        return $addr !== '' && StellarAddress::isClassic($addr);
    }

    /**
     * After the owner's passkey leg lands on the pool G, forward with memo.
     *
     * @param array<string, mixed> $pending
     * @return array{success: bool, tx_hash?: string, explorer_url?: string, error?: string, skipped?: bool, memo_attached?: bool}
     */
    public function forwardIfNeeded(array $pending): array
    {
        $meta = $this->pendingTx->decodeMeta($pending);
        if (empty($meta[self::META_FLAG])) {
            return ['success' => true, 'skipped' => true];
        }
        if (!empty($meta['memo_hop_forward_tx_hash'])) {
            return [
                'success' => true,
                'skipped' => true,
                'tx_hash' => (string) $meta['memo_hop_forward_tx_hash'],
                'memo_attached' => true,
            ];
        }

        $finalDest = StellarAddress::normalize(trim((string) ($meta['final_destination'] ?? '')));
        $amount = trim((string) ($pending['amount'] ?? ''));
        $currency = strtoupper(trim((string) ($pending['currency'] ?? 'USDC')));
        $pendingId = (string) ($pending['id'] ?? '');
        $memo = is_array($meta['stellar_memo'] ?? null) ? $meta['stellar_memo'] : null;

        if (!StellarAddress::isClassic($finalDest) || $amount === '' || !is_numeric($amount) || (float) $amount <= 0) {
            return ['success' => false, 'error' => 'Invalid memo-hop forward parameters'];
        }
        if (!is_array($memo) || trim((string) ($memo['value'] ?? '')) === '') {
            return ['success' => false, 'error' => 'Memo hop pending is missing stellar_memo'];
        }
        if (!self::isConfigured()) {
            return ['success' => false, 'error' => 'Stellar memo-hop pool G not configured'];
        }

        $result = $this->stellar->classicPayment([
            'recipient' => $finalDest,
            'amount' => $amount,
            'currency' => $currency !== '' ? $currency : 'USDC',
            'memo' => (string) $memo['value'],
            'memo_type' => (string) ($memo['type'] ?? 'text'),
        ]);

        if (empty($result['success'])) {
            $err = (string) ($result['error'] ?? 'memo_hop_forward_failed');
            $this->pendingTx->mergeMeta($pendingId, [
                'memo_hop_forward_error' => mb_substr($err, 0, 400),
                'memo_hop_forward_failed_at' => gmdate('c'),
            ]);

            return ['success' => false, 'error' => $err];
        }

        $hash = (string) ($result['tx_hash'] ?? '');
        $explorer = (string) ($result['explorer_url'] ?? '');
        $this->pendingTx->mergeMeta($pendingId, [
            'memo_hop_forward_tx_hash' => $hash,
            'memo_hop_forward_explorer_url' => $explorer,
            'memo_hop_forward_completed_at' => gmdate('c'),
            'memo_hop_forward_error' => null,
            'memo_hop_memo_attached' => !empty($result['memo_attached']),
        ]);

        return [
            'success' => true,
            'tx_hash' => $hash,
            'explorer_url' => $explorer,
            'memo_attached' => !empty($result['memo_attached']),
        ];
    }
}
