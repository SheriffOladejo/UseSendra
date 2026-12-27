<?php

namespace App\Services;

/**
 * Signed, time-limited tokens for secure web PIN confirmation links.
 */
final class PinConfirmTokenService
{
    private const VERSION = 1;

    public const MODE_CONFIRM = 'confirm';
    public const MODE_SETUP = 'setup';
    public const MODE_CHANGE = 'change';
    /** Arc Circle Modular Wallet passkey registration page. */
    public const MODE_ARC_PASSKEY = 'arc_passkey';
    /** Confirm Arc send/offramp by signing a UserOp with the passkey. */
    public const MODE_ARC_PASSKEY_CONFIRM = 'arc_passkey_confirm';
    /** Stellar OpenZeppelin Smart Account passkey registration page. */
    public const MODE_STELLAR_PASSKEY = 'stellar_passkey';
    /** Confirm Stellar send/offramp by signing with the passkey. */
    public const MODE_STELLAR_PASSKEY_CONFIRM = 'stellar_passkey_confirm';
    /** View an already-settled Stellar x402 unlock. Cannot sign or pay. */
    public const MODE_STELLAR_X402_UNLOCK = 'stellar_x402_unlock';
    /** Aptos native WebAuthn (AIP-66) passkey registration page. */
    public const MODE_APTOS_PASSKEY = 'aptos_passkey';
    /** Confirm Aptos send/offramp by signing with the passkey. */
    public const MODE_APTOS_PASSKEY_CONFIRM = 'aptos_passkey_confirm';
    /** Unified Arc-as-root passkey setup (one Face ID → Arc + Aptos + Stellar). */
    public const MODE_UNIFIED_PASSKEY = 'unified_passkey';
    /**
     * Forced custodial→passkey migration setup.
     * Same registration UX as unified_passkey, but preferences flip only after fund sweep.
     */
    public const MODE_UNIFIED_PASSKEY_MIGRATE = 'unified_passkey_migrate';
    /** Owner agents dashboard (WhatsApp-issued signed link). */
    public const MODE_AGENT_DASHBOARD = 'agent_dashboard';
    /** One-time agent API key reveal after passkey. */
    public const MODE_AGENT_KEY_REVEAL = 'agent_key_reveal';
    /** Passkey-gated agent owner action (enable autonomous). */
    public const MODE_AGENT_PASSKEY_ACTION = 'agent_passkey_action';

    public static function secret(): string
    {
        $dedicated = trim((string) ($_ENV['PIN_CONFIRM_SECRET'] ?? getenv('PIN_CONFIRM_SECRET') ?: ''));
        if ($dedicated !== '') {
            return $dedicated;
        }

        return WebhookAuthService::internalApiSecret();
    }

