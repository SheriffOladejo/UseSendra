<?php

declare(strict_types=1);

/**
 * Arc passkey wallet setup — register WebAuthn + Circle Modular Smart Account.
 * Custodial arc_address / encrypted_arc_private_key are left untouched.
 */

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config/bootstrap_env.php';
require __DIR__ . '/config/Database.php';

use App\Models\User;
use App\Services\PinConfirmTokenService;
use AptosV2\Bootstrap\PinConfirmBootstrap;
use AptosV2\Support\ArcAddress;
use AptosV2\Support\V2PinConfirmUrls;

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function jsonOut(array $payload, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function circleClientConfig(): array
{
    $clientKey = trim((string) ($_ENV['CIRCLE_CLIENT_KEY'] ?? getenv('CIRCLE_CLIENT_KEY') ?: ''));
    $clientUrl = trim((string) ($_ENV['CIRCLE_CLIENT_URL'] ?? getenv('CIRCLE_CLIENT_URL') ?: 'https://modular-sdk.circle.com/v1/rpc/w3s/buidl'));
    $chainPath = trim((string) ($_ENV['CIRCLE_MODULAR_CHAIN_PATH'] ?? getenv('CIRCLE_MODULAR_CHAIN_PATH') ?: 'arcTestnet'));

    return [
        'clientKey' => $clientKey,
        'clientUrl' => rtrim($clientUrl, '/'),
        'chainPath' => $chainPath !== '' ? $chainPath : 'arcTestnet',
    ];
}

[$db, $whatsapp] = PinConfirmBootstrap::boot();
$userModel = new User($db);
$waUrl = V2PinConfirmUrls::whatsappChatUrl();

$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$claims = $token !== '' ? PinConfirmTokenService::verify($token) : null;

if (isset($_GET['api']) && (string) $_GET['api'] === '1') {
    if ($claims === null || ($claims['mode'] ?? '') !== PinConfirmTokenService::MODE_ARC_PASSKEY) {
        jsonOut(['success' => false, 'error' => 'Invalid or expired link. Open a fresh setup link from WhatsApp.'], 401);
    }

    $phone = (string) $claims['phone'];
    $user = $userModel->findByPhone($phone);
    if (!$user) {
        jsonOut(['success' => false, 'error' => 'User not found for this link.'], 404);
    }

    $raw = file_get_contents('php://input') ?: '';
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        jsonOut(['success' => false, 'error' => 'Invalid JSON body'], 400);
    }

    $action = trim((string) ($body['action'] ?? 'save'));
    if ($action === 'status') {
        jsonOut([
            'success' => true,
            'phone' => $phone,
            'custodial_arc_address' => ArcAddress::fromUser($user),
            'arc_passkey_address' => ArcAddress::passkeyFromUser($user),
            'preferred_arc_wallet' => (string) ($user['preferred_arc_wallet'] ?? 'custodial'),
            'has_passkey' => ArcAddress::passkeyFromUser($user) !== null,
        ]);
    }

    if ($action !== 'save') {
        jsonOut(['success' => false, 'error' => 'Unknown action'], 400);
    }

    $address = ArcAddress::normalize((string) ($body['address'] ?? ''));
    if (!ArcAddress::isValid($address)) {
        jsonOut(['success' => false, 'error' => 'Invalid Arc passkey address'], 400);
    }

    $credential = $body['credential'] ?? null;
    if (!is_array($credential) || $credential === []) {
        jsonOut(['success' => false, 'error' => 'Missing passkey credential'], 400);
    }

    $credentialId = trim((string) (
        $body['credential_id']
        ?? $credential['id']
        ?? $credential['credentialId']
        ?? ''
    ));
    if ($credentialId === '') {
        jsonOut(['success' => false, 'error' => 'Missing credential id'], 400);
    }

    // Allow rotation (e.g. TEST→LIVE Circle client). Old Arc passkey address is abandoned.
    $existingPasskey = ArcAddress::passkeyFromUser($user);
    $rotating = $existingPasskey !== null && strcasecmp($existingPasskey, $address) !== 0;

    $other = null;
    try {
        $stmt = $db->prepare(
            'SELECT phone_number FROM users WHERE LOWER(arc_passkey_address) = LOWER(:addr) AND phone_number <> :phone LIMIT 1'
        );
        $stmt->execute(['addr' => $address, 'phone' => $phone]);
        $other = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        error_log('arc passkey uniqueness check failed: ' . $e->getMessage());
    }
    if (is_array($other)) {
        jsonOut(['success' => false, 'error' => 'This passkey wallet is already linked to another account.'], 409);
    }

    $credentialJson = json_encode($credential, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($credentialJson === false) {
        jsonOut(['success' => false, 'error' => 'Could not encode credential'], 500);
    }

    $ok = $userModel->update($phone, [
        'arc_passkey_address' => $address,
        'arc_passkey_credential_id' => $credentialId,
        'arc_passkey_credential_json' => $credentialJson,
        'arc_passkey_created_at' => date('Y-m-d H:i:s'),
        // Opt into passkey for Arc send/sell (PIN skipped). Custodial keys stay stored.
        'preferred_arc_wallet' => 'passkey',
    ]);

    if (!$ok) {
        jsonOut(['success' => false, 'error' => 'Failed to save passkey wallet'], 500);
    }

    $rotateNote = $rotating
        ? "\n\n⚠️ Previous Arc passkey address was replaced:\n`{$existingPasskey}`\nMove any funds from that address if needed."
        : "\n\nYour old custodial Arc wallet is unchanged.";
    $whatsapp->sendMessage(
        $phone,
        "✅ *Arc passkey ready*\n\n" .
        "Address:\n`{$address}`\n\n" .
        "Send & cash-out on Arc now use Face ID / fingerprint (no PIN)." .
        $rotateNote
    );

    jsonOut([
        'success' => true,
        'arc_passkey_address' => $address,
        'custodial_arc_address' => ArcAddress::fromUser($user),
        'preferred_arc_wallet' => 'passkey',
        'whatsapp_url' => $waUrl,
    ]);
}

// ─── HTML page ───────────────────────────────────────────────────────────────
header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate');

$circle = circleClientConfig();
$valid = $claims !== null && ($claims['mode'] ?? '') === PinConfirmTokenService::MODE_ARC_PASSKEY;
$phone = $valid ? (string) $claims['phone'] : '';
$user = ($valid && $phone !== '') ? $userModel->findByPhone($phone) : null;
$existingPasskey = is_array($user) ? ArcAddress::passkeyFromUser($user) : null;
$custodial = is_array($user) ? ArcAddress::fromUser($user) : null;
$configError = '';
if ($circle['clientKey'] === '') {
    $configError = 'Circle client key is not configured on the server.';
}

$setupJsVer = @filemtime(__DIR__ . '/../public/arc-passkey/setup.js') ?: time();
$pageConfig = [
    'token' => $token,
    'phone' => $phone,
    'valid' => $valid && is_array($user),
    'clientKey' => $circle['clientKey'],
    'clientUrl' => $circle['clientUrl'],
    'chainPath' => $circle['chainPath'],
    'existingPasskey' => $existingPasskey,
    'custodialArc' => $custodial,
    'whatsappUrl' => $waUrl,
    'apiUrl' => 'arc-passkey-setup.php?api=1&token=' . rawurlencode($token),
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#075E54">
    <title>Arc passkey · Sendra</title>
    <style>
        :root {
            --brand: #075E54;
            --brand-dark: #054c44;
            --accent: #25D366;
            --bg: #f4f7f6;
            --card: #ffffff;
            --text: #1a1a1a;
            --muted: #667085;
            --danger: #d92d20;
            --border: #e4e7ec;
            --shadow: 0 12px 40px rgba(7, 94, 84, 0.12);
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background: linear-gradient(160deg, #e8f5f0 0%, var(--bg) 45%, #eef2ff 100%);
            color: var(--text);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px 16px;
        }
        .card {
            width: 100%;
            max-width: 440px;
            background: var(--card);
            border-radius: 20px;
            box-shadow: var(--shadow);
            border: 1px solid var(--border);
            padding: 28px 24px 24px;
        }
        .brand { font-size: 13px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: var(--brand); margin: 0 0 8px; }
        h1 { margin: 0 0 8px; font-size: 1.45rem; line-height: 1.25; }
        p { margin: 0 0 14px; color: var(--muted); font-size: 0.95rem; line-height: 1.5; }
        .mono {
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 0.78rem;
            word-break: break-all;
            background: #f8faf9;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 10px 12px;
            color: var(--text);
        }
        .btn {
            display: block;
            width: 100%;
            border: 0;
            border-radius: 12px;
            padding: 14px 16px;
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            background: var(--brand);
            color: #fff;
            margin-top: 16px;
        }
        .btn:disabled { opacity: 0.55; cursor: not-allowed; }
        .btn.secondary { background: #fff; color: var(--brand); border: 1px solid var(--brand); }
        .btn.wa { background: var(--accent); margin-top: 10px; text-decoration: none; text-align: center; }
        .err { color: var(--danger); font-size: 0.9rem; margin-top: 12px; display: none; }
        .ok { color: var(--brand-dark); font-size: 0.95rem; margin-top: 12px; display: none; }
        .hint { font-size: 0.82rem; color: var(--muted); margin-top: 12px; }
        .status-wrap { margin-top: 14px; }
        .status-wrap[hidden] { display: none !important; }
        .progress { height: 6px; background: #e8eef0; border-radius: 999px; overflow: hidden; margin: 0 0 10px; }
        .progress[hidden] { display: none !important; }
        .progress-bar { height: 100%; width: 0%; background: linear-gradient(90deg, var(--brand), var(--accent)); border-radius: 999px; transition: width .35s ease; }
        .progress.indeterminate .progress-bar { width: 42%; transition: none; animation: sendra-progress-slide 1.15s ease-in-out infinite; }
        .progress.done .progress-bar { width: 100%; }
        @keyframes sendra-progress-slide { 0% { transform: translateX(-120%); } 100% { transform: translateX(260%); } }
        .status { font-size: 0.85rem; color: var(--muted); min-height: 1.2em; }
    </style>
</head>
<body>
<div class="card">
    <div class="brand">Sendra · Arc</div>
    <h1>Passkey wallet</h1>
    <?php
      $forceRotate = isset($_GET['rotate']) && (string) $_GET['rotate'] === '1';
      $showCreate = is_array($user) && $configError === '' && $valid
          && ($existingPasskey === null || $forceRotate);
    ?>
    <?php if ($configError !== ''): ?>
        <p><?= h($configError) ?></p>
    <?php elseif (!$valid || !is_array($user)): ?>
        <p>This setup link is invalid or expired. Request a new Arc passkey link from WhatsApp.</p>
        <a class="btn wa" href="<?= h($waUrl) ?>">Back to WhatsApp</a>
    <?php elseif ($existingPasskey !== null && !$forceRotate): ?>
        <p>Your Arc passkey wallet is already set up. Custodial Arc keys stay stored separately.</p>
        <p><strong>Passkey address</strong></p>
        <div class="mono"><?= h($existingPasskey) ?></div>
        <?php if ($custodial !== null): ?>
            <p style="margin-top:14px"><strong>Custodial address (unchanged)</strong></p>
            <div class="mono"><?= h($custodial) ?></div>
        <?php endif; ?>
        <p class="hint">Moving from Circle TEST→LIVE? You need a <strong>new</strong> Arc passkey (new Face ID credential).</p>
        <a class="btn" href="?token=<?= h(rawurlencode($token)) ?>&amp;rotate=1">Create new Arc passkey (LIVE)</a>
        <a class="btn wa" href="<?= h($waUrl) ?>">Back to WhatsApp</a>
    <?php elseif ($showCreate): ?>
        <p><?= $forceRotate
            ? 'Create a <strong>new</strong> Face ID / fingerprint passkey for Arc mainnet (LIVE). This replaces the old TEST-bound Arc passkey address.'
            : 'Create a Face ID / fingerprint passkey for Arc USDC. Sendra will not hold this private key. Your existing custodial Arc wallet stays in place.' ?></p>
        <?php if ($forceRotate && $existingPasskey !== null): ?>
            <p><strong>Current Arc passkey (will be replaced)</strong></p>
            <div class="mono"><?= h($existingPasskey) ?></div>
        <?php endif; ?>
        <?php if ($custodial !== null): ?>
            <p><strong>Current custodial Arc</strong></p>
            <div class="mono"><?= h($custodial) ?></div>
        <?php endif; ?>
        <button class="btn" id="create-btn" type="button">Create Arc passkey</button>
        <div class="status-wrap" id="status-wrap" hidden>
          <div class="progress indeterminate" id="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-label="Setup progress" hidden>
            <div class="progress-bar" id="progress-bar"></div>
          </div>
          <div class="status" id="status" aria-live="polite"></div>
        </div>
        <div class="err" id="err"></div>
        <div class="ok" id="ok"></div>
        <div class="mono" id="new-addr" style="display:none;margin-top:12px"></div>
        <a class="btn wa" id="wa-btn" href="<?= h($waUrl) ?>" style="display:none">Back to WhatsApp</a>
        <p class="hint">Open this page in <strong>Safari</strong> (iPhone) or <strong>Chrome</strong> — not WhatsApp, Google, or Instagram’s in-app browser. Face ID / passkeys are blocked there.<br>Domain: usesendra.com · Network: <?= h($circle['chainPath']) ?> · build <?= (int) $setupJsVer ?></p>
    <?php endif; ?>
</div>
<?php if ($showCreate): ?>
<script type="module">
import '/arc-passkey/setup.js?v=<?= (int) $setupJsVer ?>';

const cfg = <?= json_encode($pageConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const statusWrap = document.getElementById('status-wrap');
const statusEl = document.getElementById('status');
const progressEl = document.getElementById('progress');
const progressBar = document.getElementById('progress-bar');
const errEl = document.getElementById('err');
const okEl = document.getElementById('ok');
const btn = document.getElementById('create-btn');
const addrEl = document.getElementById('new-addr');
const waBtn = document.getElementById('wa-btn');

function setStatus(msg) {
  const m = msg || '';
  statusEl.textContent = m;
  if (!m) {
    if (statusWrap) statusWrap.hidden = true;
    return;
  }
  if (statusWrap) statusWrap.hidden = false;
  if (!progressEl || !progressBar) return;
  progressEl.hidden = false;
  if (/saving/i.test(m)) {
    progressEl.classList.remove('indeterminate', 'done');
    progressBar.style.width = '70%';
  } else {
    progressEl.classList.add('indeterminate');
    progressEl.classList.remove('done');
    progressBar.style.width = '42%';
  }
}
function setErr(msg) {
  errEl.style.display = msg ? 'block' : 'none';
  errEl.textContent = msg || '';
}
function setOk(msg) {
  okEl.style.display = msg ? 'block' : 'none';
  okEl.textContent = msg || '';
}

btn?.addEventListener('click', async () => {
  setErr('');
  setOk('');
  btn.disabled = true;
  try {
    setStatus('Create your passkey (Face ID / fingerprint)…');
    const { address, credential, credentialId } = await window.SendraArcPasskey.createArcPasskeyWallet(cfg);

    setStatus('Saving wallet to Sendra…');
    const res = await fetch(cfg.apiUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({
        action: 'save',
        address,
        credential_id: credentialId,
        credential,
      }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) {
      throw new Error(data.error || ('Save failed (' + res.status + ')'));
    }

    setStatus('');
    setOk('Arc passkey wallet created. Custodial wallet unchanged.');
    addrEl.style.display = 'block';
    addrEl.textContent = data.arc_passkey_address || address;
    waBtn.style.display = 'block';
    btn.style.display = 'none';
  } catch (e) {
    console.error(e);
    setStatus('');
    setErr(e?.message || String(e));
    btn.disabled = false;
  }
});
</script>
<?php endif; ?>
</body>
</html>
