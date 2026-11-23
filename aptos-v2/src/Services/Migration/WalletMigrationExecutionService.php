<?php

declare(strict_types=1);

namespace AptosV2\Services\Migration;

use App\Models\User;
use App\Services\WhatsAppService;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\AptosAddress;
use AptosV2\Support\AptosBalanceService;
use AptosV2\Support\AptosServiceClient;
use AptosV2\Support\ArcAddress;
use AptosV2\Support\ArcBalanceService;
use AptosV2\Support\ArcGasFee;
use AptosV2\Support\ArcServiceClient;
use AptosV2\Support\CustodialMigration;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarBalanceService;
use AptosV2\Support\StellarServiceClient;

/**
 * After PIN: sweep custodial balances → passkey addresses, then flip preferred wallet.
 * Never deletes custodial encrypted keys.
 */
final class WalletMigrationExecutionService
{
    private const MIN_TRANSFER = 0.01;

    public function __construct(
        private User $userModel,
        private WhatsAppService $whatsapp,
        private PendingTransactionRepository $pendingTx,
        private AptosServiceClient $aptosClient = new AptosServiceClient(),
        private StellarServiceClient $stellarClient = new StellarServiceClient(),
        private ArcServiceClient $arcClient = new ArcServiceClient(),
        private AptosBalanceService $aptosBalances = new AptosBalanceService(),
        private StellarBalanceService $stellarBalances = new StellarBalanceService(),
        private ArcBalanceService $arcBalances = new ArcBalanceService(),
    ) {
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $pending
     * @return array{success: bool, error?: string}
     */
    public function execute(string $phone, array $user, array $pending): array
    {
        $pendingId = (string) ($pending['id'] ?? '');
        $this->whatsapp->sendMessage($phone, '⏳ Moving your funds to your new self-custodial wallets...');

        if (!\AptosV2\Support\UnifiedPasskeyUrls::userHasAllPasskeys($user)) {
            $this->pendingTx->updateStatus($pendingId, 'failed');
            CustodialMigration::markFailed($this->userModel, $phone);
            $this->whatsapp->sendMessage(
                $phone,
                "❌ Passkey wallets are incomplete. Tap *Migrate* again from your next transaction to finish setup."
            );

            return ['success' => false, 'error' => 'passkeys_incomplete'];
        }

        $results = [];
        $results['aptos'] = $this->sweepAptos($user);
        $results['stellar'] = $this->sweepStellar($user);
        $results['arc'] = $this->sweepArc($user);

        $this->pendingTx->mergeMeta($pendingId, [
            'migration_results' => $results,
            'migration_completed_at' => gmdate('c'),
        ]);

        $failed = [];
        foreach ($results as $chain => $row) {
            if (($row['status'] ?? '') === 'failed') {
                $failed[] = $chain . ': ' . (string) ($row['error'] ?? 'failed');
            }
        }

        if ($failed !== []) {
            $this->pendingTx->updateStatus($pendingId, 'failed');
            CustodialMigration::markFailed($this->userModel, $phone);
            $this->userModel->clearPendingTransaction($phone);
            $this->whatsapp->sendMessage(
                $phone,
                "❌ Migration could not finish moving all funds.\n\n" .
                implode("\n", $failed) . "\n\n" .
                "Your custodial keys are still on file. Try again from your next transaction (we'll resend *Enter PIN*)."
            );

            return ['success' => false, 'error' => 'partial_or_failed_sweep'];
        }

        // Preference flip only after sweeps succeed (or were zero-balance skips).
        // Custodial encrypted_* keys are intentionally left untouched.
        CustodialMigration::markCompleted($this->userModel, $phone);
        $this->pendingTx->updateStatus($pendingId, 'confirmed');
        $this->userModel->clearPendingTransaction($phone);

        $fresh = $this->userModel->findByPhone($phone);
        $user = is_array($fresh) ? $fresh : $user;

        $aptos = (string) (AptosAddress::passkeyFromUser($user) ?? '');
        $arc = (string) (ArcAddress::passkeyFromUser($user) ?? '');
        $stellar = (string) (StellarAddress::passkeyFromUser($user) ?? '');

        $movedLines = $this->formatMovedLines($results);

        $this->whatsapp->sendMessage(
            $phone,
            "✅ *Migration complete*\n\n" .
            "Your preferred wallet is now self-custodial.\n\n" .
            ($movedLines !== '' ? "*Moved*\n{$movedLines}\n\n" : '') .
            "*New addresses*\n" .
            "*Aptos*\n`{$aptos}`\n\n" .
            "*Arc*\n`{$arc}`\n\n" .
            "*Stellar*\n`{$stellar}`\n\n" .
            "⚠️ These addresses are different from your old ones. Update them anywhere you saved the previous addresses.\n\n" .
            "Future sends and cash-outs use Face ID / fingerprint instead of PIN.\n\n" .
            'You can continue with your transaction whenever you\'re ready.'
        );

        return ['success' => true];
    }

    /**
     * @param array<string, mixed> $user
     * @return array{status: string, transfers?: list<array<string, mixed>>, error?: string}
     */
    private function sweepAptos(array $user): array
    {
        $from = AptosAddress::fromUser($user);
        $to = AptosAddress::passkeyFromUser($user);
        $key = (string) ($user['encrypted_private_key'] ?? '');
        if ($from === null || $to === null || $key === '') {
            return ['status' => 'skipped', 'reason' => 'no_custodial_aptos'];
        }
        if (AptosAddress::equals($from, $to)) {
            return ['status' => 'skipped', 'reason' => 'same_address'];
        }

        $balances = $this->aptosBalances->fetch($from);
        if ($balances === null) {
            return ['status' => 'failed', 'error' => 'Could not read Aptos balance'];
        }

        $transfers = [];
        foreach (['USDC', 'USDT'] as $asset) {
            $amount = $this->parseAmount((string) ($balances[$asset] ?? '0'));
            if ($amount < self::MIN_TRANSFER) {
                continue;
            }
            $amountStr = $this->formatAmount($amount);
            $result = $this->transferAptos($from, $key, $to, $amountStr, $asset);
            if (empty($result['success'])) {
                return [
                    'status' => 'failed',
                    'error' => (string) ($result['error'] ?? "Aptos {$asset} transfer failed"),
                    'transfers' => $transfers,
                ];
            }
            $transfers[] = [
                'asset' => $asset,
                'amount' => $amountStr,
                'tx_hash' => $result['tx_hash'] ?? null,
            ];
        }

        return [
            'status' => $transfers === [] ? 'skipped' : 'ok',
            'transfers' => $transfers,
        ];
    }

    /**
     * @return array{success: bool, tx_hash?: string, error?: string}
     */
    private function transferAptos(
        string $from,
        string $key,
        string $to,
        string $amount,
        string $currency
    ): array {
        if ($this->aptosClient->usesGaslessMethod2()) {
            return $this->aptosClient->executeGasless([
                'sender_address' => $from,
                'encrypted_private_key' => $key,
                'function' => '0x1::aptos_account::transfer_fungible_assets',
                'recipient' => $to,
                'amount' => $amount,
                'currency' => $currency,
            ]);
        }

        return $this->aptosClient->executeTransfer([
            'sender_address' => $from,
            'encrypted_private_key' => $key,
            'recipient' => $to,
            'amount' => $amount,
            'currency' => $currency,
        ]);
    }

    /**
     * @param array<string, mixed> $user
     * @return array{status: string, transfers?: list<array<string, mixed>>, error?: string}
     */
    private function sweepStellar(array $user): array
    {
        $from = StellarAddress::fromUser($user);
        $to = StellarAddress::passkeyFromUser($user);
        $key = (string) ($user['encrypted_stellar_private_key'] ?? '');
        if ($from === null || $to === null || $key === '') {
            return ['status' => 'skipped', 'reason' => 'no_custodial_stellar'];
        }
        if ($from === $to) {
            return ['status' => 'skipped', 'reason' => 'same_address'];
        }

        $balances = $this->stellarBalances->fetch($from);
        if ($balances === null) {
            return ['status' => 'failed', 'error' => 'Could not read Stellar balance'];
        }

        $transfers = [];
        foreach (['USDC', 'USDT'] as $asset) {
            $amount = $this->parseAmount((string) ($balances[$asset] ?? '0'));
            if ($amount < self::MIN_TRANSFER) {
                continue;
            }
            $amountStr = $this->formatAmount($amount);
            $result = $this->stellarClient->executeGasless([
                'sender_address' => $from,
                'encrypted_stellar_private_key' => $key,
                'recipient' => $to,
                'amount' => $amountStr,
                'currency' => $asset,
            ]);
            if (empty($result['success'])) {
                return [
                    'status' => 'failed',
                    'error' => (string) ($result['error'] ?? "Stellar {$asset} transfer failed"),
                    'transfers' => $transfers,
                ];
            }
            $transfers[] = [
                'asset' => $asset,
                'amount' => $amountStr,
                'tx_hash' => $result['tx_hash'] ?? null,
            ];
        }

        return [
            'status' => $transfers === [] ? 'skipped' : 'ok',
            'transfers' => $transfers,
        ];
    }

    /**
     * @param array<string, mixed> $user
     * @return array{status: string, transfers?: list<array<string, mixed>>, error?: string}
     */
    private function sweepArc(array $user): array
    {
        $from = ArcAddress::fromUser($user);
        $to = ArcAddress::passkeyFromUser($user);
        $key = (string) ($user['encrypted_arc_private_key'] ?? '');
        if ($from === null || $to === null || $key === '') {
            return ['status' => 'skipped', 'reason' => 'no_custodial_arc'];
        }
        if (strcasecmp($from, $to) === 0) {
            return ['status' => 'skipped', 'reason' => 'same_address'];
        }

        $balances = $this->arcBalances->fetch($from);
        if ($balances === null) {
            return ['status' => 'failed', 'error' => 'Could not read Arc balance'];
        }

        $balance = $this->parseAmount((string) ($balances['USDC'] ?? '0'));
        if ($balance < self::MIN_TRANSFER) {
            return ['status' => 'skipped', 'transfers' => []];
        }

        // Leave network fee on the custodial wallet so the transfer can pay gas.
        $estimate = ArcGasFee::estimateForUser($user, $to, $this->formatAmount($balance));
        $feeStr = ArcGasFee::prefundUsdc($estimate);
        if ($feeStr === null || $feeStr === '') {
            $feeStr = !empty($estimate['wallet_deployed']) ? '0.03' : '0.12';
        }
        $fee = $this->parseAmount($feeStr);
        $send = $balance - $fee;
        if ($send < self::MIN_TRANSFER) {
            return [
                'status' => 'skipped',
                'reason' => 'balance_below_fee',
                'balance' => $this->formatAmount($balance),
                'fee' => $this->formatAmount($fee),
            ];
        }

        $amountStr = $this->formatAmount($send);
        $result = $this->arcClient->execute([
            'sender_address' => $from,
            'encrypted_arc_private_key' => $key,
            'recipient' => $to,
            'amount' => $amountStr,
            'currency' => 'USDC',
        ]);
        if (empty($result['success'])) {
            return [
                'status' => 'failed',
                'error' => (string) ($result['error'] ?? 'Arc USDC transfer failed'),
            ];
        }

        return [
            'status' => 'ok',
            'transfers' => [[
                'asset' => 'USDC',
                'amount' => $amountStr,
                'fee_reserved' => $this->formatAmount($fee),
                'tx_hash' => $result['tx_hash'] ?? null,
            ]],
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $results
     */
    private function formatMovedLines(array $results): string
    {
        $lines = [];
        foreach (['aptos' => 'Aptos', 'stellar' => 'Stellar', 'arc' => 'Arc'] as $key => $label) {
            $transfers = $results[$key]['transfers'] ?? null;
            if (!is_array($transfers) || $transfers === []) {
                continue;
            }
            $bits = [];
            foreach ($transfers as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $bits[] = trim((string) ($t['amount'] ?? '') . ' ' . (string) ($t['asset'] ?? ''));
            }
            if ($bits !== []) {
                $lines[] = "*{$label}:* " . implode(', ', $bits);
            }
        }

        return implode("\n", $lines);
    }

    private function parseAmount(string $value): float
    {
        $value = str_replace(',', '', trim($value));
        if ($value === '' || !is_numeric($value)) {
            return 0.0;
        }

        return (float) $value;
    }

    private function formatAmount(float $amount): string
    {
        $s = number_format($amount, 6, '.', '');

        return rtrim(rtrim($s, '0'), '.') ?: '0';
    }
}
