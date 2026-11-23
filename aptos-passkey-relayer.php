<?php
/**
 * Browser → aptos-service SmoothSend submit for AIP-66 passkey-signed txs.
 *
 * Requires a valid aptos_passkey / aptos_passkey_confirm token so the
 * SmoothSend key cannot be used as an open faucet from the public internet.
 *
 * Body: { transaction_bcs, sender_authenticator_bcs, sender_address, function_name? }
 */
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config/bootstrap_env.php';

use App\Services\PinConfirmTokenService;

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST only']);
    exit;
}

$token = trim((string) ($_GET['token'] ?? ''));
$claims = $token !== '' ? PinConfirmTokenService::verify($token) : null;
$mode = is_array($claims) ? (string) ($claims['mode'] ?? '') : '';
if ($claims === null || !in_array($mode, [
    PinConfirmTokenService::MODE_APTOS_PASSKEY,
    PinConfirmTokenService::MODE_APTOS_PASSKEY_CONFIRM,
], true)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Invalid or expired passkey session']);
    exit;
}

$raw = file_get_contents('php://input');
if ($raw === false || trim($raw) === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Empty body']);
    exit;
}

$decoded = json_decode($raw, true);
if (!is_array($decoded)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid JSON']);
    exit;
}

$txn = trim((string) ($decoded['transaction_bcs'] ?? ''));
$auth = trim((string) ($decoded['sender_authenticator_bcs'] ?? ''));
$sender = trim((string) ($decoded['sender_address'] ?? ''));
if ($txn === '' || $auth === '' || $sender === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'Missing transaction_bcs, sender_authenticator_bcs, or sender_address',
    ]);
    exit;
}

$base = rtrim((string) ($_ENV['APTOS_SERVICE_URL'] ?? getenv('APTOS_SERVICE_URL') ?: 'http://127.0.0.1:3001'), '/');
$upstream = $base . '/transactions/submit-passkey';
$secret = trim((string) ($_ENV['INTERNAL_API_SECRET'] ?? getenv('INTERNAL_API_SECRET') ?: ''));
if ($secret === '') {
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => 'INTERNAL_API_SECRET not configured']);
    exit;
}

$ch = curl_init($upstream);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $raw,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'X-Internal-Secret: ' . $secret,
        'X-Client-Name: sendra-aptos-passkey',
    ],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 120,
]);
$body = curl_exec($ch);
$errno = curl_errno($ch);
$err = curl_error($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($body === false || $errno !== 0) {
    http_response_code(502);
    echo json_encode([
        'success' => false,
        'error' => 'Aptos passkey relayer upstream unreachable: ' . ($err !== '' ? $err : 'curl_failed'),
    ]);
    exit;
}

http_response_code($status > 0 ? $status : 502);
echo $body;
