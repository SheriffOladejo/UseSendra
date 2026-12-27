<?php

declare(strict_types=1);

/**
 * Confirm Aptos send/offramp by signing with a native WebAuthn passkey (SmoothSend fee-payer).
 */

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config/bootstrap_env.php';
require __DIR__ . '/config/Database.php';

use App\Models\User;
use App\Services\PinConfirmTokenService;
use App\Services\SendraDayaAptosService;
use AptosV2\Bootstrap\PinConfirmBootstrap;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Persistence\TransactionHistoryRepository;
use AptosV2\Services\Sell\CentiivOfframpOrderService;
use AptosV2\Services\Sell\DayaOfframpExecutionService;
use AptosV2\Services\Sell\OneClickOfframpExecutionService;
use AptosV2\Services\Sell\OneClickOfframpSetupService;
use AptosV2\Services\Sell\SellIntermediaryPool;
use AptosV2\Support\AptosAddress;
use AptosV2\Support\AptosPasskeyUrls;
use AptosV2\Support\AptosServiceClient;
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

[$db, $whatsapp] = (static function () {
    [$db, $whatsapp] = PinConfirmBootstrap::boot();

    return [$db, $whatsapp];
})();

$userModel = new User($db);
$pendingTx = new PendingTransactionRepository($db);
$txHistory = new TransactionHistoryRepository($db);
$waUrl = V2PinConfirmUrls::whatsappChatUrl();
$kitCfg = AptosPasskeyUrls::clientConfig();

$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$claims = $token !== '' ? PinConfirmTokenService::verify($token) : null;

