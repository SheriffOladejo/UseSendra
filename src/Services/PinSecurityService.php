<?php

declare(strict_types=1);

namespace App\Services;

use AptosV2\Persistence\PendingTransactionRepository;
use PDO;

/**
 * PIN reset daily caps and wrong-PIN lockout (cancel pending + 24h hold).
 */
final class PinSecurityService
{
    public const MAX_RESETS_PER_DAY = 2;
    public const MAX_WRONG_PIN_ATTEMPTS = 3;
    public const LOCKOUT_SECONDS = 86400;
    public const HOLD_REASON_CODE = 'pin_lockout';

    public function __construct(private PDO $db)
    {
        $this->ensureTables();
    }

    public function ensureTables(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        try {
            $this->db->exec(
                'CREATE TABLE IF NOT EXISTS pin_reset_events (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    user_phone VARCHAR(32) NOT NULL,
                    completed_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_phone_day (user_phone, completed_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->db->exec(
                'CREATE TABLE IF NOT EXISTS pin_confirm_failures (
                    user_phone VARCHAR(32) NOT NULL,
                    pending_id VARCHAR(64) NOT NULL DEFAULT \'\',
                    fail_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (user_phone)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->db->exec(
                'CREATE TABLE IF NOT EXISTS sendra_activity_holds (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    user_phone VARCHAR(32) NOT NULL,
                    reason_code VARCHAR(40) NOT NULL,
                    reason VARCHAR(500) NOT NULL,
                    evidence_key CHAR(40) NOT NULL,
                    started_at DATETIME NOT NULL,
                    ends_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uk_phone_reason (user_phone, reason_code),
                    KEY idx_ends (ends_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->db->exec(
                'CREATE TABLE IF NOT EXISTS pin_reset_face_captures (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    user_phone VARCHAR(32) NOT NULL,
                    nin_last4 CHAR(4) NOT NULL DEFAULT \'\',
                    face_file VARCHAR(160) NOT NULL,
                    used_nin_fallback TINYINT(1) NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_phone_created (user_phone, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } catch (\Throwable $e) {
            error_log('PinSecurityService::ensureTables: ' . $e->getMessage());
        }
    }

    /**
     * Record a PIN-reset NIN-face selfie path (relative to var/pin-reset-faces/).
     */
    public function recordFaceCapture(
        string $phone,
        string $faceFile,
        string $ninDigits = '',
        bool $usedNinFallback = false,
    ): void {
        $phone = $this->normalizePhone($phone);
        $faceFile = trim($faceFile);
        if ($phone === '' || $faceFile === '') {
            return;
        }
        $ninDigits = preg_replace('/\D+/', '', $ninDigits) ?? '';
        $last4 = strlen($ninDigits) >= 4 ? substr($ninDigits, -4) : '';
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO pin_reset_face_captures
                    (user_phone, nin_last4, face_file, used_nin_fallback, created_at)
                 VALUES (:phone, :last4, :file, :fallback, NOW())'
            );
            $stmt->execute([
                'phone' => $phone,
                'last4' => $last4,
                'file' => substr($faceFile, 0, 160),
                'fallback' => $usedNinFallback ? 1 : 0,
            ]);
        } catch (\Throwable $e) {
            error_log('PinSecurityService::recordFaceCapture: ' . $e->getMessage());
        }
    }

    /**
     * @return array{ok: bool, error?: string, remaining?: int, used?: int}
     */
    public function assertCanResetPin(string $phone): array
    {
        $phone = $this->normalizePhone($phone);
        if ($phone === '') {
            return ['ok' => false, 'error' => 'Invalid phone number.'];
        }

        // 24h PIN-lockout blocks send/sell/buy/swap only — reset is still allowed (capped below).

        $used = $this->resetsUsedToday($phone);
        if ($used >= self::MAX_RESETS_PER_DAY) {
            return [
                'ok' => false,
                'error' => 'You can only reset your PIN ' . self::MAX_RESETS_PER_DAY
                    . ' times per day. Try again tomorrow.',
                'used' => $used,
                'remaining' => 0,
            ];
        }

        return [
            'ok' => true,
            'used' => $used,
            'remaining' => self::MAX_RESETS_PER_DAY - $used,
        ];
    }

    public function recordPinReset(string $phone): void
    {
        $phone = $this->normalizePhone($phone);
        if ($phone === '') {
            return;
        }
        $stmt = $this->db->prepare(
            'INSERT INTO pin_reset_events (user_phone, completed_at) VALUES (:phone, NOW())'
        );
        $stmt->execute(['phone' => $phone]);
    }

    public function resetsUsedToday(string $phone): int
    {
        $phone = $this->normalizePhone($phone);
        if ($phone === '') {
            return 0;
        }
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM pin_reset_events
             WHERE user_phone = :phone AND completed_at >= CURDATE()'
        );
        $stmt->execute(['phone' => $phone]);

        return (int) $stmt->fetchColumn();
    }

    public function clearFailures(string $phone): void
    {
        $phone = $this->normalizePhone($phone);
        if ($phone === '') {
            return;
        }
        $stmt = $this->db->prepare('DELETE FROM pin_confirm_failures WHERE user_phone = :phone');
        $stmt->execute(['phone' => $phone]);
    }

    /**
     * Record a wrong PIN on transaction confirm.
     *
     * @return array{
     *   locked: bool,
     *   attempts: int,
     *   remaining: int,
     *   error: string,
     *   cancelled_pending_id?: string
     * }
     */
    public function recordWrongConfirmPin(
        string $phone,
        string $pendingId,
        ?PendingTransactionRepository $pendingTx = null,
        ?\App\Models\User $userModel = null,
        ?WhatsAppService $whatsapp = null,
    ): array {
        $phone = $this->normalizePhone($phone);
        $pendingId = trim($pendingId);

        $existingLock = $this->activeLockMessage($phone);
        if ($existingLock !== null) {
            return [
                'locked' => true,
                'attempts' => self::MAX_WRONG_PIN_ATTEMPTS,
                'remaining' => 0,
                'error' => $existingLock,
            ];
        }

        $row = $this->failureRow($phone);
        $count = 0;
        if ($row !== null) {
            $samePending = ($row['pending_id'] === '' || $pendingId === '' || $row['pending_id'] === $pendingId);
            $count = $samePending ? (int) $row['fail_count'] : 0;
        }
        $count++;

        $stmt = $this->db->prepare(
            'INSERT INTO pin_confirm_failures (user_phone, pending_id, fail_count, updated_at)
             VALUES (:phone, :pending_id, :fail_count, NOW())
             ON DUPLICATE KEY UPDATE
                pending_id = VALUES(pending_id),
                fail_count = VALUES(fail_count),
                updated_at = NOW()'
        );
        $stmt->execute([
            'phone' => $phone,
            'pending_id' => $pendingId,
            'fail_count' => $count,
        ]);

        if ($count < self::MAX_WRONG_PIN_ATTEMPTS) {
            $left = self::MAX_WRONG_PIN_ATTEMPTS - $count;

            return [
                'locked' => false,
                'attempts' => $count,
                'remaining' => $left,
                'error' => $left === 1
                    ? 'Wrong PIN. 1 attempt left before this transaction is cancelled and your account is locked for 24 hours.'
                    : "Wrong PIN. {$left} attempts left before this transaction is cancelled and your account is locked for 24 hours.",
            ];
        }

        // Third failure: cancel pending + 24h lock.
        if ($pendingId !== '' && $pendingTx !== null) {
            $pendingTx->cancel($pendingId);
        }
        if ($userModel !== null) {
            $userModel->clearPendingTransaction($phone);
        }
        $this->applyPinLockout($phone, $pendingId);
        $this->clearFailures($phone);

        $msg = $this->lockoutUserMessage();
        if ($whatsapp !== null) {
            $whatsapp->sendMessage(
                $phone,
                "⛔ *Transaction cancelled*\n\n"
                . "Wrong PIN entered 3 times.\n\n"
                . $msg
            );
        }

        return [
            'locked' => true,
            'attempts' => self::MAX_WRONG_PIN_ATTEMPTS,
            'remaining' => 0,
            'error' => 'Wrong PIN entered 3 times. This transaction was cancelled and transfers are locked for 24 hours.',
            'cancelled_pending_id' => $pendingId,
        ];
    }

    public function activeLockMessage(string $phone): ?string
    {
        return self::blockMessage($this->db, $phone);
    }

    /**
     * Prefer PIN-lockout copy when that hold is active; otherwise generic hold text.
     */
    public static function blockMessage(PDO $db, string $phone): ?string
    {
        $phone = preg_replace('/\D+/', '', trim($phone)) ?? '';
        if ($phone === '') {
            return null;
        }

        try {
            $stmt = $db->prepare(
                'SELECT reason_code, ends_at FROM sendra_activity_holds
                 WHERE user_phone = :phone AND ends_at > NOW()
                 ORDER BY
                    CASE WHEN reason_code = :pin_code THEN 0 ELSE 1 END,
                    ends_at DESC
                 LIMIT 1'
            );
            $stmt->execute([
                'phone' => $phone,
                'pin_code' => self::HOLD_REASON_CODE,
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return null;
        }

        if (!is_array($row) || empty($row['ends_at'])) {
            return null;
        }

        $until = (new \DateTimeImmutable((string) $row['ends_at']))->format('g:i A, j M Y');
        if (($row['reason_code'] ?? '') === self::HOLD_REASON_CODE) {
            return "⛔ Transfers are locked until *{$until}* because the wrong PIN was entered 3 times.\n\n"
                . 'You can try again after the lock ends.';
        }

        return "⏸️ Transfers are paused until *{$until}* so we can review recent activity.\n\n"
            . 'You can continue automatically after that. You don\'t need to do anything.';
    }

    public function applyPinLockout(string $phone, string $pendingId = ''): void
    {
        $phone = $this->normalizePhone($phone);
        if ($phone === '') {
            return;
        }

        $evidence = substr(hash('sha256', 'pin_lockout|' . $phone . '|' . $pendingId . '|' . time()), 0, 40);
        $seconds = self::LOCKOUT_SECONDS;
        $reason = 'Wrong PIN entered 3 times during transaction confirmation.';

        $stmt = $this->db->prepare(
            'INSERT INTO sendra_activity_holds
                (user_phone, reason_code, reason, evidence_key, started_at, ends_at)
             VALUES
                (:phone, :code, :reason, :evidence, NOW(), DATE_ADD(NOW(), INTERVAL ' . $seconds . ' SECOND))
             ON DUPLICATE KEY UPDATE
                reason = VALUES(reason),
                evidence_key = VALUES(evidence_key),
                started_at = NOW(),
                ends_at = DATE_ADD(NOW(), INTERVAL ' . $seconds . ' SECOND)'
        );
        $stmt->execute([
            'phone' => $phone,
            'code' => self::HOLD_REASON_CODE,
            'reason' => $reason,
            'evidence' => $evidence,
        ]);
    }

    private function lockoutUserMessage(): string
    {
        $until = (new \DateTimeImmutable('+' . self::LOCKOUT_SECONDS . ' seconds'))->format('g:i A, j M Y');

        return "Transfers are locked until *{$until}*. You cannot send, sell, buy, or swap until then.";
    }

    /**
     * @return ?array{pending_id: string, fail_count: int}
     */
    private function failureRow(string $phone): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT pending_id, fail_count FROM pin_confirm_failures WHERE user_phone = :phone LIMIT 1'
        );
        $stmt->execute(['phone' => $phone]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'pending_id' => (string) ($row['pending_id'] ?? ''),
            'fail_count' => (int) ($row['fail_count'] ?? 0),
        ];
    }

    private function normalizePhone(string $phone): string
    {
        return preg_replace('/\D+/', '', trim($phone)) ?? '';
    }
}
