<?php

declare(strict_types=1);

/**
 * x402 demo: From Web2 to Web3
 *
 * Humans and agents both pay $0.01 USDC for the article.
 *
 * - GET  /api/demo/article            → 402 unless payment proof; 200 + article when paid
 * - POST /api/demo/article/checkout   → human: WhatsApp + passkey pay
 * - GET  /api/demo/article/checkout   → poll human checkout status
 * - POST /api/demo/article/unlock     → exchange completed payment for article (+ unlock token)
 */

header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-PAYMENT, PAYMENT-SIGNATURE, PAYMENT-RESPONSE');
header('Access-Control-Max-Age: 86400');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require $root . '/config/bootstrap_env.php';
require $root . '/config/Database.php';

use App\Models\User;
use App\Services\Agent\AgentApiAuth;
use App\Services\WhatsAppMessagingWindow;
use App\Services\WhatsAppService;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\PhoneNormalizer;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarPasskeyUrls;

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$query = [];
parse_str((string) (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY) ?? ''), $query);

$host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? 'usesendra.com')));
$host = preg_replace('/:\d+$/', '', $host) ?: 'usesendra.com';
$isAgentsHost = $host === 'agents.usesendra.com';
$httpsBase = 'https://' . ($isAgentsHost ? 'agents.usesendra.com' : 'usesendra.com');
$articleApiPath = $isAgentsHost ? '/api/demo/article' : '/agents/api/demo/article';
$unlockPath = $articleApiPath . '/unlock';
$checkoutPath = $articleApiPath . '/checkout';
$intentBase = 'https://api.usesendra.com/v1';
$htmlPage = $isAgentsHost
    ? 'https://agents.usesendra.com/demo/web2-to-web3/'
    : 'https://usesendra.com/agents/demo/web2-to-web3/';

$payTo = trim((string) (
    $_ENV['AGENT_DEMO_ARTICLE_PAY_TO']
    ?? getenv('AGENT_DEMO_ARTICLE_PAY_TO')
    ?: ''
));
if ($payTo === '') {
    $payTo = trim((string) (
        $_ENV['SENDRA_VOUCHER_ESCROW_STELLAR_ADDRESS']
        ?? getenv('SENDRA_VOUCHER_ESCROW_STELLAR_ADDRESS')
        ?: ''
    ));
}

$price = '0.01';
$asset = 'USDC';
$network = 'stellar:pubnet';
$resource = $httpsBase . $articleApiPath;
$checkoutTtl = 600;

$teaser = 'I didn’t wake up wanting private keys. I wanted money that moved like a message — across borders, without a bank branch deciding whether my Tuesday looked legitimate.';

$articleBody = <<<'MD'
I didn’t wake up wanting private keys. I wanted money that moved like a message —
across borders, without a bank branch deciding whether my Tuesday looked legitimate.

Web2 trained us to rent identity: email, password, reset link, KYC portal, then wait.
Every product rebuilt the same cage. Convenient until it wasn’t — until a payout froze,
an API key leaked, or a platform changed the rules overnight.

Web3’s promise isn’t “everyone must become a trader.” It’s that value can sit in an
address you control, and software — even an AI agent — can request a spend without
holding the keys to your life. Humans approve. Machines propose.

That’s the leap I’m living with Sendra: chat-first dollars for people, and an Agent
Intent API so agents can pay for what they need — like this article —
in USDC on Stellar, with a passkey tap when it matters.

Web2 gave us distribution. Web3 gives us settlement. The interesting product is the
bridge between them: familiar UX, portable money, and agents that can earn and spend
without turning your seed phrase into a Slack paste.
MD;

$article = [
    'slug' => 'web2-to-web3',
    'title' => 'From Web2 to Web3',
    'price_usdc' => $price,
    'teaser' => $teaser,
    'body' => $articleBody,
];

