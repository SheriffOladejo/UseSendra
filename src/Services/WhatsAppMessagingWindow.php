<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * WhatsApp Cloud API customer-care window: after 24h without a user message,
 * only paid template messages may start a conversation.
 *
 * We enforce a slightly shorter 23h window so proactive/debug sends cannot
 * burn Meta spend (or hit 131047) when code paths fire receipts to cold numbers.
 */
final class WhatsAppMessagingWindow
{
    /** 23 hours in seconds. */
    public const WINDOW_SECONDS = 23 * 3600;

    /**
     * @param string|null $lastUserActivityAt MySQL datetime
     */
    public static function isWithinCustomerCareWindow(?string $lastUserActivityAt): bool
    {
        if ($lastUserActivityAt === null || $lastUserActivityAt === '') {
            return false;
        }

        $last = strtotime($lastUserActivityAt);
        if ($last === false) {
            return false;
        }

        return (time() - $last) < self::WINDOW_SECONDS;
    }

    public static function ensureActivityTable(PDO $db): void
    {
        $db->exec(
            'CREATE TABLE IF NOT EXISTS whatsapp_inbound_activity (
                phone_number VARCHAR(32) NOT NULL,
                phone_number_id VARCHAR(32) NULL,
                last_inbound_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (phone_number),
                KEY idx_wa_inbound_at (last_inbound_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    public static function touchInbound(PDO $db, string $phone, string $phoneNumberId = ''): void
    {
        $phone = self::normalizePhone($phone);
        if ($phone === '') {
            return;
        }

        try {
            self::ensureActivityTable($db);
            $stmt = $db->prepare(
                'INSERT INTO whatsapp_inbound_activity (phone_number, phone_number_id, last_inbound_at)
                 VALUES (:phone, :pid, NOW())
                 ON DUPLICATE KEY UPDATE
                    phone_number_id = COALESCE(VALUES(phone_number_id), phone_number_id),
                    last_inbound_at = NOW()'
            );
            $pid = trim($phoneNumberId);
            $stmt->execute([
                'phone' => $phone,
                'pid' => $pid !== '' ? $pid : null,
            ]);
        } catch (\Throwable $e) {
            error_log('WhatsAppMessagingWindow touchInbound: ' . $e->getMessage());
        }
    }

    public static function lastInboundAt(PDO $db, string $phone): ?string
    {
        $phone = self::normalizePhone($phone);
        if ($phone === '') {
            return null;
        }

        try {
            self::ensureActivityTable($db);
            $stmt = $db->prepare(
                'SELECT last_inbound_at FROM whatsapp_inbound_activity WHERE phone_number = :phone LIMIT 1'
            );
            $stmt->execute(['phone' => $phone]);
            $raw = $stmt->fetchColumn();

            return is_string($raw) && $raw !== '' ? $raw : null;
        } catch (\Throwable $e) {
            error_log('WhatsAppMessagingWindow lastInboundAt: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Hard gate used by WhatsAppService before any Graph send.
     */
    public static function canSendTo(PDO $db, string $phone): bool
    {
        return self::isWithinCustomerCareWindow(self::lastInboundAt($db, $phone));
    }

    /**
     * Resolve the bot DB for a WhatsApp business phone_number_id.
     */
    public static function pdoForPhoneNumberId(string $phoneNumberId): ?PDO
    {
        $phoneNumberId = trim($phoneNumberId);
        if ($phoneNumberId === '') {
            return null;
        }

        $botsPath = dirname(__DIR__, 2) . '/config/Bots.php';
        $dbPath = dirname(__DIR__, 2) . '/config/Database.php';
        if (!is_readable($botsPath) || !is_readable($dbPath)) {
            return null;
        }

        if (!class_exists('Database', false)) {
            require_once $dbPath;
        }

        /** @var array<string, mixed> $bots */
        $bots = require $botsPath;
        $bot = $bots[$phoneNumberId] ?? null;
        if (!is_array($bot) || empty($bot['db_config']) || !is_array($bot['db_config'])) {
            return null;
        }

        try {
            return \Database::getInstance($bot['db_config'], false)->getConnection();
        } catch (\Throwable $e) {
            error_log('WhatsAppMessagingWindow pdoForPhoneNumberId: ' . $e->getMessage());

            return null;
        }
    }

    public static function normalizePhone(string $phone): string
    {
        $phone = trim($phone);
        $phone = preg_replace('/\D+/', '', $phone) ?? '';

        return $phone;
    }
}
