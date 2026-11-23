<?php

declare(strict_types=1);

namespace AptosV2\Services\Sell;

use App\Models\User;
use App\Services\SendraDayaAptosService;
use App\Services\WhatsAppService;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Persistence\TransactionHistoryRepository;
use AptosV2\Support\AptosAddress;
use AptosV2\Support\AptosPasskeyUrls;
use AptosV2\Support\AptosServiceClient;

/**
 * After PIN: create Daya crypto funding account, gasless-send Aptos USDC/USDT.
 */
final class DayaOfframpExecutionService
{
    public function __construct(
        private User $userModel,
        private WhatsAppService $whatsapp,
        private PendingTransactionRepository $pendingTx,
        private TransactionHistoryRepository $txHistory,
        private AptosServiceClient $aptosClient,
        private SendraDayaAptosService $daya = new SendraDayaAptosService(),
    ) {
    }

    /**
     * Create Daya crypto funding account for passkey confirm (no PIN). Idempotent.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $pending
     * @return array{success: bool, payin?: string, sender?: string, error?: string}
     */
    public function preparePayin(string $from, array $user, array $pending): array
    {
        $pendingId = (string) ($pending['id'] ?? '');
        $meta = $this->pendingTx->decodeMeta($pending);
        $preferPasskey = AptosPasskeyUrls::shouldUsePasskeyForAptos($user)
            || (!empty($meta['needs_aptos_passkey_sign']) && AptosPasskeyUrls::userHasPasskey($user));
        $sender = (string) (AptosAddress::activeFromUser($user) ?? '');

        $existing = trim((string) ($meta['daya_deposit_address'] ?? ''));
        if ($existing === '') {
            $existing = trim((string) ($pending['recipient_address'] ?? ''));
            if ($existing !== '' && $existing === $sender) {
                $existing = '';
            }
        }
        if ($existing !== '') {
            return [
                'success' => true,
                'payin' => $existing,
                'sender' => $sender,
            ];
        }

        $amount = (string) ($pending['amount'] ?? $meta['crypto_amount'] ?? '');
        $asset = strtoupper((string) ($pending['currency'] ?? $meta['asset'] ?? 'USDC'));
        $meta['asset'] = $asset;
        $meta['crypto_amount'] = (float) $amount;

        $created = $this->daya->createSellFundingAccount($from, $user, $meta);
        if (empty($created['success'])) {
            return [
                'success' => false,
                'error' => (string) ($created['user_message'] ?? 'Could not open payout funding account.'),
            ];
        }

        $deposit = (string) ($created['deposit_address'] ?? '');
        if ($deposit === '') {
            return ['success' => false, 'error' => 'Payout partner did not return an Aptos deposit address.'];
        }

        $patch = is_array($created['meta_patch'] ?? null) ? $created['meta_patch'] : [];
        $patch['daya_deposit_address'] = $deposit;
        $patch['needs_aptos_passkey_sign'] = $preferPasskey;
        $patch['aptos_passkey_sign_kind'] = $preferPasskey ? 'offramp' : null;
        $patch['aptos_sender_address'] = $sender;
        if ($pendingId !== '') {
            $this->pendingTx->mergeMeta($pendingId, $patch);
            $this->pendingTx->updateRecipient($pendingId, $deposit);
        }

        return [
            'success' => true,
            'payin' => $deposit,
            'sender' => $sender,
        ];
    }