if (isset($_GET['api']) && (string) $_GET['api'] === '1') {
    if ($claims === null || ($claims['mode'] ?? '') !== PinConfirmTokenService::MODE_APTOS_PASSKEY_CONFIRM) {
        jsonOut(['success' => false, 'error' => 'Invalid or expired confirm link.'], 401);
    }

    $phone = (string) $claims['phone'];
    $pendingId = (string) ($claims['pending_id'] ?? '');
    $user = $userModel->findByPhone($phone);
    if (!$user || !AptosPasskeyUrls::userHasPasskey($user)) {
        jsonOut(['success' => false, 'error' => 'Aptos passkey wallet not set up for this account.'], 400);
    }

    $pending = $pendingId !== '' ? $pendingTx->findById($pendingId) : null;
    if ($pending === null || (string) ($pending['user_phone'] ?? '') !== $phone) {
        jsonOut(['success' => false, 'error' => 'Pending transaction not found.'], 404);
    }

    $raw = file_get_contents('php://input') ?: '';
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        jsonOut(['success' => false, 'error' => 'Invalid JSON'], 400);
    }

    $action = trim((string) ($body['action'] ?? ''));
    $meta = $pendingTx->decodeMeta($pending);
    $status = (string) ($pending['status'] ?? '');
    $relayerUrl = AptosPasskeyUrls::relayerUrl($token);

    if ($action === 'context') {
        $txType = (string) ($pending['tx_type'] ?? '');
        $kind = (string) ($meta['kind'] ?? '');
        $recipient = trim((string) ($pending['recipient_address'] ?? ''));
        $sender = AptosAddress::passkeyFromUser($user);
        $isOneClick = $txType === 'offramp_oneclick_centiiv'
            || $kind === 'oneclick_centiiv_offramp'
            || (!empty($meta['needs_aptos_passkey_sign']) && $kind === 'oneclick_centiiv_offramp');
        $isDaya = $txType === 'offramp_daya_aptos'
            || $kind === 'daya_aptos_offramp';

        // Preferred-passkey Aptos sell: open 1Click/Daya deposit here (no PIN).
        // Aptos transfer recipient must be the Aptos deposit — never Centiiv's Stellar pay-in.
        if ($isOneClick || (!empty($meta['needs_aptos_passkey_sign']) && !$isDaya && str_contains($txType, 'oneclick'))) {
            $pool = new SellIntermediaryPool();
            $oneClickOfframp = new OneClickOfframpExecutionService(
                $userModel,
                $whatsapp,
                $pendingTx,
                $txHistory,
                new OneClickOfframpSetupService($pool, new CentiivOfframpOrderService($pool)),
                new AptosServiceClient()
            );
            $prepared = $oneClickOfframp->prepareForPasskey($phone, $user, $pending);
            if (empty($prepared['success'])) {
                jsonOut([
                    'success' => false,
                    'error' => (string) ($prepared['error'] ?? 'Could not open payout order.'),
                ], 400);
            }
            $recipient = (string) ($prepared['payin'] ?? '');
            if (!empty($prepared['sender'])) {
                $sender = (string) $prepared['sender'];
            }
            $pending = $pendingTx->findById($pendingId) ?? $pending;
            $meta = $pendingTx->decodeMeta($pending);
        } elseif ($isDaya || (!empty($meta['needs_aptos_passkey_sign']) && $kind === 'daya_aptos_offramp')) {
            $dayaOfframp = new DayaOfframpExecutionService(
                $userModel,
                $whatsapp,
                $pendingTx,
                $txHistory,
                new AptosServiceClient(),
                new SendraDayaAptosService()
            );
            $prepared = $dayaOfframp->preparePayin($phone, $user, $pending);
            if (empty($prepared['success'])) {
                jsonOut([
                    'success' => false,
                    'error' => (string) ($prepared['error'] ?? 'Could not open payout funding account.'),
                ], 400);
            }
            $recipient = (string) ($prepared['payin'] ?? '');
            if (!empty($prepared['sender'])) {
                $sender = (string) $prepared['sender'];
            }
            $pending = $pendingTx->findById($pendingId) ?? $pending;
            $meta = $pendingTx->decodeMeta($pending);
        } elseif (!empty($meta['oneclick_deposit_address'])) {
            $recipient = trim((string) $meta['oneclick_deposit_address']);
        } elseif (!empty($meta['daya_deposit_address'])) {
            $recipient = trim((string) $meta['daya_deposit_address']);
        }

        $currency = strtoupper((string) ($pending['currency'] ?? 'USDC'));
        if ($currency === 'USDT0') {
            $currency = 'USDT';
        }

        $credential = json_decode((string) ($user['aptos_passkey_credential_json'] ?? ''), true);
        if (!is_array($credential)) {
            jsonOut(['success' => false, 'error' => 'Stored passkey credential is invalid. Re-run passkey setup.'], 500);
        }
        $publicKeyHex = (string) ($credential['publicKey']['hex'] ?? '');
        if ($publicKeyHex === '') {
            jsonOut(['success' => false, 'error' => 'Stored passkey public key missing. Re-run passkey setup.'], 500);
        }

        jsonOut(array_merge($kitCfg, [
            'success' => true,
            'phone' => $phone,
            'pending_id' => $pendingId,
            'amount' => (string) ($pending['amount'] ?? ''),
            'currency' => $currency,
            'recipient' => $recipient,
            'sender' => $sender,
            'credentialId' => (string) ($user['aptos_passkey_credential_id'] ?? ''),
            'publicKeyHex' => $publicKeyHex,
            'credential' => $credential,
            'tx_type' => $txType,
            'kind' => (string) ($meta['kind'] ?? ''),
            'status' => $status,
            'already_done' => in_array($status, ['confirmed', 'failed', 'cancelled', 'expired'], true)
                || !empty($meta['aptos_passkey_signed'])
                || trim((string) ($pending['tx_hash'] ?? '')) !== '',
            'tx_hash' => (string) ($pending['tx_hash'] ?? ''),
            'relayerUrl' => $relayerUrl,
            'assetMetadata' => AptosPasskeyUrls::metadataForCurrency($currency, $kitCfg),
            'rpId' => 'usesendra.com',
            'rpName' => 'Sendra',
            'whatsapp_url' => $waUrl,
        ]));
    }

    if ($action === 'complete') {
        if (in_array($status, ['confirmed'], true)) {
            jsonOut([
                'success' => true,
                'already' => true,
                'tx_hash' => (string) ($pending['tx_hash'] ?? ''),
                'whatsapp_url' => $waUrl,
            ]);
        }

        $hash = trim((string) ($body['tx_hash'] ?? $body['hash'] ?? ''));
        if ($hash === '') {
            jsonOut(['success' => false, 'error' => 'Missing tx_hash'], 400);
        }

        if ($status === 'pending' && empty($meta['pin_claimed'])) {
            if (!$pendingTx->claimForExecution($pendingId)) {
                $fresh = $pendingTx->findById($pendingId);
                if ($fresh && (string) ($fresh['status'] ?? '') === 'confirmed') {
                    jsonOut([
                        'success' => true,
                        'already' => true,
                        'tx_hash' => (string) ($fresh['tx_hash'] ?? $hash),
                        'whatsapp_url' => $waUrl,
                    ]);
                }
                jsonOut(['success' => false, 'error' => 'Could not claim transaction (already processing).'], 409);
            }
        }

        $net = $kitCfg['network'] === 'TESTNET' ? 'testnet' : null;
        $explorer = 'https://explorer.aptoslabs.com/txn/' . $hash . ($net ? ('?network=' . $net) : '');
        $asset = strtoupper((string) ($pending['currency'] ?? 'USDC'));
        if ($asset === 'USDT0') {
            $asset = 'USDT';
        }

        $txType = (string) ($pending['tx_type'] ?? '');
        $kind = (string) ($meta['kind'] ?? '');
        $isOneClick = $txType === 'offramp_oneclick_centiiv' || $kind === 'oneclick_centiiv_offramp';
        $isDaya = $txType === 'offramp_daya_aptos' || $kind === 'daya_aptos_offramp';

        if ($isOneClick) {
            $pool = new SellIntermediaryPool();
            $oneClickOfframp = new OneClickOfframpExecutionService(
                $userModel,
                $whatsapp,
                $pendingTx,
                $txHistory,
                new OneClickOfframpSetupService($pool, new CentiivOfframpOrderService($pool)),
                new AptosServiceClient()
            );
            $done = $oneClickOfframp->completePasskeyDeposit($phone, $user, $pending, $hash);
            if (empty($done['success'])) {
                jsonOut(['success' => false, 'error' => (string) ($done['error'] ?? 'Could not finalize payout.')], 500);
            }
            $msg = "✅ *Aptos payout sent*\n\nDebited *{$pending['amount']} {$asset}* on Aptos.\nYou'll get a bank receipt when the transfer completes.";
            $whatsapp->sendCTAUrlButton($phone, $msg, 'View on Aptos', $explorer);
            jsonOut([
                'success' => true,
                'tx_hash' => $hash,
                'explorer_url' => $explorer,
                'whatsapp_url' => $waUrl,
            ]);
        }

        if ($isDaya) {
            $dayaOfframp = new DayaOfframpExecutionService(
                $userModel,
                $whatsapp,
                $pendingTx,
                $txHistory,
                new AptosServiceClient(),
                new SendraDayaAptosService()
            );
            $done = $dayaOfframp->completePasskeyDeposit($phone, $user, $pending, $hash);
            if (empty($done['success'])) {
                jsonOut(['success' => false, 'error' => (string) ($done['error'] ?? 'Could not finalize payout.')], 500);
            }
            $msg = "✅ *{$pending['amount']} {$asset}* left your Aptos wallet.\n\nSendra is converting to Naira. You'll get a receipt when the bank transfer completes.";
            $whatsapp->sendCTAUrlButton($phone, $msg, 'View on Aptos', $explorer);
            jsonOut([
                'success' => true,
                'tx_hash' => $hash,
                'explorer_url' => $explorer,
                'whatsapp_url' => $waUrl,
            ]);
        }

        if ($txType === 'voucher_escrow_fund' || $kind === 'voucher_escrow_fund') {
            $voucherSvc = new \App\Services\SendraVoucherService(
                $db,
                $whatsapp,
                $userModel,
                new AptosServiceClient()
            );
            $done = $voucherSvc->recordEscrowFundingAfterPasskeyTransfer($user, $pending, $hash);
            if (empty($done['success'])) {
                jsonOut(['success' => false, 'error' => (string) ($done['error'] ?? 'Could not finalize voucher.')], 500);
            }
            $pendingTx->updateStatus($pendingId, 'confirmed', $hash);
            $pendingTx->mergeMeta($pendingId, [
                'aptos_passkey_signed' => true,
                'voucher_id' => $done['voucher_id'] ?? null,
                'transfer_tx_hash' => $hash,
                'transfer_completed_at' => gmdate('c'),
            ]);
            $userModel->clearPendingTransaction($phone);
            jsonOut([
                'success' => true,
                'tx_hash' => $hash,
                'explorer_url' => (string) ($done['explorer_url'] ?? $explorer),
                'whatsapp_url' => $waUrl,
            ]);
        }

        $pendingTx->updateStatus($pendingId, 'confirmed', $hash);
        $pendingTx->mergeMeta($pendingId, [
            'aptos_passkey_signed' => true,
        ]);
        $userModel->clearPendingTransaction($phone);

        $sender = AptosAddress::passkeyFromUser($user) ?? '';
        $recipient = trim((string) ($pending['recipient_address'] ?? ''));

        $txHistory->record([
            'user_phone' => $phone,
            'direction' => 'out',
            'amount' => $pending['amount'],
            'currency' => $asset,
            'status' => 'confirmed',
            'aptos_address' => $sender,
            'counterparty' => $recipient,
            'tx_hash' => $hash,
            'explorer_url' => $explorer,
        ]);

        $confirmBody = "✅ *Aptos transfer confirmed!*\n\nSent: *{$pending['amount']} {$asset}*\nTo: `{$recipient}`";
        $whatsapp->sendCTAUrlButton($phone, $confirmBody, 'View on Aptos', $explorer);
        $recipientUser = $userModel->findByAptosAddress($recipient);
        if (is_array($recipientUser)) {
            $toPhone = (string) ($recipientUser['phone_number'] ?? '');
            if ($toPhone !== '' && $toPhone !== $phone) {
                $fromLabel = !empty($user['username']) ? '*' . $user['username'] . '*' : 'a Sendra user';
                $whatsapp->sendMessage($toPhone, "💰 *You received {$pending['amount']} {$asset}*\n\nFrom: {$fromLabel}");
            }
        }

        jsonOut([
            'success' => true,
            'tx_hash' => $hash,
            'explorer_url' => $explorer,
            'whatsapp_url' => $waUrl,
        ]);
    }

    jsonOut(['success' => false, 'error' => 'Unknown action'], 400);
}

