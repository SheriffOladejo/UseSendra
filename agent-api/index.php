<?php

declare(strict_types=1);

/**
 * Sendra Agent Intent API front controller.
 * Public URL: https://api.usesendra.com/v1/...
 * Mirrors: https://usesendra.com/agent/api/v1/...
 */

header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Agents-Admin-Secret, X-Internal-Secret, Idempotency-Key');
header('Access-Control-Max-Age: 86400');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require $root . '/config/bootstrap_env.php';
require $root . '/config/Database.php';

use App\Controllers\AgentApiController;
use App\Services\WhatsAppService;

$bots = require $root . '/config/Bots.php';
$aptosPhoneId = $_ENV['WHATSAPP_APTOS_PHONE_NUMBER_ID']
    ?? getenv('WHATSAPP_APTOS_PHONE_NUMBER_ID')
    ?: '851265871413834';
$dbConfig = $bots[$aptosPhoneId]['db_config'] ?? null;

if ($dbConfig === null) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Aptos wallet database not configured']);
    exit;
}

$db = Database::getInstance($dbConfig, useReplica: false)->getConnection();
$accessToken = (string) ($_ENV['WHATSAPP_ACCESS_TOKEN'] ?? getenv('WHATSAPP_ACCESS_TOKEN') ?: '');
$whatsapp = new WhatsAppService($accessToken, $aptosPhoneId);
$controller = new AgentApiController($db, $whatsapp);

$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH) ?: '/';

foreach (['/agent/api', '/agent/api/index.php'] as $prefix) {
    if (str_starts_with($path, $prefix)) {
        $path = substr($path, strlen($prefix)) ?: '/';
        break;
    }
}

$controller->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path);