    /**
     * @return string URL-safe token
     */
    public static function issueConfirm(string $pendingId, string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_CONFIRM, $phone, $expiresAt, $pendingId);
    }

    public static function issueSetup(string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_SETUP, $phone, $expiresAt);
    }

    public static function issueChange(string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_CHANGE, $phone, $expiresAt);
    }

    public static function issueArcPasskey(string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_ARC_PASSKEY, $phone, $expiresAt);
    }

    public static function issueArcPasskeyConfirm(string $pendingId, string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_ARC_PASSKEY_CONFIRM, $phone, $expiresAt, $pendingId);
    }

    public static function issueStellarPasskey(string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_STELLAR_PASSKEY, $phone, $expiresAt);
    }

    public static function issueStellarPasskeyConfirm(string $pendingId, string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_STELLAR_PASSKEY_CONFIRM, $phone, $expiresAt, $pendingId);
    }

    public static function issueStellarX402Unlock(string $pendingId, string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_STELLAR_X402_UNLOCK, $phone, $expiresAt, $pendingId);
    }

    public static function issueAptosPasskey(string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_APTOS_PASSKEY, $phone, $expiresAt);
    }

    public static function issueAptosPasskeyConfirm(string $pendingId, string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_APTOS_PASSKEY_CONFIRM, $phone, $expiresAt, $pendingId);
    }

    public static function issueUnifiedPasskey(string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_UNIFIED_PASSKEY, $phone, $expiresAt);
    }

    public static function issueUnifiedPasskeyMigrate(string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_UNIFIED_PASSKEY_MIGRATE, $phone, $expiresAt);
    }

    public static function issueAgentDashboard(string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_AGENT_DASHBOARD, $phone, $expiresAt);
    }

    public static function issueAgentKeyReveal(string $revealId, string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_AGENT_KEY_REVEAL, $phone, $expiresAt, $revealId);
    }

    public static function issueAgentPasskeyAction(string $actionId, string $phone, int $expiresAt): string
    {
        return self::issue(self::MODE_AGENT_PASSKEY_ACTION, $phone, $expiresAt, $actionId);
    }

    /**
     * @return string URL-safe token
     */
    private static function issue(string $mode, string $phone, int $expiresAt, ?string $pendingId = null): string
    {
        $payload = [
            'v' => self::VERSION,
            'mode' => $mode,
            'phone' => $phone,
            'exp' => $expiresAt,
        ];
        $needsPending = in_array($mode, [
            self::MODE_CONFIRM,
            self::MODE_ARC_PASSKEY_CONFIRM,
            self::MODE_STELLAR_PASSKEY_CONFIRM,
            self::MODE_STELLAR_X402_UNLOCK,
            self::MODE_APTOS_PASSKEY_CONFIRM,
            self::MODE_AGENT_KEY_REVEAL,
            self::MODE_AGENT_PASSKEY_ACTION,
        ], true);
        if ($needsPending && $pendingId !== null && $pendingId !== '') {
            $payload['pid'] = $pendingId;
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('Failed to encode PIN confirm token');
        }

        $body = self::base64UrlEncode($json);
        $sig = hash_hmac('sha256', $body, self::secret());

        return $body . '.' . $sig;
    }

    /**
     * @return ?array{mode: string, pending_id?: string, phone: string, exp: int}
     */
    public static function verify(string $token, bool $allowExpired = false): ?array
    {
        $token = trim($token);
        if ($token === '' || !str_contains($token, '.')) {
            return null;
        }

        [$body, $sig] = explode('.', $token, 2);
        if ($body === '' || $sig === '') {
            return null;
        }

        $secret = self::secret();
        if ($secret === '') {
            return null;
        }

        $expected = hash_hmac('sha256', $body, $secret);
        if (!hash_equals($expected, $sig)) {
            return null;
        }

        $json = self::base64UrlDecode($body);
        if ($json === null) {
            return null;
        }

        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }

        if ((int) ($data['v'] ?? 0) !== self::VERSION) {
            return null;
        }

        $mode = trim((string) ($data['mode'] ?? self::MODE_CONFIRM));
        if ($mode === '') {
            $mode = self::MODE_CONFIRM;
        }
        $pendingId = trim((string) ($data['pid'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));
        $exp = (int) ($data['exp'] ?? 0);

        if ($phone === '' || $exp <= 0) {
            return null;
        }

        if (in_array($mode, [
            self::MODE_CONFIRM,
            self::MODE_ARC_PASSKEY_CONFIRM,
            self::MODE_STELLAR_PASSKEY_CONFIRM,
            self::MODE_STELLAR_X402_UNLOCK,
            self::MODE_APTOS_PASSKEY_CONFIRM,
            self::MODE_AGENT_KEY_REVEAL,
            self::MODE_AGENT_PASSKEY_ACTION,
        ], true) && $pendingId === '') {
            return null;
        }

        if (!in_array($mode, [
            self::MODE_CONFIRM,
            self::MODE_SETUP,
            self::MODE_CHANGE,
            self::MODE_ARC_PASSKEY,
            self::MODE_ARC_PASSKEY_CONFIRM,
            self::MODE_STELLAR_PASSKEY,
            self::MODE_STELLAR_PASSKEY_CONFIRM,
            self::MODE_STELLAR_X402_UNLOCK,
            self::MODE_APTOS_PASSKEY,
            self::MODE_APTOS_PASSKEY_CONFIRM,
            self::MODE_UNIFIED_PASSKEY,
            self::MODE_UNIFIED_PASSKEY_MIGRATE,
            self::MODE_AGENT_DASHBOARD,
            self::MODE_AGENT_KEY_REVEAL,
            self::MODE_AGENT_PASSKEY_ACTION,
        ], true)) {
            return null;
        }

        if (!$allowExpired && $exp < time()) {
            return null;
        }

        $claims = [
            'mode' => $mode,
            'phone' => $phone,
            'exp' => $exp,
        ];
        if ($pendingId !== '') {
            $claims['pending_id'] = $pendingId;
        }

        return $claims;
    }

    public static function buildConfirmUrl(string $pendingId, string $phone, int $expiresAt): string
    {
        $base = self::publicBaseUrl();
        $token = self::issueConfirm($pendingId, $phone, $expiresAt);

        return rtrim($base, '/') . '/confirm-pin.php?token=' . rawurlencode($token);
    }

    public static function buildSetupUrl(string $phone, int $expiresAt): string
    {
        $base = self::publicBaseUrl();
        $token = self::issueSetup($phone, $expiresAt);

        return rtrim($base, '/') . '/confirm-pin.php?token=' . rawurlencode($token);
    }

    public static function buildChangeUrl(string $phone, int $expiresAt): string
    {
        $base = self::publicBaseUrl();
        $token = self::issueChange($phone, $expiresAt);

        return rtrim($base, '/') . '/confirm-pin.php?token=' . rawurlencode($token);
    }

    /**
     * Deep link back to the Sendra WhatsApp chat (wa.me).
     */
    public static function whatsappChatUrl(): string
    {
        $raw = trim(
            (string) (
                $_ENV['SENDRA_WHATSAPP_CHAT_NUMBER']
                ?? getenv('SENDRA_WHATSAPP_CHAT_NUMBER')
                ?: '2348144111831'
            )
        );
        $digits = preg_replace('/\D/', '', $raw);

        return 'https://wa.me/' . $digits;
    }

    public static function publicBaseUrl(): string
    {
        $base = trim(
            (string) (
                $_ENV['SENDRA_PUBLIC_BASE_URL']
                ?? getenv('SENDRA_PUBLIC_BASE_URL')
                ?: ($_ENV['LOGISTICS_PUBLIC_BASE_URL'] ?? getenv('LOGISTICS_PUBLIC_BASE_URL') ?: '')
            )
        );

        if ($base !== '') {
            return rtrim($base, '/');
        }

        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));

        return $scheme . '://' . $host;
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): ?string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }

        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
