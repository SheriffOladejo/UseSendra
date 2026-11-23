<?php

declare(strict_types=1);

namespace AptosV2\Support;

use App\Models\User;
use App\Services\WhatsAppService;
use AptosV2\Persistence\PendingTransactionRepository;

/**
 * Forced migration from custodial PIN wallets to self-custodial passkeys.
 *
 * Custodial encrypted keys are never deleted.
 */
final class CustodialMigration
{
    public const STATUS_NONE = 'none';
    public const STATUS_PROMPTED = 'prompted';
    public const STATUS_PASSKEYS_CREATED = 'passkeys_created';
    public const STATUS_SWEEP_PENDING = 'sweep_pending';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    public const TX_TYPE = 'wallet_migration_sweep';

    /**
     * @param array<string, mixed> $user
     */
    public static function status(array $user): string
    {
        $status = strtolower(trim((string) ($user['passkey_migration_status'] ?? self::STATUS_NONE)));

        return $status !== '' ? $status : self::STATUS_NONE;
    }

    /**
     * True when a legacy custodial user must finish migration before spend.
     *
     * @param array<string, mixed> $user
     */
    public static function needsMigration(array $user): bool
    {
        $status = self::status($user);
        if (in_array($status, [self::STATUS_COMPLETED, self::STATUS_SKIPPED], true)) {
            return false;
        }

        if (!self::hasCustodialKeys($user)) {
            return false;
        }

        // Already fully on passkey preference with credentials — treat as done.
        if (self::alreadyOnPasskey($user)) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function hasCustodialKeys(array $user): bool
    {
        return (!empty($user['encrypted_private_key']) && AptosAddress::fromUser($user) !== null)
            || (!empty($user['encrypted_stellar_private_key']) && StellarAddress::fromUser($user) !== null)
            || (!empty($user['encrypted_arc_private_key']) && ArcAddress::fromUser($user) !== null);
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function alreadyOnPasskey(array $user): bool
    {
        return PasskeyPreference::prefersPasskey($user, PasskeyPreference::CHAIN_APTOS)
            && PasskeyPreference::prefersPasskey($user, PasskeyPreference::CHAIN_STELLAR)
            && PasskeyPreference::prefersPasskey($user, PasskeyPreference::CHAIN_ARC)
            && UnifiedPasskeyUrls::userHasAllPasskeys($user);
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function hasPasskeysReady(array $user): bool
    {
        return UnifiedPasskeyUrls::userHasAllPasskeys($user)
            || in_array(self::status($user), [self::STATUS_PASSKEYS_CREATED, self::STATUS_SWEEP_PENDING, self::STATUS_FAILED], true);
    }

    /**
     * Intercept send/sell/swap/voucher PIN queue sites.
     * Returns true when the original transaction should stop.
     *
     * @param array<string, mixed> $user
     */
    public static function interceptIfNeeded(
        WhatsAppService $whatsapp,
        User $userModel,
        PendingTransactionRepository $pendingTx,
        string $phone,
        array $user
    ): bool {
        if (!self::needsMigration($user)) {
            return false;
        }

        if (self::hasPasskeysReady($user) && UnifiedPasskeyUrls::userHasAllPasskeys($user)) {
            self::promptEnterPin($whatsapp, $userModel, $pendingTx, $phone, $user);

            return true;
        }

        self::promptMigrate($whatsapp, $userModel, $phone, $user);

        return true;
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function promptMigrate(
        WhatsAppService $whatsapp,
        User $userModel,
        string $phone,
        array $user
    ): void {
        $url = UnifiedPasskeyMigrateUrls::buildSetupUrl($phone);
        $whatsapp->sendCTAUrlButton(
            $phone,
            "🔐 *Upgrade to a self-custodial wallet*\n\n" .
            "Sendra will no longer hold your private key. You'll use Face ID / fingerprint instead of PIN.\n\n" .
            "Tap *Migrate* to set up your new wallets. We'll move your funds after you confirm with your PIN.\n\n" .
            'Finish this before your next send or cash-out.',
            'Migrate',
            $url
        );

        if (self::status($user) === self::STATUS_NONE) {
            $userModel->update($phone, [
                'passkey_migration_status' => self::STATUS_PROMPTED,
                'passkey_migration_started_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }

    /**
     * After passkeys are saved (migration mode): queue sweep pending + Enter PIN CTA.
     *
     * @param array<string, mixed> $user Fresh user row with passkey addresses
     */
    public static function promptEnterPin(
        WhatsAppService $whatsapp,
        User $userModel,
        PendingTransactionRepository $pendingTx,
        string $phone,
        array $user
    ): void {
        if (!UnifiedPasskeyUrls::userHasAllPasskeys($user)) {
            self::promptMigrate($whatsapp, $userModel, $phone, $user);

            return;
        }

        $expiresAt = time() + 15 * 60;
        $pendingId = '';
        $existingPendingId = trim((string) ($user['pending_tx_id'] ?? ''));
        if ($existingPendingId !== '') {
            $existing = $pendingTx->findById($existingPendingId);
            $isActiveMigration = is_array($existing)
                && (string) ($existing['tx_type'] ?? '') === self::TX_TYPE
                && (string) ($existing['status'] ?? '') === 'pending'
                && strtotime((string) ($existing['expires_at'] ?? '')) > time();
            if ($isActiveMigration) {
                $pendingId = $existingPendingId;
                $expiresAt = (int) strtotime((string) $existing['expires_at']);
            } elseif (is_array($existing) && (string) ($existing['tx_type'] ?? '') === self::TX_TYPE) {
                $pendingTx->updateStatus($existingPendingId, 'cancelled');
                $userModel->clearPendingTransaction($phone);
            } else {
                // Non-migration pending: clear so migration can proceed.
                $userModel->clearPendingTransaction($phone);
            }
        }

        if ($pendingId === '') {
            $pendingId = $pendingTx->create([
                'user_phone' => $phone,
                'tx_type' => self::TX_TYPE,
                'amount' => '0',
                'currency' => 'MULTI',
                'recipient_address' => 'self',
                'human_description' => json_encode([
                    'kind' => self::TX_TYPE,
                    'aptos_v2' => true,
                    'origin_whatsapp_phone_id' => $whatsapp->getPhoneNumberId(),
                    'summary' => 'Move custodial balances to self-custodial passkey wallets',
                    'aptos_passkey_address' => AptosAddress::passkeyFromUser($user),
                    'arc_passkey_address' => ArcAddress::passkeyFromUser($user),
                    'stellar_passkey_address' => StellarAddress::passkeyFromUser($user),
                ], JSON_UNESCAPED_UNICODE),
                'expires_at' => date('Y-m-d H:i:s', $expiresAt),
            ]);
            $userModel->setPendingTransaction($phone, $pendingId);
        }

        $userModel->update($phone, [
            'passkey_migration_status' => self::STATUS_SWEEP_PENDING,
        ]);

        $url = V2PinConfirmUrls::buildConfirmUrl($pendingId, $phone, $expiresAt);
        $whatsapp->sendCTAUrlButton(
            $phone,
            "✅ *Passkey wallets are ready*\n\n" .
            "Next: enter your PIN so we can move your balance to the new wallets.\n\n" .
            "Your old private keys stay on file — we only move funds.\n\n" .
            'Tap *Enter PIN* to complete migration.',
            'Enter PIN',
            $url
        );
    }

    /**
     * Mark passkeys saved for migration without flipping preferred_* yet.
     */
    public static function markPasskeysCreated(User $userModel, string $phone): void
    {
        $userModel->update($phone, [
            'passkey_migration_status' => self::STATUS_PASSKEYS_CREATED,
            'passkey_migration_started_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public static function markCompleted(User $userModel, string $phone): void
    {
        $userModel->update($phone, [
            'passkey_migration_status' => self::STATUS_COMPLETED,
            'passkey_migration_completed_at' => date('Y-m-d H:i:s'),
            'preferred_aptos_wallet' => 'passkey',
            'preferred_stellar_wallet' => 'passkey',
            'preferred_arc_wallet' => 'passkey',
        ]);
    }

    public static function markFailed(User $userModel, string $phone): void
    {
        $userModel->update($phone, [
            'passkey_migration_status' => self::STATUS_FAILED,
        ]);
    }
}