    /**
     * After passkey signed the Aptos → Daya deposit transfer.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $pending
     * @return array{success: bool, error?: string}
     */
    public function completePasskeyDeposit(string $from, array $user, array $pending, string $hash): array
    {
        $pendingId = (string) ($pending['id'] ?? '');
        $meta = $this->pendingTx->decodeMeta($pending);
        $deposit = trim((string) ($meta['daya_deposit_address'] ?? $pending['recipient_address'] ?? ''));
        $amount = (string) ($pending['amount'] ?? $meta['crypto_amount'] ?? '');
        $asset = strtoupper((string) ($pending['currency'] ?? $meta['asset'] ?? 'USDC'));
        $sender = (string) (AptosAddress::passkeyFromUser($user) ?? '');
        $explorer = 'https://explorer.aptoslabs.com/txn/' . $hash;

        if ($pendingId !== '') {
            $this->pendingTx->updateStatus($pendingId, 'pending', $hash !== '' ? $hash : null);
            $this->pendingTx->mergeMeta($pendingId, [
                'aptos_passkey_signed' => true,
                'aptos_tx_hash' => $hash,
                'daya_deposit_address' => $deposit,
            ]);
        }

        $this->txHistory->record([
            'user_phone' => $from,
            'direction' => 'out',
            'amount' => $amount,
            'currency' => $asset,
            'status' => 'confirmed',
            'aptos_address' => $sender,
            'counterparty' => $deposit,
            'tx_hash' => $hash,
            'explorer_url' => $explorer,
        ]);

        $this->userModel->clearPendingTransaction($from);

        return ['success' => true];
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $pending
     * @return array{success: bool, error?: string}
     */
    public function execute(string $from, array $user, array $pending): array
    {
        $pendingId = (string) ($pending['id'] ?? '');
        $meta = $this->pendingTx->decodeMeta($pending);
        if (empty($meta['pin_claimed'])) {
            return ['success' => false, 'error' => 'PIN not claimed for this transaction.'];
        }

        $amount = (string) ($pending['amount'] ?? $meta['crypto_amount'] ?? '');
        $asset = strtoupper((string) ($pending['currency'] ?? $meta['asset'] ?? 'USDC'));

        $prepared = $this->preparePayin($from, $user, $pending);
        if (empty($prepared['success'])) {
            if ($pendingId !== '') {
                $this->pendingTx->updateStatus($pendingId, 'cancelled');
            }
            $this->userModel->clearPendingTransaction($from);
            $msg = (string) ($prepared['error'] ?? '❌ Payout setup failed. Try again.');
            $this->whatsapp->sendMessage($from, $msg);

            return ['success' => false, 'error' => $msg];
        }

        $deposit = (string) ($prepared['payin'] ?? '');
        $pending = $this->pendingTx->findById($pendingId) ?? $pending;

        // Preferred passkey users should not hit PIN execute; safety net only.
        if (AptosPasskeyUrls::shouldUsePasskeyForAptos($user)) {
            $this->userModel->setPendingTransaction($from, $pendingId);
            $url = AptosPasskeyUrls::buildConfirmUrl(
                $pendingId,
                $from,
                strtotime((string) ($pending['expires_at'] ?? '')) ?: (time() + 300)
            );
            $this->whatsapp->sendCTAUrlButton(
                $from,
                "✅ Payout order ready.\n\n"
                . "Debit *{$amount} {$asset}* from your Aptos passkey wallet to finish cash-out.\n\n",
                'Authenticate',
                $url
            );

            return ['success' => true, 'awaiting_passkey' => true];
        }

        $custodialSender = (string) (AptosAddress::fromUser($user) ?? '');
        $custodialKey = (string) ($user['encrypted_private_key'] ?? '');
        if ($custodialSender === '' || $custodialKey === '') {
            if ($pendingId !== '') {
                $this->pendingTx->updateStatus($pendingId, 'failed');
            }
            $this->userModel->clearPendingTransaction($from);
            $this->whatsapp->sendMessage($from, '❌ No custodial Aptos wallet on file. Type *sell* to try again.');

            return ['success' => false, 'error' => 'missing_custodial_aptos'];
        }

        $result = $this->aptosClient->executeGasless([
            'sender_address' => $custodialSender,
            'encrypted_private_key' => $custodialKey,
            'recipient' => $deposit,
            'amount' => $amount,
            'currency' => $asset,
        ], 150);

        $this->userModel->clearPendingTransaction($from);

        if (empty($result['success'])) {
            if ($pendingId !== '') {
                $this->pendingTx->updateStatus($pendingId, 'failed');
            }
            $err = (string) ($result['error'] ?? 'Wallet send failed');
            $this->whatsapp->sendMessage(
                $from,
                "❌ Could not send *{$amount} {$asset}* from your wallet.\n\n{$err}\n\nYour bank was not paid. Type *sell* to try again."
            );

            return ['success' => false, 'error' => $err];
        }

        $hash = (string) ($result['tx_hash'] ?? $result['hash'] ?? '');
        if ($pendingId !== '') {
            $this->pendingTx->updateStatus($pendingId, 'pending', $hash !== '' ? $hash : null);
            $this->pendingTx->mergeMeta($pendingId, [
                'aptos_tx_hash' => $hash,
                'daya_deposit_address' => $deposit,
            ]);
        }

        $explorer = (string) ($result['explorer_url'] ?? '');
        $this->txHistory->record([
            'user_phone' => $from,
            'direction' => 'out',
            'amount' => $amount,
            'currency' => $asset,
            'status' => 'confirmed',
            'aptos_address' => $custodialSender,
            'counterparty' => $deposit,
            'tx_hash' => $hash,
            'explorer_url' => $explorer,
        ]);

        $this->whatsapp->sendMessage(
            $from,
            "✅ *{$amount} {$asset}* left your Aptos wallet.\n\n" .
            "Sendra is converting to Naira. You'll get a receipt when the bank transfer completes."
        );

        return ['success' => true];
    }
}
