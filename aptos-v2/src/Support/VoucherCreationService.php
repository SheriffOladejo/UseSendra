<?php

declare(strict_types=1);

namespace AptosV2\Support;

use App\Models\User;
use App\Services\SendraVoucherService;
use App\Services\WhatsAppService;
use AptosV2\Persistence\PendingTransactionRepository;

/**
 * Queue voucher escrow funding when sending to a phone number not yet on Sendra.
 * Supports Aptos, Stellar (C escrow), and Arc (EOA escrow).
 */
final class VoucherCreationService
{
    public function __construct(
        private \PDO $db,
        private WhatsAppService $whatsapp,
        private User $userModel,
    ) {
    }

    /**
     * @param array<string, mixed> $user
     * @return array{success: bool, pending_id?: string, reason?: string}
     */
    public function create(
        string $from,
        array $user,
        string $recipientPhone,
        string $amount,
        string $currency,
        string $chain = 'aptos'
    ): array {
        $chain = SendraVoucherService::normalizeChain($chain);
        $currency = strtoupper(trim($currency));
        if ($chain === 'arc' && $currency !== 'USDC') {
            $this->whatsapp->sendMessage($from, '❌ Arc vouchers are USDC only.');

            return ['success' => false, 'reason' => 'arc_usdc_only'];
        }

        $usePasskey = match ($chain) {
            'stellar' => StellarPasskeyUrls::shouldUsePasskeyForStellar($user),
            'arc' => ArcPasskeyUrls::shouldUsePasskeyForArc($user),
            default => AptosPasskeyUrls::shouldUsePasskeyForAptos($user),
        };
        $hasCustodial = match ($chain) {
            'stellar' => !empty($user['encrypted_stellar_private_key']) && StellarAddress::fromUser($user) !== null,
            'arc' => !empty($user['encrypted_arc_private_key']) && ArcAddress::fromUser($user) !== null,
            default => !empty($user['encrypted_private_key']) && AptosAddress::fromUser($user) !== null,
        };

        if (!$usePasskey && !$hasCustodial) {
            $label = match ($chain) {
                'stellar' => 'Stellar',
                'arc' => 'Arc',
                default => 'Aptos',
            };
            $this->whatsapp->sendMessage(
                $from,
                "⚠️ *{$recipientPhone}* is not on Sendra yet.\n\n" .
                "Your {$label} wallet can’t fund vouchers from PIN. Use a passkey wallet, or ask them to sign up."
            );

            return ['success' => false, 'reason' => 'no_fundable_wallet'];
        }

        if (!SendraVoucherService::isEscrowConfiguredForChain($chain)) {
            $this->whatsapp->sendMessage(
                $from,
                "❌ Voucher escrow is not configured for this network yet. Please contact support."
            );

            return ['success' => false, 'reason' => 'voucher_escrow_not_configured'];
        }

        if (!empty($user['pending_tx_id'])) {
            $this->whatsapp->sendMessage(
                $from,
                "⚠️ You already have a pending transaction. Tap *Enter PIN* on our last message, or type *cancel*."
            );

            return ['success' => false, 'reason' => 'pending_tx_exists'];
        }

        if (!$usePasskey && empty($user['pin_hash'])) {
            $this->whatsapp->sendMessage(
                $from,
                "⚠️ You haven't set a PIN yet.\nSet one now to enable vouchers:"
            );
            $this->userModel->update($from, ['awaiting_pin_setup' => 1]);
            $this->sendSetupPrompt($from);

            return ['success' => false, 'reason' => 'no_pin'];
        }

        $pendingRepo = new PendingTransactionRepository($this->db);
        if (CustodialMigration::interceptIfNeeded($this->whatsapp, $this->userModel, $pendingRepo, $from, $user)) {
            return ['success' => false, 'reason' => 'migration_required'];
        }

        $escrow = SendraVoucherService::escrowAddressForChain($chain);
        $chainLabel = match ($chain) {
            'stellar' => 'Stellar',
            'arc' => 'Arc',
            default => 'Aptos',
        };

        $pendingId = bin2hex(random_bytes(16));
        $expiresAt = date('Y-m-d H:i:s', time() + 300);
        $meta = [
            'kind' => 'voucher_escrow_fund',
            'aptos_v2' => true,
            'chain' => $chain,
            'origin_whatsapp_phone_id' => $this->whatsapp->getPhoneNumberId(),
            'recipient_phone' => $recipientPhone,
            'summary' => "Fund {$amount} {$currency} {$chainLabel} voucher escrow for {$recipientPhone}",
        ];
        if ($chain === 'aptos') {
            $meta['needs_aptos_passkey_sign'] = $usePasskey;
            $meta['aptos_passkey_sign_kind'] = $usePasskey ? 'voucher' : null;
            $meta['aptos_sender_address'] = $usePasskey
                ? (string) (AptosAddress::passkeyFromUser($user) ?? '')
                : (string) (AptosAddress::fromUser($user) ?? '');
        } elseif ($chain === 'stellar') {
            $meta['needs_stellar_passkey_sign'] = $usePasskey;
            $meta['stellar_passkey_sign_kind'] = $usePasskey ? 'voucher' : null;
            $meta['stellar_sender_address'] = $usePasskey
                ? (string) (StellarAddress::passkeyFromUser($user) ?? '')
                : (string) (StellarAddress::fromUser($user) ?? '');
        } else {
            $meta['needs_arc_passkey_sign'] = $usePasskey;
            $meta['arc_passkey_sign_kind'] = $usePasskey ? 'voucher' : null;
            $meta['arc_sender_address'] = $usePasskey
                ? (string) (ArcAddress::passkeyFromUser($user) ?? '')
                : (string) (ArcAddress::fromUser($user) ?? '');
        }

        $humanDescription = json_encode($meta, JSON_UNESCAPED_UNICODE);

        try {
            $stmt = $this->db->prepare('
                INSERT INTO pending_transactions
                    (id, user_phone, tx_type, amount, currency, recipient_address, human_description, expires_at, status, created_at)
                VALUES
                    (:id, :user_phone, :tx_type, :amount, :currency, :recipient_address, :human_description, :expires_at, \'pending\', NOW())
            ');
            $stmt->execute([
                'id' => $pendingId,
                'user_phone' => $from,
                'tx_type' => 'voucher_escrow_fund',
                'amount' => $amount,
                'currency' => $currency,
                'recipient_address' => $escrow,
                'human_description' => $humanDescription,
                'expires_at' => $expiresAt,
            ]);
        } catch (\PDOException $e) {
            error_log('VoucherCreationService: ' . $e->getMessage());
            $this->whatsapp->sendMessage($from, '❌ Could not create voucher. Please try again.');

            return ['success' => false];
        }

        $this->userModel->setPendingTransaction($from, $pendingId);

        $body =
            "🎟️ *Confirm voucher escrow* ({$chainLabel})\n\n" .
            "Recipient: *{$recipientPhone}*\n" .
            "Amount: *{$amount} {$currency}*\n\n" .
            "Sendra will lock these funds in escrow. If the voucher is not claimed within *48 hours*, we will return it to your wallet automatically.\n\n";

        if ($usePasskey) {
            $url = match ($chain) {
                'stellar' => StellarPasskeyUrls::buildConfirmUrl($pendingId, $from, time() + 300),
                'arc' => ArcPasskeyUrls::buildConfirmUrl($pendingId, $from, time() + 300),
                default => AptosPasskeyUrls::buildConfirmUrl($pendingId, $from, time() + 300),
            };
            $this->whatsapp->sendCTAUrlButton(
                $from,
                $body . 'Type *cancel* to abort.',
                'Authenticate',
                $url
            );
        } else {
            $url = V2PinConfirmUrls::buildConfirmUrl($pendingId, $from, time() + 300);
            $this->whatsapp->sendCTAUrlButton(
                $from,
                $body . "🔐 Tap *Enter PIN* below to fund the voucher securely.\n\nType *cancel* to abort.",
                'Enter PIN',
                $url
            );
        }

        error_log(
            "Voucher escrow queued: pending={$pendingId} chain={$chain} phone={$recipientPhone} " .
            "amount={$amount} {$currency} by={$from} passkey=" . ($usePasskey ? '1' : '0')
        );

        return ['success' => true, 'pending_id' => $pendingId];
    }

    private function sendSetupPrompt(string $phone): void
    {
        $url = \App\Services\PinConfirmTokenService::buildSetupUrl($phone, time() + 30 * 60);

        $this->whatsapp->sendCTAUrlButton(
            $phone,
            "🔐 *Set your transaction PIN*\n\n" .
            "Choose a *6-digit PIN* you'll use to confirm sends and vouchers.\n\n" .
            'Tap *Set PIN* below to open the secure page.',
            'Set PIN',
            $url
        );
    }
}
