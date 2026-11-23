<?php

declare(strict_types=1);

/**
 * Unified passkey setup — Arc (Circle Register) as root, then Aptos + Stellar from same credential.
 */

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config/bootstrap_env.php';
require __DIR__ . '/config/Database.php';

use App\Models\User;
use App\Services\NoditWebhookService;
use App\Services\PinConfirmTokenService;
use AptosV2\Bootstrap\PinConfirmBootstrap;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\AptosAddress;
use AptosV2\Support\ArcAddress;
use AptosV2\Support\CustodialMigration;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarPasskeyUrls;
use AptosV2\Support\StellarReceive;
use AptosV2\Support\UnifiedPasskeyUrls;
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
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
$pendingTx = new PendingTransactionRepository($db);
$waUrl = V2PinConfirmUrls::whatsappChatUrl();
$kitCfg = StellarPasskeyUrls::clientConfig();
$circle = circleClientConfig();

$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$claims = $token !== '' ? PinConfirmTokenService::verify($token) : null;

$unifiedModes = [
    PinConfirmTokenService::MODE_UNIFIED_PASSKEY,
    PinConfirmTokenService::MODE_UNIFIED_PASSKEY_MIGRATE,
];

if (isset($_GET['api']) && (string) $_GET['api'] === '1') {
    if ($claims === null || !in_array((string) ($claims['mode'] ?? ''), $unifiedModes, true)) {
        jsonOut(['success' => false, 'error' => 'Invalid or expired link. Open a fresh setup link from WhatsApp.'], 401);
    }
    $isMigrateMode = ((string) ($claims['mode'] ?? '')) === PinConfirmTokenService::MODE_UNIFIED_PASSKEY_MIGRATE;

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
            'aptos_passkey_address' => AptosAddress::passkeyFromUser($user),
            'arc_passkey_address' => ArcAddress::passkeyFromUser($user),
            'stellar_passkey_address' => StellarAddress::passkeyFromUser($user),
            'has_all' => UnifiedPasskeyUrls::userHasAllPasskeys($user),
        ]);
    }

    if ($action !== 'save') {
        jsonOut(['success' => false, 'error' => 'Unknown action'], 400);
    }

    $credentialId = trim((string) ($body['credential_id'] ?? ''));
    if ($credentialId === '') {
        jsonOut(['success' => false, 'error' => 'Missing credential id'], 400);
    }

    $arcAddr = trim((string) ($body['arc_address'] ?? ''));
    $aptosAddr = trim((string) ($body['aptos_address'] ?? ''));
    $stellarAddr = StellarAddress::normalize((string) ($body['stellar_address'] ?? ''));

    if ($arcAddr === '' || !preg_match('/^0x[a-fA-F0-9]{40}$/', $arcAddr)) {
        jsonOut(['success' => false, 'error' => 'Invalid Arc passkey address'], 400);
    }
    if ($aptosAddr === '' || !preg_match('/^0x[a-fA-F0-9]{64}$/i', $aptosAddr)) {
        jsonOut(['success' => false, 'error' => 'Invalid Aptos passkey address'], 400);
    }
    if ($stellarAddr === '' || !StellarAddress::isContract($stellarAddr)) {
        jsonOut(['success' => false, 'error' => 'Invalid Stellar passkey C-address'], 400);
    }

    $arcCred = $body['arc_credential'] ?? null;
    $aptosCred = $body['aptos_credential'] ?? null;
    $stellarCred = $body['stellar_credential'] ?? null;
    if (!is_array($arcCred) || !is_array($aptosCred) || !is_array($stellarCred)) {
        jsonOut(['success' => false, 'error' => 'Missing passkey credential payloads'], 400);
    }

    $existingArc = ArcAddress::passkeyFromUser($user);
    if ($existingArc !== null && strcasecmp($existingArc, $arcAddr) !== 0) {
        jsonOut(['success' => false, 'error' => 'This account already has a different Arc passkey wallet.'], 409);
    }
    $existingAptos = AptosAddress::passkeyFromUser($user);
    if ($existingAptos !== null && strcasecmp($existingAptos, $aptosAddr) !== 0) {
        jsonOut(['success' => false, 'error' => 'This account already has a different Aptos passkey wallet.'], 409);
    }
    $existingStellar = StellarAddress::passkeyFromUser($user);
    if ($existingStellar !== null && $existingStellar !== $stellarAddr) {
        jsonOut(['success' => false, 'error' => 'This account already has a different Stellar passkey wallet.'], 409);
    }

    $now = date('Y-m-d H:i:s');
    $arcJson = json_encode($arcCred, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $aptosJson = json_encode($aptosCred, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $stellarJson = json_encode($stellarCred, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($arcJson === false || $aptosJson === false || $stellarJson === false) {
        jsonOut(['success' => false, 'error' => 'Could not encode credentials'], 500);
    }

    // Migration mode: save passkeys but keep preferred_* = custodial until PIN fund sweep.
    // Opt-in mode: flip preferred_* immediately (existing behaviour).
    $update = [
        'arc_passkey_address' => $arcAddr,
        'arc_passkey_credential_id' => $credentialId,
        'arc_passkey_credential_json' => $arcJson,
        'arc_passkey_created_at' => $now,
        'aptos_passkey_address' => $aptosAddr,
        'aptos_passkey_credential_id' => $credentialId,
        'aptos_passkey_credential_json' => $aptosJson,
        'aptos_passkey_created_at' => $now,
        'stellar_passkey_address' => $stellarAddr,
        'stellar_passkey_credential_id' => $credentialId,
        'stellar_passkey_credential_json' => $stellarJson,
        'stellar_passkey_created_at' => $now,
    ];
    if (!$isMigrateMode) {
        $update['preferred_arc_wallet'] = 'passkey';
        $update['preferred_aptos_wallet'] = 'passkey';
        $update['preferred_stellar_wallet'] = 'passkey';
    }

    $ok = $userModel->update($phone, $update);
    if (!$ok) {
        jsonOut(['success' => false, 'error' => 'Failed to save passkey wallets'], 500);
    }

    // Deposit indexing + Stellar memo for CEX-style receive
    try {
        $nodit = new NoditWebhookService();
        if ($nodit->isConfigured()) {
            $subs = $nodit->registerWalletDeposits($aptosAddr, $phone);
            if ($subs !== null) {
                $userModel->update($phone, [
                    'nodit_webhook_subscriptions' => json_encode($subs),
                ]);
            }
        }
    } catch (\Throwable $e) {
        error_log('unified passkey Nodit register failed: ' . $e->getMessage());
    }
    try {
        $fresh = $userModel->findByPhone($phone);
        if (is_array($fresh)) {
            StellarReceive::assignMemo($userModel, $phone, $fresh);
        }
    } catch (\Throwable $e) {
        error_log('unified passkey stellar memo assign failed: ' . $e->getMessage());
    }

    $fresh = $userModel->findByPhone($phone);
    $userAfter = is_array($fresh) ? $fresh : $user;

    if ($isMigrateMode) {
        // Custodial keys are left intact; next step is PIN-gated fund sweep.
        CustodialMigration::markPasskeysCreated($userModel, $phone);
        $fresh = $userModel->findByPhone($phone);
        $userAfter = is_array($fresh) ? $fresh : $userAfter;
        CustodialMigration::promptEnterPin($whatsapp, $userModel, $pendingTx, $phone, $userAfter);
    } else {
        $whatsapp->sendMessage(
            $phone,
            "✅ *Passkey wallets ready*\n\n" .
            "*Aptos*\n`{$aptosAddr}`\n\n" .
            "*Arc*\n`{$arcAddr}`\n\n" .
            "*Stellar*\n`{$stellarAddr}`\n\n" .
            "Send & cash-out now use Face ID / fingerprint (no PIN).\n\n" .
            "Type *opt out passkey* anytime to switch back to PIN wallets."
        );
    }

    jsonOut([
        'success' => true,
        'migrate' => $isMigrateMode,
        'aptos_passkey_address' => $aptosAddr,
        'arc_passkey_address' => $arcAddr,
        'stellar_passkey_address' => $stellarAddr,
        'whatsapp_url' => $waUrl,
    ]);
}

header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate');

$valid = $claims !== null && in_array((string) ($claims['mode'] ?? ''), $unifiedModes, true);
$isMigratePage = $valid && ((string) ($claims['mode'] ?? '')) === PinConfirmTokenService::MODE_UNIFIED_PASSKEY_MIGRATE;
$phone = $valid ? (string) $claims['phone'] : '';
$user = ($valid && $phone !== '') ? $userModel->findByPhone($phone) : null;
$hasAll = is_array($user) && UnifiedPasskeyUrls::userHasAllPasskeys($user);
$configError = $circle['clientKey'] === '' ? 'Circle client key is not configured on the server.' : '';

$base = V2PinConfirmUrls::publicBaseUrl();
$relayerUrl = rtrim($base, '/') . '/stellar-passkey-relayer.php?token=' . rawurlencode($token);
$setupJsVer = @filemtime(__DIR__ . '/../public/unified-passkey/setup.js') ?: time();

$pageConfig = array_merge($kitCfg, [
    'token' => $token,
    'phone' => $phone,
    'valid' => $valid && is_array($user) && $configError === '',
    'hasAll' => $hasAll,
    'clientKey' => $circle['clientKey'],
    'clientUrl' => $circle['clientUrl'],
    'chainPath' => $circle['chainPath'],
    'whatsappUrl' => $waUrl,
    'relayerUrl' => $relayerUrl,
    'rpId' => 'usesendra.com',
    'rpName' => 'Sendra',
    'apiUrl' => 'unified-passkey-setup.php?api=1&token=' . rawurlencode($token),
    'aptosPasskey' => is_array($user) ? AptosAddress::passkeyFromUser($user) : null,
    'arcPasskey' => is_array($user) ? ArcAddress::passkeyFromUser($user) : null,
    'stellarPasskey' => is_array($user) ? StellarAddress::passkeyFromUser($user) : null,
]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />
  <meta name="theme-color" content="#075E54" />
  <title><?= $isMigratePage ? 'Migrate wallets' : 'Passkeys' ?> · Sendra</title>
  <style>
    :root { --brand:#075E54; --accent:#25D366; --bg:#f4f7f6; --card:#fff; --text:#1a1a1a; --muted:#667085; --danger:#d92d20; --border:#e4e7ec; --shadow:0 12px 40px rgba(7,94,84,.12); }
    * { box-sizing:border-box; }
    body { margin:0; min-height:100vh; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; background:linear-gradient(160deg,#e8f5f0 0%,var(--bg) 45%,#eef2ff 100%); color:var(--text); display:flex; align-items:center; justify-content:center; padding:24px 16px; }
    .card { width:100%; max-width:440px; background:var(--card); border-radius:20px; box-shadow:var(--shadow); border:1px solid var(--border); padding:28px 24px 24px; }
    .brand { font-size:13px; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--brand); margin:0 0 8px; }
    h1 { margin:0 0 8px; font-size:1.45rem; line-height:1.25; }
    p { margin:0 0 14px; color:var(--muted); font-size:.95rem; line-height:1.5; }
    .mono { font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace; font-size:.75rem; word-break:break-all; background:#f8faf9; border:1px solid var(--border); border-radius:10px; padding:10px 12px; margin:8px 0; }
    .btn { display:block; width:100%; border:0; border-radius:12px; padding:14px 16px; font-size:1rem; font-weight:600; cursor:pointer; background:var(--brand); color:#fff; margin-top:16px; text-decoration:none; text-align:center; }
    .btn:disabled { opacity:.55; cursor:not-allowed; }
    .btn.wa { background:var(--accent); margin-top:10px; }
    .err { color:var(--danger); font-size:.9rem; margin-top:12px; display:none; white-space:pre-wrap; }
    .status { color:var(--muted); font-size:.9rem; margin-top:10px; min-height:1.2em; }
    .ok { color:#067647; font-weight:600; }
    .hint { font-size:.8rem; color:var(--muted); margin-top:14px; }
  </style>
</head>
<body>
<div class="card">
  <div class="brand">Sendra</div>
  <h1><?= $isMigratePage ? 'Migrate to self-custodial' : 'Passkey wallets' ?></h1>
  <?php if ($configError !== ''): ?>
    <p class="err" style="display:block"><?= h($configError) ?></p>
  <?php elseif (!$valid || !is_array($user)): ?>
    <p>This setup link is invalid or expired. Start a send or cash-out in WhatsApp for a fresh <strong>Migrate</strong> link<?= $isMigratePage ? '' : ', or type <strong>opt in passkey</strong>' ?>.</p>
    <a class="btn wa" href="<?= h($waUrl) ?>">Back to WhatsApp</a>
  <?php elseif ($hasAll): ?>
    <p class="ok">Your Aptos, Stellar, and Arc passkey wallets are already set up.</p>
    <div class="mono">Aptos: <?= h((string) AptosAddress::passkeyFromUser($user)) ?></div>
    <div class="mono">Arc: <?= h((string) ArcAddress::passkeyFromUser($user)) ?></div>
    <div class="mono">Stellar: <?= h((string) StellarAddress::passkeyFromUser($user)) ?></div>
    <?php if ($isMigratePage): ?>
      <p>Return to WhatsApp and tap <strong>Enter PIN</strong> to move your funds. Custodial keys stay on file.</p>
    <?php endif; ?>
    <a class="btn wa" href="<?= h($waUrl) ?>">Back to WhatsApp</a>
  <?php else: ?>
    <p><?= $isMigratePage
      ? 'Create new self-custodial wallets with one Face ID / fingerprint. After this, WhatsApp will ask for your PIN to move funds. Your old keys are not deleted.'
      : 'One Face ID / fingerprint creates passkey wallets on <strong>Aptos, Stellar &amp; Arc</strong>. Sendra does not hold this private key.' ?></p>
    <button class="btn" id="create-btn" type="button"><?= $isMigratePage ? 'Create &amp; continue' : 'Create passkeys' ?></button>
    <div class="status" id="status"></div>
    <div class="err" id="err"></div>
    <div id="done" style="display:none">
      <p class="ok"><?= $isMigratePage ? 'Wallets ready. Return to WhatsApp to enter your PIN and finish migration.' : 'All set. Custodial wallets unchanged.' ?></p>
      <div class="mono" id="addrs"></div>
      <a class="btn wa" id="wa-btn" href="<?= h($waUrl) ?>">Back to WhatsApp</a>
    </div>
    <p class="hint">Open in Safari (iPhone) or Chrome — not WhatsApp’s in-app browser.</p>
  <?php endif; ?>
</div>
<?php if ($valid && is_array($user) && !$hasAll && $configError === ''): ?>
<script type="module">
import '/unified-passkey/setup.js?v=<?= (int) $setupJsVer ?>';

const cfg = <?= json_encode($pageConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const btn = document.getElementById('create-btn');
const statusEl = document.getElementById('status');
const errEl = document.getElementById('err');

function setStatus(m) { statusEl.textContent = m || ''; }
function setErr(m) { errEl.style.display = m ? 'block' : 'none'; errEl.textContent = m || ''; }

btn.onclick = async () => {
  btn.disabled = true;
  setErr('');
  try {
    const result = await window.SendraUnifiedPasskey.createUnifiedPasskeyWallets(cfg, setStatus);
    setStatus('Saving…');
    const res = await fetch(cfg.apiUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action: 'save',
        credential_id: result.credentialId,
        arc_address: result.arc.address,
        aptos_address: result.aptos.address,
        stellar_address: result.stellar?.address || '',
        arc_credential: result.arc.credential,
        aptos_credential: result.aptos.credential,
        stellar_credential: result.stellar?.credential || null,
      }),
    });
    const data = await res.json();
    if (!data.success) throw new Error(data.error || 'Save failed');
    btn.style.display = 'none';
    document.getElementById('done').style.display = 'block';
    document.getElementById('addrs').textContent =
      `Aptos: ${data.aptos_passkey_address}\nArc: ${data.arc_passkey_address}\nStellar: ${data.stellar_passkey_address}`;
    if (data.whatsapp_url) document.getElementById('wa-btn').href = data.whatsapp_url;
    setStatus('');
  } catch (e) {
    setErr(String(e?.message || e));
    setStatus('');
    btn.disabled = false;
  }
};
</script>
<?php endif; ?>
</body>
</html>
