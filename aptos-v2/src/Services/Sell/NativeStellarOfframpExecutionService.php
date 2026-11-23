<?php

declare(strict_types=1);

namespace AptosV2\Services\Sell;

use App\Models\User;
use App\Services\SendraCentiivRampService;
use App\Services\WhatsAppService;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Persistence\TransactionHistoryRepository;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarPasskeyUrls;
use AptosV2\Support\StellarServiceClient;

/**
 * Native Stellar USDC → Centiiv pay-in (PIN path or passkey-preferred path).
 */
final class NativeStellarOfframpExecutionService
{
    public function __construct(
        private User $userModel,
        private WhatsAppService $whatsapp,
        private PendingTransactionRepository $pendingTx,
        private TransactionHistoryRepository $txHistory,
        private CentiivOfframpOrderService $centiivOrders,
        private StellarServiceClient $stellarClient,
    ) {
    }

    /**
     * Create Centiiv Stellar order + pay-in address for a pending offramp (idempotent).
     * Used by PIN execution and by the passkey confirm page (no PIN).
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $pending
     * @return array{success: bool, payin?: string, order_id?: string, sender?: string, error?: string}
     */
    public function preparePayin(string $from, array $user, array $pending): array
    {
        $pendingId = (string) ($pending['id'] ?? '');
        $meta = $this->pendingTx->decodeMeta($pending);

        $existingPayin = trim((string) ($meta['centiiv_payin_address'] ?? ''));
        $preferPasskey = StellarPasskeyUrls::shouldUsePasskeyForStellar($user)
            || (!empty($meta['needs_stellar_passkey_sign']) && StellarPasskeyUrls::userHasPasskey($user));
        $stellarAddr = (string) (StellarAddress::activeFromUser($user) ?? '');
        if ($existingPayin !== '') {
            $sender = $stellarAddr !== ''
                ? $stellarAddr
                : trim((string) ($meta['stellar_sender_address'] ?? ''));

            return [
                'success' => true,
                'payin' => $existingPayin,
                'order_id' => (string) ($meta['centiiv_order_id'] ?? ''),
                'sender' => $sender,
            ];
        }

        $sellCtx = is_array($meta['sell_ctx'] ?? null) ? $meta['sell_ctx'] : [];
        $sellCtx['centiiv_network'] = 'STELLAR';

        $amount = (float) ($pending['amount'] ?? 0);
        if ($stellarAddr === '') {
            return ['success' => false, 'error' => 'No Stellar wallet on file.'];
        }

        $ledgerAsset = \AptosV2\Support\StellarStable::display((string) ($pending['currency'] ?? 'USDC'));
        // Centiiv refundAddress must be classic G…/M… — never the user's C… smart account.
        $sellCtx['refund_address'] = \App\Services\SendraOfframpBridge::centiivRefundAddressForNetwork('STELLAR');
        $agg = new SendraCentiivRampService();
        $created = $this->centiivOrders->createFromMeta(
            $from,
            $sellCtx,
            \AptosV2\Support\StellarStable::centiivAsset($ledgerAsset),
            $amount,
            'Sendra WhatsApp Stellar sell ' . $from,
            [
                'sendra_ramp_kind' => 'stellar_offramp',
                'sendra_user_stellar' => $stellarAddr,
                'sendra_dest_chain' => 'stellar',
            ],
            $agg
        );
        if (empty($created['success'])) {
            return ['success' => false, 'error' => (string) ($created['error'] ?? 'Could not open payout order.')];
        }

        $payin = SendraCentiivRampService::extractStellarDepositAddress($created['data']);
        if ($payin === null || $payin === '') {
            $payin = $this->centiivOrders->resolvePayin($created['data'], $from);
        }
        if ($payin === null || $payin === '') {
            return ['success' => false, 'error' => 'Payout partner did not return a Stellar deposit address.'];
        }

        if ($pendingId !== '') {
            $this->pendingTx->mergeMeta($pendingId, [
                'centiiv_order_id' => $created['order_id'],
                'centiiv_payin_address' => $payin,
                'chain' => 'stellar',
                'needs_stellar_passkey_sign' => $preferPasskey,
                'stellar_passkey_sign_kind' => $preferPasskey ? 'offramp' : null,
                'stellar_sender_address' => $stellarAddr,
            ]);
            $this->pendingTx->updateRecipient($pendingId, $payin);
        }

        return [
            'success' => true,
            'payin' => $payin,
            'order_id' => (string) ($created['order_id'] ?? ''),
            'sender' => $stellarAddr,
        ];
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $pending
     * @return array{success: bool, error?: string, awaiting_passkey?: bool}
     */
    public function execute(string $from, array $user, array $pending): array
    {
        $pendingId = (string) ($pending['id'] ?? '');
        $preferPasskey = StellarPasskeyUrls::shouldUsePasskeyForStellar($user);
        $stellarKey = (string) ($user['encrypted_stellar_private_key'] ?? '');
        $ledgerAsset = \AptosV2\Support\StellarStable::display((string) ($pending['currency'] ?? 'USDC'));

        $prepared = $this->preparePayin($from, $user, $pending);
        if (empty($prepared['success'])) {
            $msg = (string) ($prepared['error'] ?? 'Could not open payout order.');
            $this->fail($from, $pendingId, $msg);

            return ['success' => false, 'error' => $msg];
        }

        $payin = (string) ($prepared['payin'] ?? '');
        $stellarAddr = (string) ($prepared['sender'] ?? '');

        // Preferred passkey users should not hit PIN execute; safety net only.
        if ($preferPasskey) {
            $this->userModel->setPendingTransaction($from, $pendingId);
            $url = StellarPasskeyUrls::buildConfirmUrl(
                $pendingId,
                $from,
                strtotime((string) ($pending['expires_at'] ?? '')) ?: (time() + 300)
            );
            $this->whatsapp->sendCTAUrlButton(
                $from,
                "✅ Payout order ready.\n\n"
                . "Debit *{$pending['amount']} {$ledgerAsset}* from your Stellar passkey wallet to finish cash-out.\n\n",
                'Authenticate',
                $url
            );

            return ['success' => true, 'awaiting_passkey' => true];
        }

        if ($stellarAddr === '' || $stellarKey === '') {
            $this->fail($from, $pendingId, 'No Stellar wallet on file.');

            return ['success' => false, 'error' => 'missing_stellar_wallet'];
        }

        $xfer = $this->stellarClient->executeGasless([
            'sender_address' => $stellarAddr,
            'encrypted_stellar_private_key' => $stellarKey,
            'recipient' => $payin,
            'amount' => (string) $pending['amount'],
            'currency' => \AptosV2\Support\StellarStable::serviceCurrency($ledgerAsset),
        ]);

        $this->userModel->clearPendingTransaction($from);

        if (empty($xfer['success'])) {
            $err = (string) ($xfer['error'] ?? 'Stellar transfer failed');
            if ($pendingId !== '') {
                $this->pendingTx->updateStatus($pendingId, 'failed');
            }
            $this->whatsapp->sendMessage($from, "❌ Cash-out transfer failed: {$err}\n\nYour Stellar balance may be unchanged. Try again or contact support@usesendra.com");

            return ['success' => false, 'error' => $err];
        }

        $hash = (string) ($xfer['tx_hash'] ?? '');
        $explorer = (string) ($xfer['explorer_url'] ?? '');
        if ($pendingId !== '') {
            $this->pendingTx->updateStatus($pendingId, 'confirmed', $hash);
        }
        $this->txHistory->record([
            'user_phone' => $from,
            'direction' => 'out',
            'amount' => $pending['amount'],
            'currency' => $pending['currency'] ?? 'USDC',
            'status' => 'confirmed',
            'aptos_address' => $stellarAddr,
            'counterparty' => $payin,
            'tx_hash' => $hash,
            'explorer_url' => $explorer,
        ]);

        $body = "✅ *Stellar payout sent*\n\n"
            . "Debited *{$pending['amount']} {$ledgerAsset}* on Stellar.\n"
            . "You'll get a bank receipt when the transfer completes.";
        if ($explorer !== '') {
            $this->whatsapp->sendCTAUrlButton($from, $body, 'View on Stellar', $explorer);
        } else {
            $this->whatsapp->sendMessage($from, $body);
        }

        return ['success' => true];
    }

    private function fail(string $from, string $pendingId, string $msg): void
    {
        if ($pendingId !== '') {
            $this->pendingTx->updateStatus($pendingId, 'cancelled');
        }
        $this->userModel->clearPendingTransaction($from);
        $this->whatsapp->sendMessage($from, "❌ {$msg}\n\nYour wallet was not debited.");
    }
}
