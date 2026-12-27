<?php

declare(strict_types=1);

/**
 * Public traction KPI API (no auth, no PII).
 * Cached ~60s on disk to keep grant-reviewer polling cheap.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Max-Age: 86400');
header('Cache-Control: public, max-age=60');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require $root . '/config/bootstrap_env.php';
require $root . '/config/Database.php';

use App\Services\SendraTractionPublicService;

$cacheFile = sys_get_temp_dir() . '/sendra_traction_public.json';
$cacheTtl = 60;

if (is_readable($cacheFile) && (time() - (int) filemtime($cacheFile)) < $cacheTtl) {
    $cached = file_get_contents($cacheFile);
    if ($cached !== false && $cached !== '') {
        echo $cached;
        exit;
    }
}

try {
    $bots = require $root . '/config/Bots.php';
    $aptosPhoneId = sendra_env_required('WHATSAPP_APTOS_PHONE_NUMBER_ID');
    $dbConfig = $bots[$aptosPhoneId]['db_config'] ?? null;
    if ($dbConfig === null) {
        throw new RuntimeException('Wallet database not configured');
    }

    $db = Database::getInstance($dbConfig, false)->getConnection();
    $payload = (new SendraTractionPublicService($db))->snapshot();
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        throw new RuntimeException('Failed to encode traction payload');
    }

    @file_put_contents($cacheFile, $json, LOCK_EX);
    echo $json;
} catch (Throwable $e) {
    error_log('traction-api: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'error' => 'Unable to load traction metrics',
        'generated_at' => gmdate('c'),
    ]);
}
