<?php

declare(strict_types=1);

/**
 * BoundlessPay → Sendra webhook endpoint (XOF MoMo rail).
 *
 * Events:
 *   transfer.* (MoMo payout status → WhatsApp receipt)
 *   deposit.* / checkout_session.paid (NGN VA funding → createXofTransfer)
 *
 * Signature: BoundlessPay-Signature: t=<unix>,v1=<hex HMAC-SHA256 of `${t}.${rawBody}`>
 *
 * Role: BoundlessPay transfer lifecycle + legacy checkout VA funding.
 * Preferred funding: Centiiv VA → BoundlessPay NGN wallet (CentiivWebhook).
 * Centiiv is not on this rail.
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/config/bootstrap_env.php';
require_once __DIR__ . '/config/Database.php';

use App\Services\SendraBoundlessPayRampService;
use App\Services\SendraBoundlessPayWebhookService;

header('Content-Type: application/json');

$raw = file_get_contents('php://input') ?: '';
$sig = (string) ($_SERVER['HTTP_BOUNDLESSPAY_SIGNATURE'] ?? '');

if ($raw === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'empty body']);
    exit;
}

$allowUnsigned = strtolower((string) (getenv('BOUNDLESSPAY_WEBHOOK_ALLOW_UNSIGNED') ?: ($_ENV['BOUNDLESSPAY_WEBHOOK_ALLOW_UNSIGNED'] ?? ''))) === '1';
if (!$allowUnsigned) {
    if (!SendraBoundlessPayRampService::verifyWebhookSignature($sig, $raw)) {
        error_log('BOUNDLESSPAY WEBHOOK: signature verification failed');
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'invalid signature']);
        exit;
    }
}

$payload = json_decode($raw, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid json']);
    exit;
}

$type = (string) ($payload['type'] ?? $payload['event'] ?? '');
$eventId = (string) ($payload['id'] ?? '');
$transfer = SendraBoundlessPayWebhookService::unwrapTransfer($payload);
$resourceId = (string) (($transfer['id'] ?? null) ?: ($payload['resource_id'] ?? ''));

error_log('BOUNDLESSPAY WEBHOOK: type=' . $type . ' event=' . $eventId . ' id=' . $resourceId . ' body=' . substr($raw, 0, 2000));

$logDir = __DIR__ . '/var/boundlesspay_webhooks';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
@file_put_contents(
    $logDir . '/' . date('Ymd_His') . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $type ?: 'event') . '.json',
    json_encode([
        'received_at' => gmdate('c'),
        'event_id' => $eventId,
        'type' => $type,
        'resource_id' => $resourceId,
        'payload' => $payload,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
);

try {
    $bots = require __DIR__ . '/config/Bots.php';
    $aptosPhoneId = (string) ($_ENV['WHATSAPP_APTOS_PHONE_NUMBER_ID'] ?? getenv('WHATSAPP_APTOS_PHONE_NUMBER_ID') ?: '851265871413834');
    $accessToken = (string) ($_ENV['WHATSAPP_ACCESS_TOKEN'] ?? getenv('WHATSAPP_ACCESS_TOKEN') ?: '');
    $aptosDb = Database::getInstance($bots[$aptosPhoneId]['db_config'], false)->getConnection();

    (new SendraBoundlessPayWebhookService($aptosDb, $accessToken, $aptosPhoneId))->handle($payload);
} catch (Throwable $e) {
    error_log('BOUNDLESSPAY WEBHOOK handler: ' . $e->getMessage());
}

http_response_code(200);
echo json_encode(['ok' => true, 'received' => $type !== '' ? $type : 'event']);
