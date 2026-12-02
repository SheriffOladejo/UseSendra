<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use AptosV2\Support\AptosAddress;
use AptosV2\Support\AptosPasskeyUrls;
use AptosV2\Support\AptosServiceClient;
use AptosV2\Support\ArcAddress;
use AptosV2\Support\ArcPasskeyUrls;
use AptosV2\Support\ArcServiceClient;
use AptosV2\Support\ArcWalletService;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarPasskeyUrls;
use AptosV2\Support\StellarServiceClient;
use AptosV2\Support\StellarWalletService;

/**
 * Escrow-backed voucher lifecycle: fund escrow, release to recipient, refund on expiry.
 * Chains: Aptos (FA), Stellar (Soroban C escrow), Arc (EOA escrow).
 */
final class SendraVoucherService
{
    private StellarServiceClient $stellarClient;
    private ArcServiceClient $arcClient;

    public function __construct(
        private \PDO $db,
        private WhatsAppService $whatsapp,
        private User $userModel,
        private AptosServiceClient $aptosClient,
        ?StellarServiceClient $stellarClient = null,
        ?ArcServiceClient $arcClient = null,
    ) {
        $this->stellarClient = $stellarClient ?? new StellarServiceClient();
        $this->arcClient = $arcClient ?? new ArcServiceClient();
    }

    public static function normalizeChain(string $chain): string
    {
        $chain = strtolower(trim($chain));

        return in_array($chain, ['aptos', 'stellar', 'arc'], true) ? $chain : 'aptos';
    }

    public static function escrowAddressForChain(string $chain): string
    {
        $chain = self::normalizeChain($chain);

        return match ($chain) {
            'stellar' => trim((string) ($_ENV['SENDRA_VOUCHER_ESCROW_STELLAR_ADDRESS'] ?? getenv('SENDRA_VOUCHER_ESCROW_STELLAR_ADDRESS') ?: '')),
            'arc' => trim((string) ($_ENV['SENDRA_VOUCHER_ESCROW_ARC_ADDRESS'] ?? getenv('SENDRA_VOUCHER_ESCROW_ARC_ADDRESS') ?: '')),
            default => trim((string) ($_ENV['SENDRA_VOUCHER_ESCROW_ADDRESS'] ?? getenv('SENDRA_VOUCHER_ESCROW_ADDRESS') ?: '')),
        };
    }

    public static function escrowKeyForChain(string $chain): string
    {
        $chain = self::normalizeChain($chain);

        return match ($chain) {
            'stellar' => trim((string) ($_ENV['SENDRA_VOUCHER_ESCROW_STELLAR_ENCRYPTED_PRIVATE_KEY'] ?? getenv('SENDRA_VOUCHER_ESCROW_STELLAR_ENCRYPTED_PRIVATE_KEY') ?: '')),
            'arc' => trim((string) ($_ENV['SENDRA_VOUCHER_ESCROW_ARC_ENCRYPTED_PRIVATE_KEY'] ?? getenv('SENDRA_VOUCHER_ESCROW_ARC_ENCRYPTED_PRIVATE_KEY') ?: '')),
            default => trim((string) ($_ENV['SENDRA_VOUCHER_ESCROW_ENCRYPTED_PRIVATE_KEY'] ?? getenv('SENDRA_VOUCHER_ESCROW_ENCRYPTED_PRIVATE_KEY') ?: '')),
        };
    }

    public static function isEscrowConfiguredForChain(string $chain): bool
    {
        return self::escrowAddressForChain($chain) !== '' && self::escrowKeyForChain($chain) !== '';
    }

    public function isEscrowConfigured(): bool
    {
        return self::isEscrowConfiguredForChain('aptos')
            || self::isEscrowConfiguredForChain('stellar')
            || self::isEscrowConfiguredForChain('arc');
    }

