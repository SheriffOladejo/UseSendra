<?php

declare(strict_types=1);

namespace AptosV2\Services\Onboarding;

use App\Controllers\AuthController;
use App\Models\User;
use App\Services\SendraVoucherService;
use App\Services\WhatsAppService;
use AptosV2\Support\AptosServiceClient;
use AptosV2\Support\PasskeyPreference;
use AptosV2\Support\PinPromptService;
use AptosV2\Support\UnifiedPasskeyUrls;

/**
 * Sendra-native account creation (ported from legacy MessageController).
 * New Sendra users are passkey-first (opted in) and create wallets via unified setup.
 */
final class OnboardingService
{
    public function __construct(
        private \PDO $db,
        private AuthController $auth,
        private User $userModel,
        private WhatsAppService $whatsapp,
        private PinPromptService $pinPrompts,
    ) {
    }

    /**
     * @return array{success: bool, reason?: string, account_type?: string}
     */
    public function createAccount(string $phone, string $username, bool $isLogistics = false): array
    {
        if ($this->userModel->exists($phone)) {
            $this->whatsapp->sendMessage(
                $phone,
                "✅ You already have a Sendra account!\nType *menu* to see what you can do."
            );

            return ['success' => false, 'reason' => 'already_exists'];
        }

        $this->whatsapp->sendMessage(
            $phone,
            $isLogistics ? '⏳ Setting up your logistics account...' : '⏳ Setting up your Sendra account...'
        );

        if ($isLogistics) {
            return $this->createLogisticsAccount($phone, $username);
        }

        return $this->createPasskeyFirstAccount($phone, $username);
    }

    /**
     * @return array{success: bool, reason?: string, account_type?: string}
     */
    private function createPasskeyFirstAccount(string $phone, string $username): array
    {
        // Account row first; wallets come from unified passkey setup (no custodial keys).
        $result = $this->auth->signup(
            $phone,
            $username,
            '',
            null,
            'sendra',
            false,
            false
        );

        if (empty($result['success'])) {
            error_log('aptos-v2 onboarding: DB signup failed for ' . $phone . ': ' . ($result['message'] ?? ''));
            $this->whatsapp->sendMessage($phone, '❌ Could not save your account. Please try again.');

            return ['success' => false, 'reason' => 'db_signup_failed'];
        }

        PasskeyPreference::optIn($this->userModel, $phone);
        $this->userModel->update($phone, ['awaiting_pin_setup' => 0]);

        $this->whatsapp->sendMessage(
            $phone,
            "🎉 *Welcome to Sendra, {$username}!*\n\n" .
            "Your account is ready. Next, create your *passkey wallets* for Aptos, Stellar & Arc — " .
            "one Face ID / fingerprint, and Sendra never holds that private key.\n\n" .
            "Type *opt out passkey* later if you prefer custodial PIN wallets."
        );
        usleep(250000);

        $freshUser = $this->userModel->findByPhone($phone);
        UnifiedPasskeyUrls::promptSetup(
            $this->whatsapp,
            $phone,
            is_array($freshUser) ? $freshUser : []
        );

        // Keep escrowed vouchers in escrow until unified passkey setup finishes
        // (claim runs from unified-passkey-setup.php after wallets are saved).
        $pendingVouchers = $this->pendingEscrowVoucherCount($phone);
        if ($pendingVouchers > 0) {
            $plural = $pendingVouchers === 1 ? '' : 's';
            $this->whatsapp->sendMessage(
                $phone,
                "🎟️ We found *{$pendingVouchers}* escrowed voucher{$plural} for your phone number. " .
                "They stay in escrow until you finish passkey setup — then we release them to your passkey wallet."
            );
        }

        return ['success' => true, 'account_type' => 'sendra', 'wallet_mode' => 'passkey'];
    }

    /**
     * Logistics keeps the custodial Aptos path.
     *
     * @return array{success: bool, reason?: string, account_type?: string}
     */
    private function createLogisticsAccount(string $phone, string $username): array
    {
        $response = $this->callAptosServiceCreate($phone);
        if ($response === null || empty($response['success'])) {
            error_log('aptos-v2 onboarding: account creation failed for ' . $phone . ': ' . json_encode($response));
            $this->whatsapp->sendMessage($phone, '❌ Something went wrong creating your account. Please try again.');

            return ['success' => false, 'reason' => 'aptos_service_failed'];
        }

        $result = $this->auth->signup(
            $phone,
            $username,
            (string) $response['aptos_address'],
            (string) $response['encrypted_private_key'],
            'sendra',
            true,
            false
        );

        if (empty($result['success'])) {
            error_log('aptos-v2 onboarding: DB signup failed for ' . $phone . ': ' . ($result['message'] ?? ''));
            $this->whatsapp->sendMessage($phone, '❌ Could not save your account. Please try again.');

            return ['success' => false, 'reason' => 'db_signup_failed'];
        }

        $this->whatsapp->sendMessage(
            $phone,
            "🚚 Your logistics account has been created!\n\n" .
            'You can now get delivery orders through our platform.'
        );

        return ['success' => true, 'account_type' => 'logistics'];
    }

    public function pendingEscrowVoucherCount(string $phone): int
    {
        return $this->voucherService()->pendingEscrowVoucherCount($phone);
    }

    /**
     * Users mid-onboarding from the old backup-key step — move them to PIN setup.
     *
     * @param array<string, mixed> $user
     */
    public function skipLegacyKeyConfirmToPinSetup(string $phone, array $user): void
    {
        $wamid = $user['key_message_wamid'] ?? null;
        if (is_string($wamid) && $wamid !== '') {
            $deleted = $this->whatsapp->deleteMessage($wamid);
            error_log("aptos-v2 legacy key message delete for {$phone} (wamid={$wamid}): " . ($deleted ? 'success' : 'failed'));
        }

        $this->userModel->update($phone, [
            'awaiting_key_confirm' => 0,
            'key_message_wamid' => null,
            'awaiting_pin_setup' => 1,
        ]);
        $this->pinPrompts->sendSetupPrompt($phone);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function callAptosServiceCreate(string $phone): ?array
    {
        $ch = curl_init('http://127.0.0.1:3001/accounts/create');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['phone_number' => $phone]),
            CURLOPT_HTTPHEADER => $this->aptosServiceAuthHeaders(),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);

        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return list<string>
     */
    private function aptosServiceAuthHeaders(): array
    {
        $secret = trim((string) ($_ENV['INTERNAL_API_SECRET'] ?? getenv('INTERNAL_API_SECRET') ?: ''));

        return [
            'Content-Type: application/json',
            'X-Internal-Secret: ' . $secret,
        ];
    }

    private function voucherService(): SendraVoucherService
    {
        return new SendraVoucherService(
            $this->db,
            $this->whatsapp,
            $this->userModel,
            new AptosServiceClient(),
        );
    }
}
