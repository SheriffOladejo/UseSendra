<?php

declare(strict_types=1);

namespace AptosV2\Services\Sell;

use App\Models\User;
use App\Services\SendraCentiivRampService;
use App\Services\WhatsAppService;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Persistence\TransactionHistoryRepository;
use AptosV2\Support\ArcAddress;
use AptosV2\Support\ArcGasFee;
use AptosV2\Support\ArcPasskeyUrls;
use AptosV2\Support\ArcServiceClient;

/**
 * Native Arc USDC → Centiiv pay-in (PIN path or passkey-preferred path).
 */
final class NativeArcOfframpExecutionService
{
    public function __construct(
        private User $userModel,
        private WhatsAppService $whatsapp,
        private PendingTransactionRepository $pendingTx,
        private TransactionHistoryRepository $txHistory,
        private CentiivOfframpOrderService $centiivOrders,
        private ArcServiceClient $arcClient,
    ) {
    }

    /**
     * Create Centiiv Arc order + pay-in address for a pending offramp (idempotent).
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
        $preferPasskey = ArcPasskeyUrls::shouldUsePasskeyForArc($user)
            || (!empty($meta['needs_arc_passkey_sign']) && ArcPasskeyUrls::userHasPasskey($user));
        $arcAddr = (string) (ArcAddress::activeFromUser($user) ?? '');
        if ($existingPayin !== '') {
            $sender = $arcAddr !== ''
                ? $arcAddr
                : trim((string) ($meta['arc_sender_address'] ?? ''));

            return [
                'success' => true,
                'payin' => $existingPayin,
                'order_id' => (string) ($meta['centiiv_order_id'] ?? ''),
                'sender' => $sender,
            ];
        }

        $sellCtx = is_array($meta['sell_ctx'] ?? null) ? $meta['sell_ctx'] : [];
        $sellCtx['centiiv_network'] = 'ARC';

        $amount = (float) ($pending['amount'] ?? 0);
        if ($arcAddr === '') {
            return ['success' => false, 'error' => 'No Arc wallet on file.'];
        }
        if (strtoupper((string) ($pending['currency'] ?? 'USDC')) !== 'USDC') {
            return ['success' => false, 'error' => 'Arc cash-out is USDC only.'];
        }

        $sellCtx['refund_address'] = $arcAddr;
        $agg = new SendraCentiivRampService();
        $created = $this->centiivOrders->createFromMeta(
            $from,
            $sellCtx,
            'USDC',
            $amount,
            'Sendra WhatsApp Arc sell ' . $from,
            [
                'sendra_ramp_kind' => 'arc_offramp',
                'sendra_user_arc' => $arcAddr,
                'sendra_dest_chain' => 'arc',
            ],
            $agg
        );
        if (empty($created['success'])) {
            return ['success' => false, 'error' => (string) ($created['error'] ?? 'Could not open payout order.')];
        }

        $payin = SendraCentiivRampService::extractEvmDepositAddress($created['data']);
        if ($payin === null || $payin === '') {
            return ['success' => false, 'error' => 'Payout partner did not return an Arc deposit address.'];
        }

        if ($pendingId !== '') {
            $this->pendingTx->mergeMeta($pendingId, [
                'centiiv_order_id' => $created['order_id'],
                'centiiv_payin_address' => $payin,
                'chain' => 'arc',
                'needs_arc_passkey_sign' => $preferPasskey,
                'arc_passkey_sign_kind' => $preferPasskey ? 'offramp' : null,
                'arc_sender_address' => $arcAddr,
            ]);
            $this->pendingTx->updateRecipient($pendingId, $payin);
        }

        return [
            'success' => true,
            'payin' => $payin,
            'order_id' => (string) ($created['order_id'] ?? ''),
            'sender' => $arcAddr,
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
        $preferPasskey = ArcPasskeyUrls::shouldUsePasskeyForArc($user);
        $arcKey = (string) ($user['encrypted_arc_private_key'] ?? '');

        $prepared = $this->preparePayin($from, $user, $pending);
        if (empty($prepared['success'])) {
            $msg = (string) ($prepared['error'] ?? 'Could not open payout order.');
            $this->fail($from, $pendingId, $msg);

            return ['success' => false, 'error' => $msg];
        }

        $payin = (string) ($prepared['payin'] ?? '');
        $arcAddr = (string) ($prepared['sender'] ?? '');

        // Preferred passkey users should not hit PIN execute; safety net only.
        if ($preferPasskey) {
            $amountStr = (string) ($pending['amount'] ?? '');
            $afford = ArcGasFee::assertCanSend($user, $amountStr, $payin !== '' ? $payin : null);
            if (empty($afford['ok'])) {
                $this->fail($from, $pendingId, (string) ($afford['error'] ?? 'insufficient Arc USDC'));

                return ['success' => false, 'error' => 'insufficient_for_fee'];
            }
            $this->userModel->setPendingTransaction($from, $pendingId);
            $url = ArcPasskeyUrls::buildConfirmUrl(
                $pendingId,
                $from,
                strtotime((string) ($pending['expires_at'] ?? '')) ?: (time() + 300)
            );
            $feeLine = ArcGasFee::whatsappLine(is_array($afford['estimate'] ?? null) ? $afford['estimate'] : null);
            $feeBlock = $feeLine !== '' ? $feeLine . "\n\n" : '';
            $this->whatsapp->sendCTAUrlButton(
                $from,
                "✅ Payout order ready.\n\n"
                . "Debit *{$amountStr} USDC* from your Arc passkey wallet to finish cash-out.\n"
                . $feeBlock,
                'Authenticate',
                $url
            );

            return ['success' => true, 'awaiting_passkey' => true];
        }

        if ($arcAddr === '' || $arcKey === '') {
            $this->fail($from, $pendingId, 'No Arc wallet on file.');

            return ['success' => false, 'error' => 'missing_arc_wallet'];
        }

        $xfer = $this->arcClient->execute([
            'sender_address' => $arcAddr,
            'encrypted_arc_private_key' => $arcKey,
            'recipient' => $payin,
            'amount' => (string) $pending['amount'],
            'currency' => 'USDC',
        ]);

        $this->userModel->clearPendingTransaction($from);

        if (empty($xfer['success'])) {
            $err = (string) ($xfer['error'] ?? 'Arc transfer failed');
            if ($pendingId !== '') {
                $this->pendingTx->updateStatus($pendingId, 'failed');
            }
            $this->whatsapp->sendMessage($from, "❌ Cash-out transfer failed: " . $this->userTransferError($err) . "\n\nCheck your Arc balance before trying again, so the same USDC is not sent twice.");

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
            'currency' => 'USDC',
            'status' => 'confirmed',
            'aptos_address' => $arcAddr,
            'counterparty' => $payin,
            'tx_hash' => $hash,
            'explorer_url' => $explorer,
        ]);

        $body = "✅ *Arc payout sent*\n\n"
            . "Debited *{$pending['amount']} USDC* on Arc.\n"
            . "You'll get a bank receipt when the transfer completes.";
        if ($explorer !== '') {
            $this->whatsapp->sendCTAUrlButton($from, $body, 'View on Arc', $explorer);
        } else {
            $this->whatsapp->sendMessage($from, $body);
        }

        return ['success' => true];
    }

    private function userTransferError(string $err): string
    {
        if (preg_match('/took too long|timed out|timeout|eth_sendRawTransaction|0x02f/i', $err) === 1 || strlen($err) > 180) {
            return 'The Arc network was slow to confirm. Your balance may already have been debited.';
        }

        return $err;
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
