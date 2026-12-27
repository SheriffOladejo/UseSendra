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

    /** Leftover custodial stables (USDC+USDT) at or below this may be abandoned on insufficient-balance errors. */
    private const DUST_USDC_THRESHOLD = 0.1;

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

        [$blockingFailed, $dustIgnored, $results] = $this->classifySweepFailures($results, $user);

        $this->pendingTx->mergeMeta($pendingId, [
            'migration_results' => $results,
            'migration_dust_ignored' => $dustIgnored,
            'migration_completed_at' => gmdate('c'),
        ]);

        if ($blockingFailed !== []) {
            $this->pendingTx->updateStatus($pendingId, 'failed');
            CustodialMigration::markFailed($this->userModel, $phone);
            $this->userModel->clearPendingTransaction($phone);
            $this->whatsapp->sendMessage(
                $phone,
                "❌ Migration could not finish moving all funds.\n\n" .
                implode("\n", $blockingFailed) . "\n\n" .
                "Your custodial keys are still on file. Try again from your next transaction (we'll resend *Enter PIN*)."
            );

            return ['success' => false, 'error' => 'partial_or_failed_sweep'];
        }

        // Preference flip after sweeps succeed, skip, or only leave dust (< 0.1 USDC)
        // on insufficient-balance errors. Custodial encrypted_* keys stay on file.
        CustodialMigration::markCompleted($this->userModel, $phone);
        $this->pendingTx->updateStatus($pendingId, 'confirmed');
        $this->userModel->clearPendingTransaction($phone);

        $fresh = $this->userModel->findByPhone($phone);
        $user = is_array($fresh) ? $fresh : $user;

        $aptos = (string) (AptosAddress::passkeyFromUser($user) ?? '');
        $arc = (string) (ArcAddress::passkeyFromUser($user) ?? '');
        $stellar = (string) (StellarAddress::passkeyFromUser($user) ?? '');

        $movedLines = $this->formatMovedLines($results);
        $dustLines = $this->formatDustLines($dustIgnored);

        $this->whatsapp->sendMessage(
            $phone,
            "✅ *Migration complete*\n\n" .
            "Your preferred wallet is now self-custodial.\n\n" .
            ($movedLines !== '' ? "*Moved*\n{$movedLines}\n\n" : '') .
            ($dustLines !== '' ? "*Left on old wallets (dust)*\n{$dustLines}\n\n" : '') .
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
     * Insufficient-balance failures with < 0.1 USDC left on that custodial wallet
     * do not block flipping preferred_* to passkey.
     *
     * @param array<string, array<string, mixed>> $results
     * @param array<string, mixed> $user
     * @return array{0: list<string>, 1: list<array<string, mixed>>, 2: array<string, array<string, mixed>>}
     */
    private function classifySweepFailures(array $results, array $user): array
    {
        $blocking = [];
        $dustIgnored = [];

        foreach ($results as $chain => $row) {
            if (($row['status'] ?? '') !== 'failed') {
                continue;
            }

            $error = (string) ($row['error'] ?? 'failed');
            $remainingStables = $this->custodialStablesRemaining($chain, $user, $row);

            if ($this->isInsufficientBalanceError($error) && $remainingStables < self::DUST_USDC_THRESHOLD) {
                $results[$chain] = array_merge($row, [
                    'status' => 'skipped',
                    'reason' => 'dust_insufficient_balance',
                    'remaining_usdc' => $this->formatAmount($remainingStables),
                    'original_error' => $error,
                ]);
                $dustIgnored[] = [
                    'chain' => $chain,
                    'remaining_usdc' => $this->formatAmount($remainingStables),
                    'error' => $error,
                ];
                continue;
            }

            $blocking[] = $chain . ': ' . $error;
        }

        return [$blocking, $dustIgnored, $results];
    }

    /**
     * Stablecoin (USDC + USDT where applicable) still on the custodial wallet after a failed sweep.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $row
     */
    private function custodialStablesRemaining(string $chain, array $user, array $row): float
    {
        if (isset($row['remaining_stables']) && is_numeric($row['remaining_stables'])) {
            return (float) $row['remaining_stables'];
        }
        // Legacy field from older failure payloads (USDC-only) — prefer live re-read below.
        $legacyHint = isset($row['remaining_usdc']) && is_numeric($row['remaining_usdc'])
            ? (float) $row['remaining_usdc']
            : null;

        try {
            if ($chain === 'aptos') {
                $addr = AptosAddress::fromUser($user);
                if ($addr === null) {
                    return 0.0;
                }
                $balances = $this->aptosBalances->fetch($addr);
                if ($balances === null) {
                    throw new \RuntimeException('aptos balance unavailable');
                }

                return $this->parseAmount((string) ($balances['USDC'] ?? '0'))
                    + $this->parseAmount((string) ($balances['USDT'] ?? '0'));
            }
            if ($chain === 'stellar') {
                $addr = StellarAddress::fromUser($user);
                if ($addr === null) {
                    return 0.0;
                }
                $balances = $this->stellarBalances->fetch($addr);
                if ($balances === null) {
                    throw new \RuntimeException('stellar balance unavailable');
                }

                return $this->parseAmount((string) ($balances['USDC'] ?? '0'))
                    + $this->parseAmount((string) ($balances['USDT'] ?? '0'));
            }
            if ($chain === 'arc') {
                $addr = ArcAddress::fromUser($user);
                if ($addr === null) {
                    return 0.0;
                }
                $balances = $this->arcBalances->fetch($addr);
                if ($balances === null) {
                    throw new \RuntimeException('arc balance unavailable');
                }

                return $this->parseAmount((string) ($balances['USDC'] ?? '0'));
            }
        } catch (\Throwable $e) {
            error_log('WalletMigrationExecutionService::custodialStablesRemaining: ' . $e->getMessage());
        }

        if (isset($row['attempted_amount']) && is_numeric($row['attempted_amount'])) {
            return (float) $row['attempted_amount'];
        }
        if (isset($row['attempted_usdc']) && is_numeric($row['attempted_usdc'])) {
            return (float) $row['attempted_usdc'];
        }
        if ($legacyHint !== null) {
            // Fail closed if we only have a USDC-only hint and cannot re-read: treat as blocking
            // when the hint is zero (USDT may still be stuck).
            return $legacyHint > 0.0 ? $legacyHint : self::DUST_USDC_THRESHOLD;
        }

        return self::DUST_USDC_THRESHOLD; // fail closed: treat as blocking when unknown
    }

    private function isInsufficientBalanceError(string $error): bool
    {
        $lower = strtolower($error);

        return str_contains($lower, 'insufficient balance')
            || str_contains($lower, 'einsufficient_balance')
            || str_contains($lower, 'insufficient funds')
            || str_contains($lower, 'insufficient_funds');
    }

    /**
     * @param list<array<string, mixed>> $dustIgnored
     */
    private function formatDustLines(array $dustIgnored): string
    {
        if ($dustIgnored === []) {
            return '';
        }

        $labels = ['aptos' => 'Aptos', 'stellar' => 'Stellar', 'arc' => 'Arc'];
        $lines = [];
        foreach ($dustIgnored as $row) {
            $chain = (string) ($row['chain'] ?? '');
            $label = $labels[$chain] ?? $chain;
            $amt = (string) ($row['remaining_usdc'] ?? '0');
            $lines[] = "*{$label}:* ~{$amt} USDC/USDT";
        }

        return implode("\n", $lines);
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
            $rawBal = (string) ($balances[$asset] ?? '0');
            $amount = $this->parseAmount($rawBal);
            if ($amount < self::MIN_TRANSFER) {
                continue;
            }
            // Floor to 6dp — never round up past on-chain micros.
            $amountStr = $this->floorAmountString($rawBal, 6);
            if ($this->parseAmount($amountStr) < self::MIN_TRANSFER) {
                continue;
            }
            $result = $this->transferAptos($from, $key, $to, $amountStr, $asset);
            if (empty($result['success'])) {
                $remainingStables = $this->parseAmount((string) ($balances['USDC'] ?? '0'))
                    + $this->parseAmount((string) ($balances['USDT'] ?? '0'));

                return [
                    'status' => 'failed',
                    'error' => (string) ($result['error'] ?? "Aptos {$asset} transfer failed"),
                    'remaining_stables' => $remainingStables,
                    'remaining_usdc' => $remainingStables,
                    'attempted_asset' => $asset,
                    'attempted_amount' => $amountStr,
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
            $rawBal = (string) ($balances[$asset] ?? '0');
            $amount = $this->parseAmount($rawBal);
            if ($amount < self::MIN_TRANSFER) {
                continue;
            }
            // Stellar SAC = 7dp. Floor the balance string — rounding up by 1 stroop
            // fails simulate with HostError Contract #10 (insufficient balance).
            $amountStr = $this->floorAmountString($rawBal, 7);
            if ($this->parseAmount($amountStr) < self::MIN_TRANSFER) {
                continue;
            }
            $result = $this->stellarClient->executeGasless([
                'sender_address' => $from,
                'encrypted_stellar_private_key' => $key,
                'recipient' => $to,
                'amount' => $amountStr,
                'currency' => $asset,
            ]);
            if (empty($result['success'])) {
                $remainingStables = $this->parseAmount((string) ($balances['USDC'] ?? '0'))
                    + $this->parseAmount((string) ($balances['USDT'] ?? '0'));

                return [
                    'status' => 'failed',
                    'error' => (string) ($result['error'] ?? "Stellar {$asset} transfer failed"),
                    'remaining_stables' => $remainingStables,
                    'remaining_usdc' => $remainingStables,
                    'attempted_asset' => $asset,
                    'attempted_amount' => $amountStr,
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

        $rawUsdc = (string) ($balances['USDC'] ?? '0');
        $balance = $this->parseAmount($rawUsdc);
        if ($balance < self::MIN_TRANSFER) {
            return ['status' => 'skipped', 'transfers' => []];
        }

        // Leave network fee on the custodial wallet so the transfer can pay gas.
        $balanceStr = $this->floorAmountString($rawUsdc, 6);
        $estimate = ArcGasFee::estimateForUser($user, $to, $balanceStr);
        $feeStr = ArcGasFee::prefundUsdc($estimate);
        if ($feeStr === null || $feeStr === '') {
            $feeStr = !empty($estimate['wallet_deployed']) ? '0.03' : '0.12';
        }
        $fee = $this->parseAmount($feeStr);
        $send = $this->parseAmount($balanceStr) - $fee;
        if ($send < self::MIN_TRANSFER) {
            return [
                'status' => 'skipped',
                'reason' => 'balance_below_fee',
                'balance' => $balanceStr,
                'fee' => $this->floorAmountString((string) $fee, 6),
            ];
        }

        $amountStr = $this->floorAmountString((string) $send, 6);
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
                'remaining_usdc' => $balance,
                'attempted_amount' => $amountStr,
            ];
        }

        return [
            'status' => 'ok',
            'transfers' => [[
                'asset' => 'USDC',
                'amount' => $amountStr,
                'fee_reserved' => $this->floorAmountString((string) $fee, 6),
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

    /** @deprecated Use floorAmountString — kept for dust metadata helpers. */
    private function formatAmount(float $amount): string
    {
        return $this->floorAmountString((string) $amount, 6);
    }

    /**
     * Truncate (never round up) so sweep amounts cannot exceed on-chain balance.
     */
    private function floorAmountString(string $raw, int $decimals): string
    {
        return StellarBalanceService::floorAmountString($raw, $decimals);
    }
}