function jsonOut(array $payload, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Unlock tokens are HMAC'd with X402_UNLOCK_SECRET (dedicated key).
 * Fail closed — never use INTERNAL_API_SECRET, pay_to address, or a static string.
 */
function unlockSecret(): string
{
    $s = trim((string) ($_ENV['X402_UNLOCK_SECRET'] ?? getenv('X402_UNLOCK_SECRET') ?: ''));
    if ($s === '') {
        throw new \RuntimeException('X402_UNLOCK_SECRET is required for x402 unlock tokens');
    }

    return $s;
}

/** @return array{v:int,typ:string,id:string,exp:int}|null */
function parseUnlockToken(string $token): ?array
{
    if (!str_starts_with($token, 'x402u_')) {
        return null;
    }
    $raw = substr($token, 6);
    $parts = explode('.', $raw, 2);
    if (count($parts) !== 2) {
        return null;
    }
    [$payloadB64, $sig] = $parts;
    try {
        $secret = unlockSecret();
    } catch (\Throwable) {
        return null;
    }
    $expect = hash_hmac('sha256', $payloadB64, $secret);
    if (!hash_equals($expect, $sig)) {
        return null;
    }
    $json = base64_decode(strtr($payloadB64, '-_', '+/'), true);
    if ($json === false) {
        return null;
    }
    $data = json_decode($json, true);
    if (!is_array($data) || (int) ($data['exp'] ?? 0) < time()) {
        return null;
    }
    return $data;
}

function mintUnlockToken(string $type, string $id, int $ttlSeconds = 86400): string
{
    try {
        $secret = unlockSecret();
    } catch (\Throwable $e) {
        error_log('agents-api mintUnlockToken: ' . $e->getMessage());
        jsonOut(['error' => 'Unlock signing is not configured'], 503);
    }
    $payload = [
        'v' => 1,
        'typ' => $type,
        'id' => $id,
        'exp' => time() + $ttlSeconds,
    ];
    $payloadB64 = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
    $sig = hash_hmac('sha256', $payloadB64, $secret);
    return 'x402u_' . $payloadB64 . '.' . $sig;
}

function paymentRequirements(
    string $payTo,
    string $price,
    string $asset,
    string $network,
    string $resource,
    string $intentBase,
    string $unlockUrl,
    string $checkoutUrl,
    string $htmlPage,
    string $teaser
): array {
    return [
        'x402Version' => 1,
        'error' => 'Payment Required',
        'accepts' => [[
            'scheme' => 'exact',
            'network' => $network,
            'maxAmountRequired' => $price,
            'asset' => $asset,
            'payTo' => $payTo,
            'resource' => $resource,
            'description' => 'From Web2 to Web3 — full article',
            'mimeType' => 'application/json',
        ]],
        'teaser' => $teaser,
        'human_page' => $htmlPage,
        'sendra' => [
            'how_human' => 'POST checkout with your Sendra WhatsApp phone → approve passkey → unlock',
            'checkout' => 'POST ' . $checkoutUrl,
            'poll_checkout' => 'GET ' . $checkoutUrl . '?pending_tx_id=…',
            'how_agent' => 'POST Sendra intents/x402 with the quote → owner passkey-approves → unlock or retry GET with proof',
            'create_intent' => 'POST ' . $intentBase . '/intents/x402',
            'unlock' => 'POST ' . $unlockUrl,
            'body_example' => [
                'amount' => $price,
                'currency' => $asset,
                'pay_to' => $payTo,
                'resource' => $resource,
                'purpose' => 'x402 unlock: From Web2 to Web3',
                'mode' => 'passkey',
                'chain' => 'stellar',
            ],
        ],
    ];
}

function respond402(array $requirements): void
{
    $b64 = base64_encode(json_encode($requirements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    header('Content-Type: application/json; charset=utf-8');
    header('PAYMENT-REQUIRED: ' . $b64);
    header('X-Payment-Required: ' . $b64);
    jsonOut($requirements, 402);
}

/**
 * @return array{type: string, id: string}|null
 */
function extractPaymentProof(array $query): ?array
{
    $headers = [
        $_SERVER['HTTP_X_PAYMENT'] ?? null,
        $_SERVER['HTTP_PAYMENT_SIGNATURE'] ?? null,
        $_SERVER['HTTP_PAYMENT_RESPONSE'] ?? null,
    ];
    foreach ($headers as $h) {
        if (!is_string($h) || trim($h) === '') {
            continue;
        }
        $raw = trim($h);
        $decoded = base64_decode($raw, true);
        if ($decoded !== false && str_starts_with(ltrim($decoded), '{')) {
            $raw = $decoded;
        }
        if (str_starts_with($raw, 'x402u_')) {
            $tok = parseUnlockToken($raw);
            if ($tok !== null) {
                return ['type' => (string) $tok['typ'], 'id' => (string) $tok['id']];
            }
        }
        $j = json_decode($raw, true);
        if (is_array($j)) {
            if (!empty($j['unlock_token']) && is_string($j['unlock_token'])) {
                $tok = parseUnlockToken($j['unlock_token']);
                if ($tok !== null) {
                    return ['type' => (string) $tok['typ'], 'id' => (string) $tok['id']];
                }
            }
            if (!empty($j['intent_id'])) {
                return ['type' => 'intent', 'id' => (string) $j['intent_id']];
            }
            if (!empty($j['pending_tx_id'])) {
                return ['type' => 'pending', 'id' => (string) $j['pending_tx_id']];
            }
        }
    }

    $auth = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    if (preg_match('/^Bearer\s+(x402u_.+)$/i', $auth, $m)) {
        $tok = parseUnlockToken($m[1]);
        if ($tok !== null) {
            return ['type' => (string) $tok['typ'], 'id' => (string) $tok['id']];
        }
    }

    foreach (['intent_id', 'pending_tx_id', 'unlock_token'] as $k) {
        $v = trim((string) ($query[$k] ?? ''));
        if ($v === '') {
            continue;
        }
        if ($k === 'unlock_token') {
            $tok = parseUnlockToken($v);
            if ($tok !== null) {
                return ['type' => (string) $tok['typ'], 'id' => (string) $tok['id']];
            }
            continue;
        }
        return ['type' => $k === 'intent_id' ? 'intent' : 'pending', 'id' => $v];
    }

    return null;
}

function dbConnect(string $root): PDO
{
    $bots = require $root . '/config/Bots.php';
    $aptosPhoneId = $_ENV['WHATSAPP_APTOS_PHONE_NUMBER_ID']
        ?? getenv('WHATSAPP_APTOS_PHONE_NUMBER_ID')
        ?: '851265871413834';
    $dbConfig = $bots[$aptosPhoneId]['db_config'] ?? null;
    if ($dbConfig === null) {
        jsonOut(['error' => 'DB not configured'], 500);
    }
    return Database::getInstance($dbConfig, useReplica: false)->getConnection();
}

/**
 * @return array{ok:bool,status?:string,error?:string,pending?:array,intent?:array}
 */
function verifyPaid(PDO $db, string $type, string $id, string $payTo, string $price): array
{
    $payToNorm = strtoupper(StellarAddress::normalize($payTo));

    if ($type === 'intent') {
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            return ['ok' => false, 'error' => 'invalid intent_id'];
        }
        $stmt = $db->prepare('SELECT * FROM agent_intents WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $intent = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($intent)) {
            return ['ok' => false, 'error' => 'Intent not found'];
        }

        $status = (string) ($intent['status'] ?? '');
        $pendingId = trim((string) ($intent['pending_tx_id'] ?? ''));
        $pending = null;
        if ($pendingId !== '') {
            $p = $db->prepare('SELECT * FROM pending_transactions WHERE id = :id LIMIT 1');
            $p->execute(['id' => $pendingId]);
            $pending = $p->fetch(PDO::FETCH_ASSOC) ?: null;
            if (is_array($pending) && (string) ($pending['status'] ?? '') === 'confirmed'
                && !in_array($status, ['completed', 'failed', 'cancelled'], true)
            ) {
                $meta = json_decode((string) ($pending['human_description'] ?? ''), true);
                $forwarded = is_array($meta) && !empty($meta['fee_hop_forward_tx_hash']);
                $isHop = is_array($meta) && !empty($meta['agent_wa_fee_hop']);
                if (!$isHop || $forwarded) {
                    $status = 'completed';
                }
            }
        }

        if ($status !== 'completed') {
            return ['ok' => false, 'status' => $status, 'error' => 'Intent not completed', 'intent' => $intent];
        }

        $intentAmount = number_format((float) ($intent['amount'] ?? 0), 2, '.', '');
        $intentCurrency = strtoupper((string) ($intent['currency'] ?? ''));
        if ($intentCurrency !== 'USDC' || $intentAmount !== $price) {
            return ['ok' => false, 'error' => 'Intent amount/currency mismatch'];
        }

        $recipient = strtoupper(trim((string) ($intent['recipient_address'] ?? '')));
        $payload = json_decode((string) ($intent['payload_json'] ?? ''), true);
        $hopFinal = is_array($payload) && is_array($payload['fee_hop'] ?? null)
            ? strtoupper(trim((string) ($payload['fee_hop']['final_destination'] ?? '')))
            : '';
        if ($recipient !== $payToNorm && $hopFinal !== $payToNorm) {
            return ['ok' => false, 'error' => 'Intent recipient mismatch'];
        }

        return ['ok' => true, 'status' => 'completed', 'intent' => $intent, 'pending' => is_array($pending) ? $pending : null];
    }

    if ($type === 'pending') {
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            return ['ok' => false, 'error' => 'invalid pending_tx_id'];
        }
        $p = $db->prepare('SELECT * FROM pending_transactions WHERE id = :id LIMIT 1');
        $p->execute(['id' => $id]);
        $pending = $p->fetch(PDO::FETCH_ASSOC);
        if (!is_array($pending)) {
            return ['ok' => false, 'error' => 'Checkout not found'];
        }
        $meta = json_decode((string) ($pending['human_description'] ?? ''), true);
        if (!is_array($meta) || empty($meta['x402_demo_article'])) {
            return ['ok' => false, 'error' => 'Not an article checkout'];
        }
        if ((string) ($pending['status'] ?? '') !== 'confirmed') {
            return ['ok' => false, 'status' => (string) ($pending['status'] ?? ''), 'error' => 'Payment not confirmed', 'pending' => $pending];
        }
        $amt = number_format((float) ($pending['amount'] ?? 0), 2, '.', '');
        $cur = strtoupper((string) ($pending['currency'] ?? ''));
        if ($cur !== 'USDC' || $amt !== $price) {
            // Fee-hop gross may exceed price; accept if meta.net_amount matches
            $net = isset($meta['net_amount']) ? number_format((float) $meta['net_amount'], 2, '.', '') : '';
            if ($cur !== 'USDC' || ($amt !== $price && $net !== $price)) {
                return ['ok' => false, 'error' => 'Checkout amount mismatch'];
            }
        }
        $recipient = strtoupper(trim((string) ($pending['recipient_address'] ?? '')));
        $final = strtoupper(trim((string) ($meta['final_destination'] ?? $meta['pay_to'] ?? '')));
        if ($recipient !== $payToNorm && $final !== $payToNorm) {
            return ['ok' => false, 'error' => 'Checkout recipient mismatch'];
        }
        return ['ok' => true, 'status' => 'confirmed', 'pending' => $pending];
    }

    return ['ok' => false, 'error' => 'Unknown proof type'];
}

if ($payTo === '') {
    jsonOut(['error' => 'Demo payTo address not configured'], 500);
}

$requirements = paymentRequirements(
    $payTo,
    $price,
    $asset,
    $network,
    $resource,
    $intentBase,
    $httpsBase . $unlockPath,
    $httpsBase . $checkoutPath,
    $htmlPage,
    $teaser
);

// POST checkout — human pays via Sendra WhatsApp passkey
if ($method === 'POST' && preg_match('#^/(?:agents/)?api/demo/article/checkout/?$#', $uri)) {
    $raw = file_get_contents('php://input') ?: '';
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        jsonOut(['error' => 'Invalid JSON'], 400);
    }
    $phone = PhoneNormalizer::normalize(trim((string) ($body['phone'] ?? $body['user_phone'] ?? '')));
    if ($phone === '' || strlen($phone) < 10) {
        jsonOut(['error' => 'phone required (WhatsApp number on Sendra)'], 400);
    }

    $db = dbConnect($root);
    $users = new User($db);
    $user = $users->findByPhone($phone);
    if (!is_array($user)) {
        jsonOut(['error' => 'No Sendra account for that WhatsApp number. Message Sendra on WhatsApp first.'], 404);
    }
    if (!StellarPasskeyUrls::shouldUsePasskeyForStellar($user)) {
        jsonOut(['error' => 'This account needs a Stellar passkey wallet to pay.'], 400);
    }
    if (!empty($user['pending_tx_id'])) {
        jsonOut([
            'error' => 'You already have a pending Sendra transaction. Finish or cancel it first.',
            'pending_tx_id' => $user['pending_tx_id'],
        ], 409);
    }

    $expiresAtUnix = time() + $checkoutTtl;
    // Match MySQL NOW() timezone (avoid PHP UTC vs MySQL local skew).
    $expStmt = $db->query('SELECT DATE_ADD(NOW(), INTERVAL ' . (int) $checkoutTtl . ' SECOND)');
    $expiresAtSql = ($expStmt && ($raw = $expStmt->fetchColumn())) ? (string) $raw : gmdate('Y-m-d H:i:s', $expiresAtUnix);
    $pendingTx = new PendingTransactionRepository($db);
    $payToNorm = StellarAddress::normalize($payTo);

    $pendingId = $pendingTx->create([
        'user_phone' => $phone,
        'tx_type' => 'transfer',
        'amount' => $price,
        'currency' => $asset,
        'recipient_address' => $payToNorm,
        'human_description' => json_encode([
            'kind' => 'transfer',
            'aptos_v2' => true,
            'chain' => 'stellar',
            'x402_demo_article' => true,
            'pay_to' => $payToNorm,
            'resource' => $resource,
            'purpose' => 'x402 unlock: From Web2 to Web3',
            'origin_whatsapp_phone_id' => $_ENV['WHATSAPP_APTOS_PHONE_NUMBER_ID']
                ?? getenv('WHATSAPP_APTOS_PHONE_NUMBER_ID')
                ?: '851265871413834',
            'summary' => "x402: unlock article for {$price} {$asset}",
        ], JSON_UNESCAPED_UNICODE),
        'expires_at' => $expiresAtSql,
    ]);
    $users->setPendingTransaction($phone, $pendingId);
    $confirmUrl = StellarPasskeyUrls::buildConfirmUrl($pendingId, $phone, $expiresAtUnix);

    $accessToken = (string) ($_ENV['WHATSAPP_ACCESS_TOKEN'] ?? getenv('WHATSAPP_ACCESS_TOKEN') ?: '');
    $phoneId = (string) ($_ENV['WHATSAPP_APTOS_PHONE_NUMBER_ID']
        ?? getenv('WHATSAPP_APTOS_PHONE_NUMBER_ID')
        ?: '851265871413834');
    $whatsapp = new WhatsAppService($accessToken, $phoneId);

    $shortPay = substr($payToNorm, 0, 8) . '…' . substr($payToNorm, -4);
    $bodyText =
        "🔐 *x402 payment*\n\n" .
        "Unlock: *From Web2 to Web3*\n" .
        "Amount: *{$price} {$asset}* on Stellar\n" .
        "To: `{$shortPay}`\n\n" .
        "Approve with your passkey to read the full article.";

    $notifyStatus = 'sent_session';
    $waWindow = 'inside';
    if (WhatsAppMessagingWindow::canSendTo($db, $phone)) {
        $result = $whatsapp->sendCTAUrlButton($phone, $bodyText, 'Pay & unlock', $confirmUrl);
        if (!empty($result['blocked'])) {
            $notifyStatus = 'needs_user_open_chat';
            $waWindow = 'outside';
        }
    } else {
        $notifyStatus = 'needs_user_open_chat';
        $waWindow = 'outside';
    }

    jsonOut([
        'success' => true,
        'pending_tx_id' => $pendingId,
        'status' => $notifyStatus === 'needs_user_open_chat' ? 'needs_user_open_chat' : 'awaiting_approval',
        'amount' => $price,
        'currency' => $asset,
        'pay_to' => $payToNorm,
        'resource' => $resource,
        'confirm_url' => $confirmUrl,
        'whatsapp' => [
            'window' => $waWindow,
            'notify_status' => $notifyStatus,
        ],
        'poll' => $httpsBase . $checkoutPath . '?pending_tx_id=' . $pendingId,
        'hint' => $notifyStatus === 'needs_user_open_chat'
            ? 'Message Sendra on WhatsApp, then open the confirm link or retry checkout.'
            : 'Approve the WhatsApp passkey prompt, then this page will unlock.',
    ], 201);
}