    public function pendingEscrowVoucherCount(string $phone): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM vouchers
             WHERE recipient_phone = ?
               AND status = 'escrowed'
               AND expires_at > NOW()"
        );
        $stmt->execute([$phone]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $sender
     * @param array<string, mixed> $pending
     * @return array{success: bool, voucher_id?: string, tx_hash?: string, explorer_url?: string, error?: string}
     */
    public function finalizeEscrowFunding(array $sender, array $pending): array
    {
        $meta = $this->decodeMeta($pending);
        $chain = self::normalizeChain((string) ($meta['chain'] ?? 'aptos'));
        if (!self::isEscrowConfiguredForChain($chain)) {
            return ['success' => false, 'error' => 'Voucher escrow wallet is not configured for ' . $chain . '.'];
        }

        $recipientPhone = trim((string) ($meta['recipient_phone'] ?? ''));
        if ($recipientPhone === '') {
            return ['success' => false, 'error' => 'Voucher recipient phone is missing.'];
        }

        if ($this->shouldUsePasskey($sender, $chain)) {
            $label = $this->chainLabel($chain);

            return [
                'success' => false,
                'error' => "This voucher must be funded from your {$label} passkey wallet. Type cancel and create the voucher again.",
            ];
        }

        $senderCreds = $this->custodialSenderCreds($sender, $chain);
        if ($senderCreds === null) {
            return ['success' => false, 'error' => 'No custodial ' . $this->chainLabel($chain) . ' wallet on file to fund escrow.'];
        }

        $escrow = self::escrowAddressForChain($chain);
        $amount = (string) ($pending['amount'] ?? '');
        $currency = strtoupper((string) ($pending['currency'] ?? ''));
        $transfer = $this->executeTransfer(
            $chain,
            $senderCreds['address'],
            $senderCreds['key'],
            $escrow,
            $amount,
            $currency
        );
        if (empty($transfer['success'])) {
            return ['success' => false, 'error' => (string) ($transfer['error'] ?? 'Escrow funding failed.')];
        }

        $hash = (string) ($transfer['tx_hash'] ?? '');
        $explorerUrl = $this->explorerUrl($chain, $transfer, $hash);

        return $this->persistEscrowedVoucher(
            $sender,
            $pending,
            $chain,
            $senderCreds['address'],
            $escrow,
            $hash,
            $explorerUrl
        );
    }

    /**
     * @param array<string, mixed> $sender
     * @param array<string, mixed> $pending
     * @return array{success: bool, voucher_id?: string, tx_hash?: string, explorer_url?: string, error?: string}
     */
    public function recordEscrowFundingAfterPasskeyTransfer(array $sender, array $pending, string $hash): array
    {
        $meta = $this->decodeMeta($pending);
        $chain = self::normalizeChain((string) ($meta['chain'] ?? 'aptos'));
        if (!self::isEscrowConfiguredForChain($chain)) {
            return ['success' => false, 'error' => 'Voucher escrow wallet is not configured for ' . $chain . '.'];
        }

        $recipientPhone = trim((string) ($meta['recipient_phone'] ?? ''));
        if ($recipientPhone === '') {
            return ['success' => false, 'error' => 'Voucher recipient phone is missing.'];
        }
        $hash = trim($hash);
        if ($hash === '') {
            return ['success' => false, 'error' => 'Missing escrow funding tx hash.'];
        }

        $creatorAddress = $this->activeSenderAddress($sender, $chain);
        if ($creatorAddress === '') {
            return ['success' => false, 'error' => 'Missing sender ' . $this->chainLabel($chain) . ' address.'];
        }

        $escrow = self::escrowAddressForChain($chain);
        $explorerUrl = $this->explorerUrl($chain, ['success' => true], $hash);

        return $this->persistEscrowedVoucher(
            $sender,
            $pending,
            $chain,
            $creatorAddress,
            $escrow,
            $hash,
            $explorerUrl
        );
    }

    /**
     * @param array<string, mixed> $recipientUser
     * @return array{success: bool, claimed_count: int, failed_count: int, message?: string}
     */
    public function claimEscrowedForUser(array $recipientUser, ?string $token = null): array
    {
        $phone = trim((string) ($recipientUser['phone_number'] ?? ''));
        if ($phone === '') {
            return ['success' => false, 'claimed_count' => 0, 'failed_count' => 0, 'message' => 'Recipient account is incomplete.'];
        }

        $candidateRows = $token !== null && $token !== ''
            ? $this->findCandidateByToken($token)
            : $this->findCandidatesByPhone($phone);

        if ($candidateRows === []) {
            $message = $token !== null && $token !== '' ? 'Voucher not found or expired.' : 'No escrowed vouchers found.';

            return ['success' => false, 'claimed_count' => 0, 'failed_count' => 0, 'message' => $message];
        }

        $claimed = 0;
        $failed = 0;

        foreach ($candidateRows as $candidate) {
            $locked = $this->lockVoucher((string) $candidate['id'], 'escrowed', 'claiming');
            if ($locked === null) {
                continue;
            }

            if ((string) ($locked['recipient_phone'] ?? '') !== $phone) {
                $this->restoreVoucherStatus((string) $locked['id'], 'escrowed');
                if ($token !== null && $token !== '') {
                    return [
                        'success' => false,
                        'claimed_count' => $claimed,
                        'failed_count' => $failed + 1,
                        'message' => 'Phone number does not match voucher.',
                    ];
                }
                $failed++;
                continue;
            }

            if (strtotime((string) ($locked['expires_at'] ?? '')) <= time()) {
                $this->restoreVoucherStatus((string) $locked['id'], 'escrowed');
                if ($token !== null && $token !== '') {
                    return [
                        'success' => false,
                        'claimed_count' => $claimed,
                        'failed_count' => $failed + 1,
                        'message' => 'Voucher not found or expired.',
                    ];
                }
                $failed++;
                continue;
            }

            $fresh = $this->userModel->findByPhone($phone);
            $recipientUser = is_array($fresh) ? $fresh : $recipientUser;
            $ensured = $this->ensureRecipientChainWallet($recipientUser, self::normalizeChain((string) ($locked['chain'] ?? 'aptos')));
            if (empty($ensured['success']) || !is_array($ensured['user'] ?? null)) {
                $failed++;
                $this->restoreVoucherStatus((string) $locked['id'], 'escrowed');
                if ($token !== null && $token !== '') {
                    return [
                        'success' => false,
                        'claimed_count' => $claimed,
                        'failed_count' => $failed,
                        'message' => (string) ($ensured['error'] ?? 'Could not prepare recipient wallet.'),
                    ];
                }
                continue;
            }
            $recipientUser = $ensured['user'];

            $release = $this->releaseLockedVoucher($locked, $recipientUser);
            if (!empty($release['success'])) {
                $claimed++;
            } else {
                $failed++;
                $this->restoreVoucherStatus((string) $locked['id'], 'escrowed');
                if ($token !== null && $token !== '') {
                    return [
                        'success' => false,
                        'claimed_count' => $claimed,
                        'failed_count' => $failed,
                        'message' => (string) ($release['error'] ?? 'Voucher claim failed.'),
                    ];
                }
            }
        }

        if ($claimed === 0) {
            return [
                'success' => false,
                'claimed_count' => 0,
                'failed_count' => $failed,
                'message' => $token !== null && $token !== '' ? 'Voucher claim failed.' : 'No vouchers were released.',
            ];
        }

        return ['success' => true, 'claimed_count' => $claimed, 'failed_count' => $failed];
    }

    /**
     * @return array{success: bool, scanned: int, refunded: int, failed: int}
     */
    public function refundExpired(int $limit = 100): array
    {
        $limit = max(1, min($limit, 500));

        $stmt = $this->db->prepare("
            SELECT id
            FROM vouchers
            WHERE status = 'escrowed'
              AND expires_at <= NOW()
            ORDER BY expires_at ASC
            LIMIT {$limit}
        ");
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        $refunded = 0;
        $failed = 0;

        foreach ($rows as $row) {
            $locked = $this->lockVoucher((string) $row['id'], 'escrowed', 'refunding');
            if ($locked === null) {
                continue;
            }

            $chain = self::normalizeChain((string) ($locked['chain'] ?? 'aptos'));
            if (!self::isEscrowConfiguredForChain($chain)) {
                $failed++;
                $this->restoreVoucherStatus((string) $locked['id'], 'escrowed');
                error_log('voucher refund skipped: escrow not configured for ' . $chain . ' voucher ' . (string) $locked['id']);
                continue;
            }

            $senderPhone = trim((string) ($locked['created_by'] ?? ''));
            $sender = $senderPhone !== '' ? $this->userModel->findByPhone($senderPhone) : false;
            $senderAddress = is_array($sender) ? $this->activeSenderAddress($sender, $chain) : '';
            if ($sender === false || $senderAddress === '') {
                $failed++;
                $this->restoreVoucherStatus((string) $locked['id'], 'escrowed');
                error_log('voucher refund skipped: sender account missing for voucher ' . (string) $locked['id']);
                continue;
            }

            $refund = $this->executeTransfer(
                $chain,
                self::escrowAddressForChain($chain),
                self::escrowKeyForChain($chain),
                $senderAddress,
                (string) ($locked['amount'] ?? ''),
                (string) ($locked['currency'] ?? '')
            );
            if (empty($refund['success'])) {
                $failed++;
                $this->restoreVoucherStatus((string) $locked['id'], 'escrowed');
                error_log('voucher refund failed: ' . (string) ($refund['error'] ?? 'unknown error'));
                continue;
            }

            $hash = (string) ($refund['tx_hash'] ?? '');
            $explorerUrl = $this->explorerUrl($chain, $refund, $hash);
            $update = $this->db->prepare("
                UPDATE vouchers
                SET status = 'refunded',
                    refunded_at = NOW(),
                    refund_tx_hash = :refund_tx_hash
                WHERE id = :id
            ");
            $update->execute([
                'refund_tx_hash' => $hash,
                'id' => (string) $locked['id'],
            ]);

            $this->recordTransaction([
                'user_phone' => $senderPhone,
                'direction' => 'in',
                'amount' => (string) ($locked['amount'] ?? ''),
                'currency' => strtoupper((string) ($locked['currency'] ?? '')),
                'status' => 'confirmed',
                'aptos_address' => $senderAddress,
                'counterparty' => self::escrowAddressForChain($chain),
                'tx_hash' => $hash,
                'explorer_url' => $explorerUrl,
            ]);

            $this->whatsapp->sendMessage(
                $senderPhone,
                "↩️ *Voucher refunded*\n\n" .
                "Your " . $this->chainLabel($chain) . " voucher for *" . (string) ($locked['amount'] ?? '') . ' ' . strtoupper((string) ($locked['currency'] ?? '')) . "* " .
                'to *' . (string) ($locked['recipient_phone'] ?? '') . "* was not claimed within 48 hours, so the funds have been returned to your wallet."
            );

            $refunded++;
        }

        return [
            'success' => true,
            'scanned' => count($rows),
            'refunded' => $refunded,
            'failed' => $failed,
        ];
    }

    /**
     * @param array<string, mixed> $sender
     * @param array<string, mixed> $pending
     * @return array{success: bool, voucher_id?: string, tx_hash?: string, explorer_url?: string, error?: string}
     */
    private function persistEscrowedVoucher(
        array $sender,
        array $pending,
        string $chain,
        string $creatorAddress,
        string $escrow,
        string $hash,
        string $explorerUrl
    ): array {
        $meta = $this->decodeMeta($pending);
        $token = bin2hex(random_bytes(32));
        $voucherId = bin2hex(random_bytes(16));
        $expiresAt = date('Y-m-d H:i:s', time() + (48 * 3600));
        $currency = strtoupper((string) ($pending['currency'] ?? ''));
        $amount = (string) ($pending['amount'] ?? '');
        $createdBy = (string) ($pending['user_phone'] ?? '');
        $recipientPhone = trim((string) ($meta['recipient_phone'] ?? ''));

        $stmt = $this->db->prepare("
            INSERT INTO vouchers
                (id, token, created_by, creator_address, amount, currency, chain, recipient_phone,
                 funding_pending_id, escrow_address, status, escrow_funding_tx_hash,
                 funded_at, expires_at, created_at)
            VALUES
                (:id, :token, :created_by, :creator_address, :amount, :currency, :chain, :recipient_phone,
                 :funding_pending_id, :escrow_address, 'escrowed', :escrow_funding_tx_hash,
                 NOW(), :expires_at, NOW())
        ");
        $stmt->execute([
            'id' => $voucherId,
            'token' => $token,
            'created_by' => $createdBy,
            'creator_address' => $creatorAddress,
            'amount' => $amount,
            'currency' => $currency,
            'chain' => $chain,
            'recipient_phone' => $recipientPhone,
            'funding_pending_id' => (string) ($pending['id'] ?? ''),
            'escrow_address' => $escrow,
            'escrow_funding_tx_hash' => $hash,
            'expires_at' => $expiresAt,
        ]);

        $this->recordTransaction([
            'user_phone' => $createdBy,
            'direction' => 'out',
            'amount' => $amount,
            'currency' => $currency,
            'status' => 'confirmed',
            'aptos_address' => $creatorAddress,
            'counterparty' => $escrow,
            'tx_hash' => $hash,
            'explorer_url' => $explorerUrl,
        ]);

        $voucherUrl = $this->buildVoucherUrl($token, $recipientPhone);
        $this->whatsapp->sendMessage(
            $createdBy,
            "🎟️ *Voucher funded and locked in escrow* (" . $this->chainLabel($chain) . ")\n\n" .
            "Recipient: *{$recipientPhone}*\n" .
            "Amount: *{$amount} {$currency}*\n\n" .
            "👇 *Forward this link to them:*\n{$voucherUrl}\n\n" .
            "If it is not claimed within *48 hours*, Sendra will return it to your wallet automatically."
        );

        return [
            'success' => true,
            'voucher_id' => $voucherId,
            'tx_hash' => $hash,
            'explorer_url' => $explorerUrl,
        ];
    }

    /**
     * @param array<string, mixed> $voucher
     * @param array<string, mixed> $recipientUser
     * @return array{success: bool, tx_hash?: string, explorer_url?: string, error?: string}
     */
    private function releaseLockedVoucher(array $voucher, array $recipientUser): array
    {
        $chain = self::normalizeChain((string) ($voucher['chain'] ?? 'aptos'));
        if (!self::isEscrowConfiguredForChain($chain)) {
            return ['success' => false, 'error' => 'Escrow not configured for ' . $chain . '.'];
        }

        $senderPhone = trim((string) ($voucher['created_by'] ?? ''));
        $sender = $senderPhone !== '' ? $this->userModel->findByPhone($senderPhone) : false;
        $senderAddress = is_array($sender) ? $this->activeSenderAddress($sender, $chain) : '';
        $recipientAddress = $this->activeSenderAddress($recipientUser, $chain);
        if ($recipientAddress === '') {
            return ['success' => false, 'error' => 'Recipient wallet address missing.'];
        }

        $transfer = $this->executeTransfer(
            $chain,
            self::escrowAddressForChain($chain),
            self::escrowKeyForChain($chain),
            $recipientAddress,
            (string) ($voucher['amount'] ?? ''),
            (string) ($voucher['currency'] ?? '')
        );
        if (empty($transfer['success'])) {
            return ['success' => false, 'error' => (string) ($transfer['error'] ?? 'Voucher payout failed.')];
        }

        $hash = (string) ($transfer['tx_hash'] ?? '');
        $explorerUrl = $this->explorerUrl($chain, $transfer, $hash);
        $update = $this->db->prepare("
            UPDATE vouchers
            SET status = 'claimed',
                claimed_by = :claimed_by,
                claimed_at = NOW(),
                recipient_address = :recipient_address,
                claim_tx_hash = :claim_tx_hash,
                tx_hash = :tx_hash
            WHERE id = :id
        ");
        $update->execute([
            'claimed_by' => (string) ($recipientUser['phone_number'] ?? ''),
            'recipient_address' => $recipientAddress,
            'claim_tx_hash' => $hash,
            'tx_hash' => $hash,
            'id' => (string) ($voucher['id'] ?? ''),
        ]);

        $this->recordTransaction([
            'user_phone' => (string) ($recipientUser['phone_number'] ?? ''),
            'direction' => 'in',
            'amount' => (string) ($voucher['amount'] ?? ''),
            'currency' => strtoupper((string) ($voucher['currency'] ?? '')),
            'status' => 'confirmed',
            'aptos_address' => $recipientAddress,
            'counterparty' => $senderAddress !== '' ? $senderAddress : self::escrowAddressForChain($chain),
            'tx_hash' => $hash,
            'explorer_url' => $explorerUrl,
        ]);

        $senderName = trim((string) ($sender['username'] ?? $senderPhone));
        $recipientName = trim((string) ($recipientUser['username'] ?? $recipientUser['phone_number'] ?? ''));
        if ($senderPhone !== '') {
            $this->whatsapp->sendMessage(
                $senderPhone,
                "✅ *Voucher claimed!*\n\n" .
                "*{$recipientName}* received your *" . (string) ($voucher['amount'] ?? '') . ' ' . strtoupper((string) ($voucher['currency'] ?? '')) . "* voucher (" . $this->chainLabel($chain) . ")."
            );
        }

        $this->whatsapp->sendMessage(
            (string) ($recipientUser['phone_number'] ?? ''),
            "🎉 *You received a voucher!*\n\n" .
            "*{$senderName}* sent you *" . (string) ($voucher['amount'] ?? '') . ' ' . strtoupper((string) ($voucher['currency'] ?? '')) . "* " .
            "on " . $this->chainLabel($chain) . " and it has been credited to your wallet.\n\n" .
            "💰 Type *balance* to check your wallet.\n" .
            "📋 Type *history* to see your transactions."
        );

        return ['success' => true, 'tx_hash' => $hash, 'explorer_url' => $explorerUrl];
    }

    /**
     * @param array<string, mixed> $user
     * @return array{success: bool, user?: array<string, mixed>, error?: string}
     */
    private function ensureRecipientChainWallet(array $user, string $chain): array
    {
        $phone = trim((string) ($user['phone_number'] ?? ''));
        if ($phone === '') {
            return ['success' => false, 'error' => 'Recipient phone missing.'];
        }

        if ($this->activeSenderAddress($user, $chain) !== '') {
            return ['success' => true, 'user' => $user];
        }

        // Passkey-first recipients must finish passkey setup before claim; do not
        // auto-provision a custodial wallet that would pull funds off the passkey path.
        if ($this->prefersPasskeyWithoutCredential($user, $chain)) {
            return [
                'success' => false,
                'error' => 'Recipient ' . $this->chainLabel($chain) . ' passkey wallet not set up yet.',
            ];
        }

        if ($chain === 'stellar') {
            $out = (new StellarWalletService($this->userModel, $this->stellarClient))->provision($phone, $user);
            if (empty($out['success'])) {
                return ['success' => false, 'error' => (string) ($out['error'] ?? 'Could not create Stellar wallet.')];
            }
        } elseif ($chain === 'arc') {
            $out = (new ArcWalletService($this->userModel, $this->arcClient))->provision($phone, $user);
            if (empty($out['success'])) {
                return ['success' => false, 'error' => (string) ($out['error'] ?? 'Could not create Arc wallet.')];
            }
        } else {
            return ['success' => false, 'error' => 'Recipient Aptos wallet missing.'];
        }

        $fresh = $this->userModel->findByPhone($phone);

        return is_array($fresh)
            ? ['success' => true, 'user' => $fresh]
            : ['success' => false, 'error' => 'Recipient account missing after wallet create.'];
    }

    /**
     * @param array<string, mixed> $user
     */
    private function shouldUsePasskey(array $user, string $chain): bool
    {
        return match ($chain) {
            'stellar' => StellarPasskeyUrls::shouldUsePasskeyForStellar($user),
            'arc' => ArcPasskeyUrls::shouldUsePasskeyForArc($user),
            default => AptosPasskeyUrls::shouldUsePasskeyForAptos($user),
        };
    }

    /**
     * Preferred passkey but credential / address not registered yet.
     *
     * @param array<string, mixed> $user
     */
    private function prefersPasskeyWithoutCredential(array $user, string $chain): bool
    {
        return match ($chain) {
            'stellar' => strtolower(trim((string) ($user['preferred_stellar_wallet'] ?? 'custodial'))) === 'passkey'
                && StellarAddress::passkeyFromUser($user) === null,
            'arc' => strtolower(trim((string) ($user['preferred_arc_wallet'] ?? 'custodial'))) === 'passkey'
                && ArcAddress::passkeyFromUser($user) === null,
            default => strtolower(trim((string) ($user['preferred_aptos_wallet'] ?? 'custodial'))) === 'passkey'
                && AptosAddress::passkeyFromUser($user) === null,
        };
    }

    /**
     * @param array<string, mixed> $user
     * @return array{address: string, key: string}|null
     */
    private function custodialSenderCreds(array $user, string $chain): ?array
    {
        return match ($chain) {
            'stellar' => ($addr = (string) (StellarAddress::fromUser($user) ?? '')) !== ''
                && ($key = (string) ($user['encrypted_stellar_private_key'] ?? '')) !== ''
                ? ['address' => $addr, 'key' => $key]
                : null,
            'arc' => ($addr = (string) (ArcAddress::fromUser($user) ?? '')) !== ''
                && ($key = (string) ($user['encrypted_arc_private_key'] ?? '')) !== ''
                ? ['address' => $addr, 'key' => $key]
                : null,
            default => ($addr = (string) (AptosAddress::fromUser($user) ?? '')) !== ''
                && ($key = (string) ($user['encrypted_private_key'] ?? '')) !== ''
                ? ['address' => $addr, 'key' => $key]
                : null,
        };
    }

    /**
     * @param array<string, mixed> $user
     */
    private function activeSenderAddress(array $user, string $chain): string
    {
        return match ($chain) {
            'stellar' => (string) (StellarAddress::activeFromUser($user) ?? ''),
            'arc' => (string) (ArcAddress::activeFromUser($user) ?? ''),
            default => (string) (AptosAddress::activeFromUser($user) ?? ''),
        };
    }

    private function chainLabel(string $chain): string
    {
        return match ($chain) {
            'stellar' => 'Stellar',
            'arc' => 'Arc',
            default => 'Aptos',
        };
    }

    /**
     * @param array<string, mixed> $result
     */
    private function explorerUrl(string $chain, array $result, string $hash): string
    {
        $fromResult = (string) ($result['explorer_url'] ?? '');
        if ($fromResult !== '') {
            return $fromResult;
        }
        if ($hash === '') {
            return '';
        }

        return match ($chain) {
            'stellar' => 'https://stellar.expert/explorer/public/tx/' . $hash,
            'arc' => 'https://explorer.arc.io/tx/' . $hash,
            default => $this->aptosClient->explorerUrlForTransaction($result, $hash),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeMeta(array $pending): array
    {
        $meta = json_decode((string) ($pending['human_description'] ?? ''), true);

        return is_array($meta) ? $meta : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findCandidatesByPhone(string $phone): array
    {
        $stmt = $this->db->prepare("
            SELECT *
            FROM vouchers
            WHERE recipient_phone = ?
              AND status = 'escrowed'
              AND expires_at > NOW()
            ORDER BY created_at ASC
        ");
        $stmt->execute([$phone]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findCandidateByToken(string $token): array
    {
        $stmt = $this->db->prepare("
            SELECT *
            FROM vouchers
            WHERE token = ?
              AND status = 'escrowed'
              AND expires_at > NOW()
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? [$row] : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lockVoucher(string $voucherId, string $expectedStatus, string $nextStatus): ?array
    {
        try {
            $this->db->beginTransaction();
            $stmt = $this->db->prepare('SELECT * FROM vouchers WHERE id = ? FOR UPDATE');
            $stmt->execute([$voucherId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row) || (string) ($row['status'] ?? '') !== $expectedStatus) {
                $this->db->rollBack();

                return null;
            }

            $u = $this->db->prepare('UPDATE vouchers SET status = ? WHERE id = ?');
            $u->execute([$nextStatus, $voucherId]);
            $this->db->commit();

            $row['status'] = $nextStatus;

            return $row;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log('SendraVoucherService::lockVoucher: ' . $e->getMessage());

            return null;
        }
    }

    private function restoreVoucherStatus(string $voucherId, string $status): void
    {
        $stmt = $this->db->prepare('UPDATE vouchers SET status = ? WHERE id = ?');
        $stmt->execute([$status, $voucherId]);
    }

    /**
     * @return array<string, mixed>
     */
    private function executeTransfer(
        string $chain,
        string $senderAddress,
        string $encryptedPrivateKey,
        string $recipientAddress,
        string $amount,
        string $currency
    ): array {
        if ($senderAddress === '' || $encryptedPrivateKey === '' || $recipientAddress === '' || $amount === '' || $currency === '') {
            return ['success' => false, 'error' => 'Transfer payload is incomplete.'];
        }

        $currency = strtoupper($currency);
        $chain = self::normalizeChain($chain);

        if ($chain === 'stellar') {
            return $this->stellarClient->executeGasless([
                'sender_address' => $senderAddress,
                'encrypted_stellar_private_key' => $encryptedPrivateKey,
                'recipient' => $recipientAddress,
                'amount' => $amount,
                'currency' => $currency,
            ], 120);
        }

        if ($chain === 'arc') {
            return $this->arcClient->execute([
                'sender_address' => $senderAddress,
                'encrypted_arc_private_key' => $encryptedPrivateKey,
                'recipient' => $recipientAddress,
                'amount' => $amount,
                'currency' => 'USDC',
            ], 120);
        }

        return $this->aptosClient->executeGasless([
            'sender_address' => $senderAddress,
            'encrypted_private_key' => $encryptedPrivateKey,
            'recipient' => $recipientAddress,
            'amount' => $amount,
            'currency' => $currency,
        ], 150);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function recordTransaction(array $data): void
    {
        try {
            $stmt = $this->db->prepare("
                INSERT INTO transaction_history
                    (id, user_phone, direction, amount, currency, status,
                     aptos_address, counterparty, tx_hash, explorer_url, created_at)
                VALUES
                    (:id, :user_phone, :direction, :amount, :currency, :status,
                     :aptos_address, :counterparty, :tx_hash, :explorer_url, NOW())
                ON DUPLICATE KEY UPDATE id = id
            ");
            $stmt->execute(array_merge(['id' => bin2hex(random_bytes(16))], $data));
        } catch (\PDOException $e) {
            error_log('SendraVoucherService::recordTransaction: ' . $e->getMessage());
        }
    }

    private function buildVoucherUrl(string $token, string $recipientPhone): string
    {
        $message = sprintf(
            'Hi Sendra, I want to claim my voucher for %s.',
            $recipientPhone
        );

        return PinConfirmTokenService::whatsappChatUrl() . '?text=' . rawurlencode($message);
    }
}
