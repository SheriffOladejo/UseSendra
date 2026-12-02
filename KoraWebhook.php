<?php

declare(strict_types=1);

/**
 * Kora (Korapay) → Sendra webhook endpoint.
 *
 * Events:
 *   charge.success / charge.failed  — reserved VBA / pay-in credits
 *   transfer.success / transfer.failed — payout debits (any dest currency)
 *   refund.* — logged only
 *
 * Signature: x-korapay-signature = HMAC-SHA256(json_encode(data), KORA_SECRET_KEY)
 * @see https://developers.korapay.com/docs/webhooks
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', '/var/www/html/php-debug.log');
ini_set('serialize_precision', '-1');

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/config/bootstrap_env.php';
require_once __DIR__ . '/config/Database.php';

use App\Services\SendraKoraApiClient;
use App\Services\SendraKoraWebhookService;

header('Content-Type: application/json');

$raw = file_get_contents('php://input') ?: '';
$sig = (string) ($_SERVER['HTTP_X_KORAPAY_SIGNATURE'] ?? '');

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST' || $raw === '') {
    http_response_code(200);
    echo json_encode(['ok' => true, 'ignored' => 'empty_or_not_post']);
    exit;
}

$payload = json_decode($raw, true);
if (!is_array($payload)) {
    http_response_code(200);
    echo json_encode(['ok' => true, 'ignored' => 'invalid_json']);
    exit;
}

$allowUnsigned = strtolower(trim((string) (
    getenv('KORA_WEBHOOK_ALLOW_UNSIGNED') ?: ($_ENV['KORA_WEBHOOK_ALLOW_UNSIGNED'] ?? '')
)));
$allowUnsigned = in_array($allowUnsigned, ['1', 'true', 'yes'], true);
if ($allowUnsigned) {
    error_log('KORA WEBHOOK: KORA_WEBHOOK_ALLOW_UNSIGNED is on — signature check skipped (test only)');
} elseif (!SendraKoraApiClient::verifyWebhookSignature($sig, $payload)) {
    error_log('KORA WEBHOOK: signature verification failed');
    // Ack 200 so Kora does not retry forever on forged traffic; never process.
    http_response_code(200);
    echo json_encode(['ok' => true, 'ignored' => 'invalid_signature']);
    exit;
}

$event = (string) ($payload['event'] ?? $payload['type'] ?? '');
$ref = '';
if (is_array($payload['data'] ?? null)) {
    $ref = (string) ($payload['data']['reference'] ?? $payload['data']['payment_reference'] ?? '');
}

error_log('KORA WEBHOOK: event=' . $event . ' ref=' . $ref . ' body=' . substr($raw, 0, 2000));

$logDir = __DIR__ . '/var/kora_webhooks';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
@file_put_contents(
    $logDir . '/' . date('Ymd_His') . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $event !== '' ? $event : 'event') . '.json',
    json_encode([
        'received_at' => gmdate('c'),
        'event' => $event,
        'reference' => $ref,
        'payload' => $payload,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
);

try {
    $bots = require __DIR__ . '/config/Bots.php';
    $aptosPhoneId = sendra_env_required('WHATSAPP_APTOS_PHONE_NUMBER_ID');
    $accessToken = (string) ($_ENV['WHATSAPP_ACCESS_TOKEN'] ?? getenv('WHATSAPP_ACCESS_TOKEN') ?: '');
    $aptosDb = Database::getInstance($bots[$aptosPhoneId]['db_config'], false)->getConnection();

    (new SendraKoraWebhookService($aptosDb, $accessToken, $aptosPhoneId))->handle($payload);
} catch (Throwable $e) {
    error_log('KORA WEBHOOK handler: ' . $e->getMessage());
}

http_response_code(200);
echo json_encode(['ok' => true, 'received' => $event !== '' ? $event : 'event']);