// GET checkout — poll human payment
if (in_array($method, ['GET', 'HEAD'], true) && preg_match('#^/(?:agents/)?api/demo/article/checkout/?$#', $uri)) {
    $pendingId = trim((string) ($query['pending_tx_id'] ?? ''));
    if ($pendingId === '' || !preg_match('/^[a-f0-9]{32}$/', $pendingId)) {
        jsonOut(['error' => 'pending_tx_id required'], 400);
    }
    $db = dbConnect($root);
    $verified = verifyPaid($db, 'pending', $pendingId, $payTo, $price);
    if (!empty($verified['ok'])) {
        $token = mintUnlockToken('pending', $pendingId);
        jsonOut([
            'status' => 'completed',
            'paid' => true,
            'pending_tx_id' => $pendingId,
            'unlock_token' => $token,
            'article_url' => $resource . '?unlock_token=' . urlencode($token),
        ]);
    }
    $pending = $verified['pending'] ?? null;
    if (!is_array($pending)) {
        $p = $db->prepare('SELECT id, status, amount, currency, expires_at FROM pending_transactions WHERE id = :id LIMIT 1');
        $p->execute(['id' => $pendingId]);
        $pending = $p->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!is_array($pending)) {
        jsonOut(['error' => 'Checkout not found'], 404);
    }
    jsonOut([
        'status' => (string) ($pending['status'] ?? 'pending'),
        'paid' => false,
        'pending_tx_id' => $pendingId,
        'amount' => $pending['amount'] ?? $price,
        'currency' => $pending['currency'] ?? $asset,
        'error' => $verified['error'] ?? null,
    ]);
}

