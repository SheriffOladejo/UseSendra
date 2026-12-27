<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config/bootstrap_env.php';
require __DIR__ . '/config/Database.php';

use App\Models\User;
use App\Services\Agent\AgentDashboardSession;
use App\Services\Agent\AgentOwnerService;
use App\Services\Agent\AgentPasskeyAssert;
use App\Services\PinConfirmTokenService;
use AptosV2\Bootstrap\PinConfirmBootstrap;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\StellarPasskeyUrls;

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function jsonOut(array $payload, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

[$db] = PinConfirmBootstrap::boot();
$users = new User($db);
$owner = new AgentOwnerService($db, $users, new PendingTransactionRepository($db));

$token = trim((string) ($_GET['token'] ?? ''));
$claims = $token !== '' ? PinConfirmTokenService::verify($token) : null;
$valid = $claims !== null && ($claims['mode'] ?? '') === PinConfirmTokenService::MODE_AGENT_PASSKEY_ACTION;
$phone = $valid ? (string) $claims['phone'] : '';
$actionId = $valid ? (string) ($claims['pending_id'] ?? '') : '';
$user = ($valid && $phone !== '') ? $users->findByPhone($phone) : null;
$agentId = str_starts_with($actionId, 'enable_') ? substr($actionId, 7) : '';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (isset($_GET['api']) && (string) $_GET['api'] === '1') {
    if (!$valid || !is_array($user) || $agentId === '' || !StellarPasskeyUrls::userHasPasskey($user)) {
        jsonOut(['success' => false, 'error' => 'This link is invalid or expired.'], 401);
    }
    $raw = file_get_contents('php://input') ?: '';
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        jsonOut(['success' => false, 'error' => 'Invalid JSON'], 400);
    }
    $action = (string) ($body['action'] ?? 'challenge');
    if ($action === 'challenge') {
        $challenge = AgentPasskeyAssert::newChallenge();
        $_SESSION['agent_action_challenge'] = $challenge;
        jsonOut([
            'success' => true,
            'challenge' => $challenge,
            'credentialId' => (string) ($user['stellar_passkey_credential_id'] ?? ''),
            'rpId' => 'usesendra.com',
        ]);
    }
    if ($action === 'confirm') {
        $challenge = (string) ($_SESSION['agent_action_challenge'] ?? '');
        $assertion = is_array($body['assertion'] ?? null) ? $body['assertion'] : [];
        if ($challenge === '' || !AgentPasskeyAssert::verify($user, $challenge, $assertion)) {
            jsonOut(['success' => false, 'error' => 'Passkey authentication failed.'], 403);
        }
        unset($_SESSION['agent_action_challenge']);
        try {
            $owner->completeEnableAutonomous($phone, $agentId);
        } catch (\Throwable $e) {
            jsonOut(['success' => false, 'error' => $e->getMessage()], 400);
        }
        AgentDashboardSession::issue($phone);
        jsonOut(['success' => true]);
    }
    jsonOut(['success' => false, 'error' => 'Unknown action'], 400);
}

header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
$ok = $valid && is_array($user) && $agentId !== '' && StellarPasskeyUrls::userHasPasskey($user);
$waUrl = PinConfirmTokenService::whatsappChatUrl();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Enable autonomous · Sendra</title>
    <style>
        :root { --brand:#075E54; --bg:#f4f7f6; --muted:#667085; --danger:#d92d20; --border:#e4e7ec; }
        body { margin:0; min-height:100vh; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
            background:linear-gradient(160deg,#e8f5f0 0%,var(--bg) 45%,#eef2ff 100%); display:flex; align-items:center; justify-content:center; padding:24px 16px; }
        .card { width:100%; max-width:420px; background:#fff; border-radius:20px; border:1px solid var(--border); padding:28px 24px; }
        .brand { font-size:13px; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--brand); }
        p { color:var(--muted); line-height:1.5; }
        .btn { display:block; width:100%; border:0; border-radius:12px; padding:14px; font-weight:600; cursor:pointer; background:var(--brand); color:#fff; margin-top:16px; text-align:center; text-decoration:none; }
        .err { color:var(--danger); }
        a { color:var(--brand); }
    </style>
</head>
<body>
<div class="card">
    <div class="brand">Sendra · Agents</div>
    <h1>Enable autonomous</h1>
    <?php if (!$ok): ?>
        <p>This link is invalid or expired.</p>
        <a class="btn" href="<?= h($waUrl) ?>">Back to WhatsApp</a>
    <?php else: ?>
        <p>Face ID provisions this agent’s Stellar wallet and lets it pay approved merchants within your limits, without a confirm on every payment.</p>
        <div class="err" id="err"></div>
        <p id="ok" hidden>Autonomous mode is on. Fund the agent wallet from the dashboard before Claude can spend.</p>
        <button class="btn" id="go">Authenticate</button>
        <p><a href="/agent-dashboard.php">Back to dashboard</a></p>
    <?php endif; ?>
</div>
<?php if ($ok): ?>
<script>
const token = <?= json_encode($token) ?>;
document.getElementById('go').onclick = async () => {
  const errEl = document.getElementById('err');
  errEl.textContent = '';
  try {
    const ch = await fetch('agent-passkey-action.php?api=1&token=' + encodeURIComponent(token), {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'challenge' }),
    }).then(r => r.json());
    if (!ch.success) throw new Error(ch.error || 'Challenge failed');
    const cred = await navigator.credentials.get({
      publicKey: {
        challenge: b64ToBuf(ch.challenge),
        rpId: ch.rpId,
        allowCredentials: [{ type: 'public-key', id: b64ToBuf(ch.credentialId) }],
        userVerification: 'required',
        timeout: 60000,
      },
    });
    const assertion = {
      id: cred.id,
      clientDataJSON: bufToBuf64(cred.response.clientDataJSON),
    };
    const done = await fetch('agent-passkey-action.php?api=1&token=' + encodeURIComponent(token), {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'confirm', assertion }),
    }).then(r => r.json());
    if (!done.success) throw new Error(done.error || 'Could not enable autonomous');
    document.getElementById('go').style.display = 'none';
    document.getElementById('ok').hidden = false;
  } catch (e) {
    errEl.textContent = e.message || String(e);
  }
};
function b64ToBuf(s) {
  s = String(s).replace(/-/g, '+').replace(/_/g, '/');
  while (s.length % 4) s += '=';
  const bin = atob(s);
  const buf = new Uint8Array(bin.length);
  for (let i = 0; i < bin.length; i++) buf[i] = bin.charCodeAt(i);
  return buf.buffer;
}
function bufToBuf64(buf) {
  const bytes = new Uint8Array(buf);
  let s = '';
  for (const b of bytes) s += String.fromCharCode(b);
  return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
}
</script>
<?php endif; ?>
</body>
</html>