header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$valid = $claims !== null && ($claims['mode'] ?? '') === PinConfirmTokenService::MODE_APTOS_PASSKEY_CONFIRM;
$phone = $valid ? (string) $claims['phone'] : '';
$pendingId = $valid ? (string) ($claims['pending_id'] ?? '') : '';
$user = ($valid && $phone !== '') ? $userModel->findByPhone($phone) : null;
$pending = ($valid && $pendingId !== '') ? $pendingTx->findById($pendingId) : null;
$okUser = is_array($user) && AptosPasskeyUrls::userHasPasskey($user);
$okPending = is_array($pending) && (string) ($pending['user_phone'] ?? '') === $phone;

$pageConfig = [
    'token' => $token,
    'apiUrl' => 'confirm-aptos-passkey.php?api=1&token=' . rawurlencode($token),
    'whatsappUrl' => $waUrl,
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#075E54">
    <title>Authenticate · Sendra</title>
    <style>
        :root { --brand:#075E54; --accent:#25D366; --bg:#f4f7f6; --muted:#667085; --danger:#d92d20; --border:#e4e7ec; }
        * { box-sizing: border-box; }
        body { margin:0; min-height:100vh; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
            background:linear-gradient(160deg,#e8f5f0 0%,var(--bg) 45%,#eef2ff 100%); display:flex; align-items:center; justify-content:center; padding:24px 16px; }
        .card { width:100%; max-width:400px; background:#fff; border-radius:20px; border:1px solid var(--border); padding:28px 24px; box-shadow:0 12px 40px rgba(7,94,84,.12); }
        .brand { font-size:13px; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--brand); }
        h1 { margin:8px 0; font-size:1.35rem; }
        p { color:var(--muted); line-height:1.5; margin:0 0 10px; }
        .btn { display:none; width:100%; border:0; border-radius:12px; padding:14px; font-size:1rem; font-weight:600; cursor:pointer; background:var(--brand); color:#fff; margin-top:16px; text-align:center; text-decoration:none; }
        .btn.show { display:block; }
        .btn:disabled { opacity:.55; cursor:not-allowed; }
        .btn.wa { background:var(--accent); }
        .err { color:var(--danger); display:none; margin-top:12px; white-space:pre-wrap; }
        .status-wrap { margin:10px 0 0; }
        .status-wrap[hidden] { display:none !important; }
        .progress { height:6px; background:#e8eef0; border-radius:999px; overflow:hidden; margin:0 0 10px; }
        .progress-bar { height:100%; width:42%; background:linear-gradient(90deg,var(--brand),var(--accent)); border-radius:999px; transition:width .35s ease; }
        .progress.indeterminate .progress-bar { width:42%; transition:none; animation:sendra-progress-slide 1.15s ease-in-out infinite; }
        .progress.done .progress-bar { width:100%; animation:none; }
        @keyframes sendra-progress-slide { 0% { transform:translateX(-120%); } 100% { transform:translateX(260%); } }
        .status { color:var(--muted); font-size:.95rem; line-height:1.5; margin:0; min-height:1.2em; }
    </style>
</head>
<body>
<div class="card">
    <div class="brand">Sendra · Aptos</div>
    <h1>Authenticate</h1>
    <?php if (!$valid || !$okUser || !$okPending): ?>
        <p>This link is invalid or expired.</p>
        <a class="btn wa show" href="<?= h($waUrl) ?>">Back to WhatsApp</a>
    <?php else: ?>
        <div class="status-wrap" id="status-wrap">
          <div class="progress indeterminate" id="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-label="Authentication progress">
            <div class="progress-bar" id="progress-bar"></div>
          </div>
          <p class="status" id="hint" aria-live="polite">Opening your device authenticator…</p>
        </div>
        <div class="err" id="err"></div>
    <?php endif; ?>
</div>
<?php if ($valid && $okUser && $okPending): ?>
<script type="module">
import '/aptos-passkey/confirm.js';

const page = <?= json_encode($pageConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const hint = document.getElementById('hint');
const statusWrap = document.getElementById('status-wrap');
const progressEl = document.getElementById('progress');
const progressBar = document.getElementById('progress-bar');
const errEl = document.getElementById('err');
let ctx = null;
let busy = false;

function setStatus(m, { showBar = true } = {}) {
  const msg = m || '';
  if (hint) hint.textContent = msg;
  if (!msg) {
    if (statusWrap) statusWrap.hidden = true;
    return;
  }
  if (statusWrap) statusWrap.hidden = false;
  if (!progressEl || !progressBar) return;
  if (!showBar) {
    progressEl.style.display = 'none';
    return;
  }
  progressEl.style.display = '';
  if (/done|already confirmed/i.test(msg)) {
    progressEl.classList.remove('indeterminate');
    progressEl.classList.add('done');
    progressBar.style.width = '100%';
  } else if (/finishing/i.test(msg)) {
    progressEl.classList.remove('indeterminate', 'done');
    progressBar.style.width = '75%';
  } else {
    progressEl.classList.add('indeterminate');
    progressEl.classList.remove('done');
    progressBar.style.width = '42%';
  }
}
function setErr(m) { errEl.style.display = m ? 'block' : 'none'; errEl.textContent = m || ''; }
function goWhatsApp(url) {
  const dest = url || page.whatsappUrl;
  if (dest) window.location.replace(dest);
}

async function loadContext() {
  const res = await fetch(page.apiUrl, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ action: 'context' }),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || !data.success) throw new Error(data.error || 'Could not load transaction');
  return data;
}

async function authenticate() {
  if (busy) return;
  busy = true;
  setErr('');
  setStatus('Opening your device authenticator…');
  try {
    if (!ctx) ctx = await loadContext();
    if (ctx.already_done) {
      setStatus('Already confirmed. Returning to WhatsApp…');
      goWhatsApp(page.whatsappUrl);
      return;
    }
    setStatus('Confirm on your device…');
    const { txHash } = await window.SendraAptosPasskeyConfirm.signAndSubmitAptosTransfer(ctx);
    setStatus('Finishing…');
    const res = await fetch(page.apiUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({ action: 'complete', tx_hash: txHash }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) throw new Error(data.error || 'Complete failed');
    setStatus('Done. Returning to WhatsApp…');
    goWhatsApp(data.whatsapp_url || page.whatsappUrl);
  } catch (e) {
    console.error(e);
    busy = false;
    setStatus('Authentication failed.', { showBar: false });
    setErr(e?.message || String(e) || 'Could not authenticate with passkey.');
  }
}

authenticate();
</script>
<?php endif; ?>
</body>
</html>
