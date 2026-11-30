<?php

declare(strict_types=1);

/**
 * Confirm Stellar send/offramp by signing with an OpenZeppelin passkey Smart Account.
 */

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config/bootstrap_env.php';
require __DIR__ . '/config/Database.php';

use App\Models\User;
use App\Services\PinConfirmTokenService;
use AptosV2\Bootstrap\PinConfirmBootstrap;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Persistence\TransactionHistoryRepository;
use AptosV2\Services\Sell\CentiivOfframpOrderService;
use AptosV2\Services\Sell\NativeStellarOfframpExecutionService;
use AptosV2\Services\Sell\SellIntermediaryPool;
use AptosV2\Support\AptosServiceClient;
use AptosV2\Support\ArcServiceClient;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarPasskeyUrls;
use AptosV2\Support\StellarServiceClient;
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
$kitCfg = StellarPasskeyUrls::clientConfig();

$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$claims = $token !== '' ? PinConfirmTokenService::verify($token) : null;

if (isset($_GET['api']) && (string) $_GET['api'] === '1') {
    if ($claims === null || ($claims['mode'] ?? '') !== PinConfirmTokenService::MODE_STELLAR_PASSKEY_CONFIRM) {
        jsonOut(['success' => false, 'error' => 'Invalid or expired confirm link.'], 401);
    }

    $phone = (string) $claims['phone'];
    $pendingId = (string) ($claims['pending_id'] ?? '');
    $user = $userModel->findByPhone($phone);
    if (!$user || !StellarPasskeyUrls::userHasPasskey($user)) {
        jsonOut(['success' => false, 'error' => 'Stellar passkey wallet not set up for this account.'], 400);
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
    $base = V2PinConfirmUrls::publicBaseUrl();
    $relayerUrl = rtrim($base, '/') . '/stellar-passkey-relayer.php?token=' . rawurlencode($token);

    if ($action === 'context') {
        $txType = (string) ($pending['tx_type'] ?? '');
        $recipient = trim((string) ($pending['recipient_address'] ?? ''));
        $sender = StellarAddress::passkeyFromUser($user);

        // Preferred-passkey Stellar sell: create Centiiv order + pay-in here (no PIN).
        // Do not run this for voucher_escrow_fund / plain transfers (recipient is already set).
        $isStellarOfframp = $txType === 'offramp_stellar_centiiv'
            || (string) ($meta['kind'] ?? '') === 'stellar_centiiv_offramp'
            || (string) ($meta['stellar_passkey_sign_kind'] ?? '') === 'offramp';
        if ($isStellarOfframp) {
            $stellarOfframp = new NativeStellarOfframpExecutionService(
                $userModel,
                $whatsapp,
                $pendingTx,
                $txHistory,
                new CentiivOfframpOrderService(new SellIntermediaryPool()),
                new StellarServiceClient()
            );
            $prepared = $stellarOfframp->preparePayin($phone, $user, $pending);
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
            // Reload meta after prepare.
            $pending = $pendingTx->findById($pendingId) ?? $pending;
            $meta = $pendingTx->decodeMeta($pending);
        } elseif (!empty($meta['centiiv_payin_address'])) {
            $recipient = trim((string) $meta['centiiv_payin_address']);
        }

        $stellarMemo = is_array($meta['stellar_memo'] ?? null) ? $meta['stellar_memo'] : null;
        $credentialRecord = json_decode((string) ($user['stellar_passkey_credential_json'] ?? ''), true);
        if (!is_array($credentialRecord)) {
            $credentialRecord = null;
        }
        $feeHop = !empty($meta[\App\Services\Agent\AgentWaFeeRouter::META_FLAG]);
        jsonOut(array_merge($kitCfg, [
            'success' => true,
            'phone' => $phone,
            'pending_id' => $pendingId,
            'amount' => (string) ($pending['amount'] ?? ''),
            'currency' => \AptosV2\Support\StellarStable::display((string) ($pending['currency'] ?? 'USDC')),
            'recipient' => $recipient,
            'sender' => $sender,
            'memo' => is_array($stellarMemo) ? ($stellarMemo['value'] ?? null) : null,
            'memo_type' => is_array($stellarMemo) ? ($stellarMemo['type'] ?? null) : null,
            'credentialId' => (string) ($user['stellar_passkey_credential_id'] ?? ''),
            'credentialRecord' => $credentialRecord,
            'assetSac' => StellarPasskeyUrls::sacForCurrency((string) ($pending['currency'] ?? 'USDC'), $kitCfg),
            'tx_type' => $txType,
            'kind' => (string) ($meta['kind'] ?? ''),
            'status' => $status,
            'already_done' => in_array($status, ['confirmed', 'failed', 'cancelled', 'expired'], true)
                && (empty($meta[\App\Services\Agent\AgentWaFeeRouter::META_FLAG]) || !empty($meta['fee_hop_forward_tx_hash'])),
            'tx_hash' => (string) ($pending['tx_hash'] ?? ''),
            'relayerUrl' => $relayerUrl,
            'rpId' => 'usesendra.com',
            'rpName' => 'Sendra',
            'whatsapp_url' => $waUrl,
            'summary' => (string) ($meta['summary'] ?? ''),
            'fee_hop' => $feeHop ? [
                'gross_amount' => (string) ($pending['amount'] ?? ''),
                'net_amount' => (string) ($meta['net_amount'] ?? ''),
                'fee_amount' => (string) ($meta['fee_amount'] ?? ''),
                'final_destination' => (string) ($meta['final_destination'] ?? ''),
                'fee_wallet' => (string) ($meta['fee_wallet'] ?? $recipient),
            ] : null,
        ]));
    }

    if ($action === 'complete') {
        if (in_array($status, ['confirmed'], true)) {
            // Retry hop-2 if user leg already landed but forward never completed.
            if (!empty($meta[\App\Services\Agent\AgentWaFeeRouter::META_FLAG]) && empty($meta['fee_hop_forward_tx_hash'])) {
                $retry = (new \App\Services\Agent\AgentWaFeeRouter($db, $pendingTx))->forwardIfNeeded($pending);
                jsonOut([
                    'success' => !empty($retry['success']),
                    'already' => true,
                    'tx_hash' => (string) ($pending['tx_hash'] ?? ''),
                    'forward_tx_hash' => (string) ($retry['tx_hash'] ?? ''),
                    'forward_ok' => !empty($retry['success']),
                    'error' => empty($retry['success']) ? (string) ($retry['error'] ?? 'forward failed') : null,
                    'whatsapp_url' => $waUrl,
                ], !empty($retry['success']) ? 200 : 500);
            }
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

        $net = $kitCfg['network'] === 'PUBLIC' ? 'public' : 'testnet';
        $explorer = 'https://stellar.expert/explorer/' . $net . '/tx/' . $hash;
        $txType = (string) ($pending['tx_type'] ?? '');
        $kind = (string) ($meta['kind'] ?? '');

        if ($txType === 'voucher_escrow_fund' || $kind === 'voucher_escrow_fund') {
            $voucherSvc = new \App\Services\SendraVoucherService(
                $db,
                $whatsapp,
                $userModel,
                new AptosServiceClient(),
                new StellarServiceClient(),
                new ArcServiceClient()
            );
            $done = $voucherSvc->recordEscrowFundingAfterPasskeyTransfer($user, $pending, $hash);
            if (empty($done['success'])) {
                jsonOut(['success' => false, 'error' => (string) ($done['error'] ?? 'Could not finalize voucher.')], 500);
            }
            $pendingTx->updateStatus($pendingId, 'confirmed', $hash);
            $pendingTx->mergeMeta($pendingId, [
                'stellar_passkey_signed' => true,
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
            'stellar_passkey_signed' => true,
            'transfer_tx_hash' => $hash,
            'transfer_completed_at' => gmdate('c'),
        ]);
        $userModel->clearPendingTransaction($phone);

        $sender = StellarAddress::passkeyFromUser($user) ?? '';
        $recipient = trim((string) ($pending['recipient_address'] ?? ''));
        if (!empty($meta['centiiv_payin_address'])) {
            $recipient = trim((string) $meta['centiiv_payin_address']);
        }

        $asset = \AptosV2\Support\StellarStable::display((string) ($pending['currency'] ?? 'USDC'));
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

        // Agent WhatsApp-fee hop: user paid escrow; forward net to final destination.
        $feeHopForward = null;
        if (!empty($meta[\App\Services\Agent\AgentWaFeeRouter::META_FLAG])) {
            $freshPending = $pendingTx->findById($pendingId) ?? $pending;
            $feeHopForward = (new \App\Services\Agent\AgentWaFeeRouter($db, $pendingTx))
                ->forwardIfNeeded($freshPending);
            if (!empty($feeHopForward['success']) && empty($feeHopForward['skipped'])) {
                $net = (string) ($meta['net_amount'] ?? '');
                $feeAmt = (string) ($meta['fee_amount'] ?? '');
                $finalDest = (string) ($meta['final_destination'] ?? '');
                $shortFinal = strlen($finalDest) > 12
                    ? substr($finalDest, 0, 8) . '...' . substr($finalDest, -4)
                    : $finalDest;
                $fwdHash = (string) ($feeHopForward['tx_hash'] ?? '');
                $fwdExplorer = (string) ($feeHopForward['explorer_url'] ?? $explorer);
                $confirmBody = "✅ *Agent payment completed*\n\n" .
                    "Forwarded: *{$net} {$asset}* to `{$shortFinal}`\n" .
                    "WhatsApp fee kept: *{$feeAmt} {$asset}*\n";
                if ($fwdExplorer !== '') {
                    $whatsapp->sendCTAUrlButton($phone, $confirmBody, 'View forward tx', $fwdExplorer);
                } else {
                    $whatsapp->sendMessage($phone, $confirmBody . ($fwdHash !== '' ? "\nTx: `{$fwdHash}`" : ''));
                }
                $recipientUser = $userModel->findByStellarAddress($finalDest);
                if (is_array($recipientUser)) {
                    $toPhone = (string) ($recipientUser['phone_number'] ?? '');
                    if ($toPhone !== '' && $toPhone !== $phone) {
                        $fromLabel = !empty($user['username']) ? '*' . $user['username'] . '*' : 'a Sendra user';
                        $whatsapp->sendMessage($toPhone, "💰 *You received {$net} {$asset}*\n\nFrom: {$fromLabel}");
                    }
                }
            } elseif (empty($feeHopForward['success'])) {
                $err = (string) ($feeHopForward['error'] ?? 'forward failed');
                $whatsapp->sendMessage(
                    $phone,
                    "✅ Your passkey payment landed.\n⚠️ Sendra could not auto-forward the net amount yet ({$err}). Support will retry."
                );
            }
        } elseif ($txType === 'offramp_stellar_centiiv' || $kind === 'stellar_centiiv_offramp') {
            $msg = "✅ *Stellar payout sent*\n\nDebited *{$pending['amount']} {$asset}* on Stellar.\nYou'll get a bank receipt when the transfer completes.";
            $whatsapp->sendCTAUrlButton($phone, $msg, 'View on Stellar', $explorer);
        } else {
            $confirmBody = "✅ *Stellar transfer confirmed!*\n\nSent: *{$pending['amount']} {$asset}*\nTo: `{$recipient}`";
            $whatsapp->sendCTAUrlButton($phone, $confirmBody, 'View on Stellar', $explorer);
            $recipientUser = $userModel->findByStellarAddress($recipient);
            if (is_array($recipientUser)) {
                $toPhone = (string) ($recipientUser['phone_number'] ?? '');
                if ($toPhone !== '' && $toPhone !== $phone) {
                    $fromLabel = !empty($user['username']) ? '*' . $user['username'] . '*' : 'a Sendra user';
                    $whatsapp->sendMessage($toPhone, "💰 *You received {$pending['amount']} {$asset}*\n\nFrom: {$fromLabel}");
                }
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

$valid = $claims !== null && ($claims['mode'] ?? '') === PinConfirmTokenService::MODE_STELLAR_PASSKEY_CONFIRM;
$phone = $valid ? (string) $claims['phone'] : '';
$pendingId = $valid ? (string) ($claims['pending_id'] ?? '') : '';
$user = ($valid && $phone !== '') ? $userModel->findByPhone($phone) : null;
$pending = ($valid && $pendingId !== '') ? $pendingTx->findById($pendingId) : null;
$okUser = is_array($user) && StellarPasskeyUrls::userHasPasskey($user);
$okPending = is_array($pending) && (string) ($pending['user_phone'] ?? '') === $phone;

$pageConfig = [
    'token' => $token,
    'apiUrl' => 'confirm-stellar-passkey.php?api=1&token=' . rawurlencode($token),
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
        .status { color:var(--muted); font-size:.95rem; margin-top:10px; min-height:1.2em; }
    </style>
</head>
<body>
<div class="card">
    <div class="brand">Sendra · Stellar</div>
    <h1>Authenticate</h1>
    <?php if (!$valid || !$okUser || !$okPending): ?>
        <p>This link is invalid or expired.</p>
        <a class="btn wa show" href="<?= h($waUrl) ?>">Back to WhatsApp</a>
    <?php else: ?>
        <p id="hint">Opening your device authenticator…</p>
        <div id="details" style="display:none;margin:12px 0;padding:12px;border:1px solid var(--border);border-radius:12px;background:#fafafa;font-size:.92rem;color:#344054;line-height:1.45;"></div>
        <div class="status" id="status"></div>
        <div class="err" id="err"></div>
        <button class="btn" id="sign-btn" type="button">Authenticate</button>
        <a class="btn wa" id="wa-btn" href="<?= h($waUrl) ?>">Back to WhatsApp</a>
    <?php endif; ?>
</div>
<?php if ($valid && $okUser && $okPending): ?>
<?php $confirmJsVer = @filemtime(__DIR__ . '/../public/stellar-passkey/confirm.js') ?: time(); ?>
<script type="module">
import '/stellar-passkey/confirm.js?v=<?= (int) $confirmJsVer ?>';

const page = <?= json_encode($pageConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const hint = document.getElementById('hint');
const details = document.getElementById('details');
const btn = document.getElementById('sign-btn');
const statusEl = document.getElementById('status');
const errEl = document.getElementById('err');
const waBtn = document.getElementById('wa-btn');
let ctx = null;
let busy = false;

function setStatus(m) { statusEl.textContent = m || ''; }
function setErr(m) { errEl.style.display = m ? 'block' : 'none'; errEl.textContent = m || ''; }
function goWhatsApp(url) {
  const dest = url || page.whatsappUrl;
  if (dest) window.location.replace(dest);
}
function showFallback(msg) {
  if (hint) hint.textContent = msg || 'Tap Authenticate to continue.';
  btn.classList.add('show');
  btn.disabled = false;
}
function shortAddr(a) {
  a = String(a || '');
  return a.length > 12 ? a.slice(0, 8) + '…' + a.slice(-4) : a;
}
function renderDetails(data) {
  if (!details) return;
  const cur = data.currency || 'USDC';
  const hop = data.fee_hop;
  let html = '';
  if (hop && hop.net_amount) {
    html =
      '<strong>Send</strong> ' + hop.net_amount + ' ' + cur + '<br>' +
      '<strong>To</strong> ' + shortAddr(hop.final_destination) + '<br>' +
      '<strong>WhatsApp fee</strong> ' + hop.fee_amount + ' ' + cur + '<br>' +
      '<strong>Total you sign</strong> ' + (hop.gross_amount || data.amount) + ' ' + cur + '<br>' +
      '<span style="color:#667085">Fee is routed via Sendra, then the net amount is forwarded.</span>';
  } else {
    html =
      '<strong>Amount</strong> ' + (data.amount || '') + ' ' + cur + '<br>' +
      '<strong>To</strong> ' + shortAddr(data.recipient);
  }
  details.innerHTML = html;
  details.style.display = 'block';
}

async function loadContext() {
  const res = await fetch(page.apiUrl, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ action: 'context' }),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || !data.success) throw new Error(data.error || 'Could not load transaction');
  renderDetails(data);
  return data;
}

async function authenticate() {
  if (busy) return;
  busy = true;
  setErr('');
  btn.disabled = true;
  try {
    if (!ctx) ctx = await loadContext();
    if (ctx.already_done) {
      setStatus('Already confirmed. Returning to WhatsApp…');
      goWhatsApp(page.whatsappUrl);
      return;
    }
    if (hint) hint.textContent = 'Confirm on your device…';
    setStatus('');
    const { txHash } = await window.SendraStellarPasskeyConfirm.signStellarUsdcTransfer(ctx);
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
    setStatus('');
    const msg = e?.message || String(e);
    const needsGesture = /notallowed|user verification|gesture|activation|abort|denied/i.test(msg);
    setErr(needsGesture ? '' : msg);
    showFallback(needsGesture ? 'Tap Authenticate to continue.' : 'Something went wrong. Try again.');
    waBtn.classList.add('show');
  }
}

btn?.addEventListener('click', () => authenticate());
authenticate();
</script>
<?php endif; ?>
</body>
</html>
