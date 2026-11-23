<?php
/**
 * Browser → stellar-service fee sponsorship for OpenZeppelin passkey txs.
 *
 * Requires a valid stellar_passkey / stellar_passkey_confirm token so the
 * operator G cannot be used as an open faucet from the public internet.
 *
 * smart-account-kit RelayerClient POSTs {func,auth} or {xdr} here.
 */
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config/bootstrap_env.php';
require __DIR__ . '/config/Database.php';

use App\Services\PinConfirmTokenService;
use AptosV2\Persistence\PendingTransactionRepository;

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-Client-Name, X-Client-Version');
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
    PinConfirmTokenService::MODE_STELLAR_PASSKEY,
    PinConfirmTokenService::MODE_STELLAR_PASSKEY_CONFIRM,
    PinConfirmTokenService::MODE_UNIFIED_PASSKEY,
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

$hasXdr = isset($decoded['xdr']) && is_string($decoded['xdr']) && $decoded['xdr'] !== '';
$hasFuncAuth = isset($decoded['func'], $decoded['auth'])
    && is_string($decoded['func'])
    && is_array($decoded['auth']);
if (!$hasXdr && !$hasFuncAuth) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => "Request must include 'xdr' OR ('func' and 'auth')"]);
    exit;
}

// Attach optional Stellar memo from the pending send (passkey confirm token).
if ($hasFuncAuth && $mode === PinConfirmTokenService::MODE_STELLAR_PASSKEY_CONFIRM) {
    $pendingId = trim((string) ($claims['pending_id'] ?? $claims['pid'] ?? ''));
    if ($pendingId !== '') {
        try {
            $db = Database::getConnection();
            $pendingTx = new PendingTransactionRepository($db);
            $pending = $pendingTx->findById($pendingId);
            if (is_array($pending)) {
                $meta = $pendingTx->decodeMeta($pending);
                $memo = is_array($meta['stellar_memo'] ?? null) ? $meta['stellar_memo'] : null;
                if (is_array($memo) && isset($memo['type'], $memo['value']) && (string) $memo['value'] !== '') {
                    $decoded['memo_type'] = (string) $memo['type'];
                    $decoded['memo'] = (string) $memo['value'];
                    $raw = json_encode($decoded, JSON_UNESCAPED_UNICODE) ?: $raw;
                }
            }
        } catch (Throwable $e) {
            error_log('stellar-passkey-relayer memo lookup: ' . $e->getMessage());
        }
    }
}

// Product path: mainnet stellar-service. Spike testnet still uses :3015 directly.
$network = strtoupper(trim((string) (
    $_ENV['STELLAR_PASSKEY_NETWORK']
    ?? getenv('STELLAR_PASSKEY_NETWORK')
    ?: ($_ENV['STELLAR_NETWORK'] ?? getenv('STELLAR_NETWORK') ?: 'PUBLIC')
)));
$isMainnet = $network === 'PUBLIC' || $network === 'MAINNET';

if (!$isMainnet) {
    $upstream = 'http://127.0.0.1:3015/stellar-passkey-relayer.php';
    $headers = ['Content-Type: application/json', 'X-Client-Name: sendra-stellar-passkey'];
} else {
    $base = rtrim((string) ($_ENV['STELLAR_SERVICE_URL'] ?? getenv('STELLAR_SERVICE_URL') ?: 'http://127.0.0.1:3002'), '/');
    $upstream = $base . '/transactions/submit-func-auth';
    $secret = trim((string) ($_ENV['INTERNAL_API_SECRET'] ?? getenv('INTERNAL_API_SECRET') ?: ''));
    if ($secret === '') {
        http_response_code(503);
        echo json_encode(['success' => false, 'error' => 'INTERNAL_API_SECRET not configured']);
        exit;
    }
    if ($hasXdr) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'xdr mode not supported on stellar-service; use func+auth']);
        exit;
    }
    $headers = [
        'Content-Type: application/json',
        'X-Internal-Secret: ' . $secret,
        'X-Client-Name: sendra-stellar-passkey',
    ];
}

$ch = curl_init($upstream);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $raw,
    CURLOPT_HTTPHEADER => $headers,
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
        'error' => 'Relayer upstream unreachable: ' . ($err !== '' ? $err : 'curl_failed'),
    ]);
    exit;
}

if ($status < 100) {
    $status = 502;
}
http_response_code($status > 0 ? $status : 502);

// Normalize stellar-service shape to RelayerClient expectations.
$parsed = json_decode((string) $body, true);
if (is_array($parsed) && !empty($parsed['success']) && empty($parsed['hash']) && !empty($parsed['tx_hash'])) {
    $parsed['hash'] = $parsed['tx_hash'];
    echo json_encode($parsed);
    exit;
}
echo $body;