// POST unlock
if ($method === 'POST' && preg_match('#^/(?:agents/)?api/demo/article/unlock/?$#', $uri)) {
    $raw = file_get_contents('php://input') ?: '';
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        jsonOut(['error' => 'Invalid JSON'], 400);
    }

    $db = dbConnect($root);
    $type = null;
    $id = null;

    if (!empty($body['unlock_token']) && is_string($body['unlock_token'])) {
        $tok = parseUnlockToken($body['unlock_token']);
        if ($tok === null) {
            jsonOut(['error' => 'Invalid or expired unlock_token'], 401);
        }
        $type = (string) $tok['typ'];
        $id = (string) $tok['id'];
    } elseif (!empty($body['intent_id'])) {
        $type = 'intent';
        $id = trim((string) $body['intent_id']);
        // Optional: if agent auth present, require ownership
        $auth = new AgentApiAuth($db);
        $agent = $auth->authenticate($_SERVER['HTTP_AUTHORIZATION'] ?? null);
        if ($agent !== null) {
            $stmt = $db->prepare('SELECT agent_id FROM agent_intents WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || (string) $row['agent_id'] !== (string) $agent['agent_id']) {
                jsonOut(['error' => 'Intent not found for this agent'], 404);
            }
        }
    } elseif (!empty($body['pending_tx_id'])) {
        $type = 'pending';
        $id = trim((string) $body['pending_tx_id']);
    } else {
        jsonOut(['error' => 'intent_id, pending_tx_id, or unlock_token required'], 400);
    }

    $verified = verifyPaid($db, $type, $id, $payTo, $price);
    if (empty($verified['ok'])) {
        jsonOut([
            'error' => $verified['error'] ?? 'Payment not verified',
            'status' => $verified['status'] ?? null,
        ], !empty($verified['status']) ? 402 : 403);
    }

    $token = mintUnlockToken($type, $id);
    jsonOut([
        'success' => true,
        'paid' => true,
        'unlock_token' => $token,
        'article' => $article,
    ]);
}

// GET|HEAD article — 402 unless paid
if (in_array($method, ['GET', 'HEAD'], true) && preg_match('#^/(?:agents/)?api/demo/article/?$#', $uri)) {
    $proof = extractPaymentProof($query);
    if ($proof !== null) {
        $db = dbConnect($root);
        $verified = verifyPaid($db, $proof['type'], $proof['id'], $payTo, $price);
        if (!empty($verified['ok'])) {
            $token = mintUnlockToken($proof['type'], $proof['id']);
            jsonOut([
                'success' => true,
                'paid' => true,
                'unlock_token' => $token,
                'article' => $article,
            ]);
        }
    }
    respond402($requirements);
}

jsonOut(['error' => 'Not found'], 404);
