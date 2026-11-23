<?php

/**
 * Centiiv → single HTTPS endpoint (Svix / HMAC).
 *
 * 1) **Logistics** — Direct Pay `payment.successful` (driver acceptance fee).
 * 2) **Sendra Aptos** — liquidity API (`api.centiiv.io`) sends **`event_type`** payloads such as
 *    `request.completed` and `settlement.completed` (often **without** `metadata` in the POST body).
 *
 * One URL in Centiiv (e.g. https://usesendra.com/CentiivWebhook.php) can serve both.
 * Handler logic: {@see \App\Services\SendraCentiivWebhookService} (mirrors DayaWebhook → SendraDayaWebhookService).
 *
 * @see https://docs.svix.com/receiving/introduction
 */

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', '/var/www/html/php-debug.log');

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config/bootstrap_env.php';
require __DIR__ . '/config/Database.php';

use App\Services\SendraCentiivWebhookService;
use App\Services\SvixWebhookVerifier;

$payload = (string) @file_get_contents('php://input');
$event = json_decode($payload, true);

error_log('CENTIIV WEBHOOK: ' . $payload);

$svixSecrets = SendraCentiivWebhookService::collectSvixSecrets();
$legacyWebhookSecret = SendraCentiivWebhookService::firstLegacyWebhookSecret();
$webhookSigningConfigured = $svixSecrets !== [] || $legacyWebhookSecret !== '';

$allowUnsigned = strtolower(trim((string) ($_ENV['CENTIIV_WEBHOOK_ALLOW_UNSIGNED'] ?? getenv('CENTIIV_WEBHOOK_ALLOW_UNSIGNED') ?: '')));
$allowUnsigned = in_array($allowUnsigned, ['1', 'true', 'yes'], true);
if ($webhookSigningConfigured && $allowUnsigned) {
    error_log('CENTIIV WEBHOOK: CENTIIV_WEBHOOK_ALLOW_UNSIGNED is on — signature check skipped (use only for mock/curl tests, never in production)');
}
if ($webhookSigningConfigured && !$allowUnsigned) {
    if ($svixSecrets !== []) {
        $svixFail = SvixWebhookVerifier::verifyFailureMessageWithAnySecret($payload, $svixSecrets);
        if ($svixFail !== null) {
            error_log('CENTIIV WEBHOOK: Svix verification failed — ' . $svixFail);
            http_response_code(401);
            exit('Invalid signature');
        }
    } else {
        $sig = (string) (
            $_SERVER['HTTP_X_WEBHOOK_SIGNATURE']
            ?? $_SERVER['HTTP_X_CENTIIV_SIGNATURE']
            ?? $_SERVER['HTTP_X_SIGNATURE']
            ?? ''
        );
        $expected = hash_hmac('sha256', $payload, $legacyWebhookSecret);
        if ($sig === '' || !hash_equals($expected, $sig)) {
            error_log('CENTIIV WEBHOOK: legacy HMAC verification failed');
            http_response_code(401);
            exit('Invalid signature');
        }
    }
}

if (!is_array($event)) {
    http_response_code(200);
    exit('OK');
}

$bots = require __DIR__ . '/config/Bots.php';
$logisticsPhoneId = $_ENV['WHATSAPP_LOGISTICS_PHONE_NUMBER_ID'] ?? getenv('WHATSAPP_LOGISTICS_PHONE_NUMBER_ID') ?: '1097784993409171';
$aptosPhoneId = $_ENV['WHATSAPP_APTOS_PHONE_NUMBER_ID'] ?? getenv('WHATSAPP_APTOS_PHONE_NUMBER_ID') ?: '851265871413834';
$accessToken = $_ENV['WHATSAPP_ACCESS_TOKEN'] ?? getenv('WHATSAPP_ACCESS_TOKEN') ?: '';

$db = Database::getInstance($bots[$logisticsPhoneId]['db_config'], false)->getConnection();
$aptosDb = Database::getInstance($bots[$aptosPhoneId]['db_config'], false)->getConnection();

try {
    (new SendraCentiivWebhookService(
        $db,
        $aptosDb,
        (string) $accessToken,
        (string) $logisticsPhoneId,
        (string) $aptosPhoneId,
        __DIR__
    ))->handle($event);
} catch (Throwable $e) {
    error_log('CENTIIV WEBHOOK handler: ' . $e->getMessage());
}

http_response_code(200);
echo 'OK';
