<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config/bootstrap_env.php';
require __DIR__ . '/config/Database.php';

use App\Models\User;
use App\Services\Agent\AgentDashboardSession;
use App\Services\Agent\AgentOwnerService;
use App\Services\PinConfirmTokenService;
use AptosV2\Bootstrap\PinConfirmBootstrap;
use AptosV2\Persistence\PendingTransactionRepository;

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
$pendingTx = new PendingTransactionRepository($db);
$owner = new AgentOwnerService($db, $users, $pendingTx);

$token = trim((string) ($_GET['token'] ?? ''));
if ($token !== '') {
    $claims = PinConfirmTokenService::verify($token);
    if ($claims !== null && ($claims['mode'] ?? '') === PinConfirmTokenService::MODE_AGENT_DASHBOARD) {
        AgentDashboardSession::issue((string) $claims['phone']);
        header('Location: /agent-dashboard.php', true, 302);
        exit;
    }
}

$phone = AgentDashboardSession::phone();

if (isset($_GET['api']) && (string) $_GET['api'] === '1') {
    if ($phone === null) {
        jsonOut(['success' => false, 'error' => 'Session expired. Type agents in WhatsApp for a new link.'], 401);
    }
    $raw = file_get_contents('php://input') ?: '';
    $body = $raw !== '' ? json_decode($raw, true) : [];
    if (!is_array($body)) {
        jsonOut(['success' => false, 'error' => 'Invalid JSON'], 400);
    }
    $action = trim((string) ($body['action'] ?? $_GET['action'] ?? 'overview'));
    try {
        if ($action === 'overview') {
            jsonOut(['success' => true] + $owner->overview($phone));
        }
        if ($action === 'detail') {
            jsonOut(['success' => true, 'agent' => $owner->agentDetail($phone, (string) ($body['agent_id'] ?? ''))]);
        }
        if ($action === 'create') {
            jsonOut(['success' => true] + $owner->createAgent($phone, trim((string) ($body['name'] ?? 'Claude'))));
        }
        if ($action === 'rotate') {
            jsonOut(['success' => true] + $owner->rotateAgent($phone, (string) ($body['agent_id'] ?? '')));
        }
        if ($action === 'limits') {
            $owner->setLimits(
                $phone,
                (string) ($body['agent_id'] ?? ''),
                (string) ($body['max_per_tx_usd'] ?? ''),
                isset($body['daily_limit_usd']) ? (string) $body['daily_limit_usd'] : null
            );
            jsonOut(['success' => true]);
        }
        if ($action === 'merchant_add') {
            $merchants = $owner->addMerchant(
                $phone,
                (string) ($body['agent_id'] ?? ''),
                (string) ($body['recipient'] ?? ''),
                (string) ($body['label'] ?? '')
            );
            jsonOut(['success' => true, 'merchants' => $merchants]);
        }
        if ($action === 'merchant_remove') {
            $owner->removeMerchant($phone, (string) ($body['agent_id'] ?? ''), (string) ($body['address'] ?? ''));
            jsonOut(['success' => true]);
        }
        if ($action === 'pause') {
            $owner->setPaused($phone, (string) ($body['agent_id'] ?? ''), true);
            jsonOut(['success' => true]);
        }
        if ($action === 'resume') {
            $owner->setPaused($phone, (string) ($body['agent_id'] ?? ''), false);
            jsonOut(['success' => true]);
        }
        if ($action === 'autonomous_off') {
            $owner->disableAutonomous($phone, (string) ($body['agent_id'] ?? ''));
            jsonOut(['success' => true]);
        }
        if ($action === 'autonomous_on') {
            jsonOut([
                'success' => true,
                'action_url' => $owner->enableAutonomousUrl($phone, (string) ($body['agent_id'] ?? '')),
            ]);
        }
        if ($action === 'revoke') {
            $owner->revoke($phone, (string) ($body['agent_id'] ?? ''));
            jsonOut(['success' => true]);
        }
        if ($action === 'fund') {
            jsonOut(['success' => true] + $owner->startFund(
                $phone,
                (string) ($body['agent_id'] ?? ''),
                (string) ($body['amount'] ?? ''),
                (string) ($body['currency'] ?? 'USDC')
            ));
        }
        if ($action === 'cancel_intent') {
            $owner->cancelPendingIntent($phone, (string) ($body['intent_id'] ?? ''));
            jsonOut(['success' => true]);
        }
        jsonOut(['success' => false, 'error' => 'Unknown action'], 400);
    } catch (\InvalidArgumentException $e) {
        jsonOut(['success' => false, 'error' => $e->getMessage()], 400);
    } catch (\Throwable $e) {
        error_log('agent-dashboard: ' . $e->getMessage());
        jsonOut(['success' => false, 'error' => 'Something went wrong'], 500);
    }
}

header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
$waUrl = PinConfirmTokenService::whatsappChatUrl();
$authed = $phone !== null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#075E54">
    <title>Agents · Sendra</title>
    <style>
        :root { --brand:#075E54; --accent:#25D366; --bg:#f4f7f6; --muted:#667085; --danger:#d92d20; --border:#e4e7ec; --ink:#101828; }
        * { box-sizing: border-box; }
        html, body { max-width:100%; overflow-x:hidden; }
        body { margin:0; min-height:100vh; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
            background:linear-gradient(160deg,#e8f5f0 0%,var(--bg) 45%,#eef2ff 100%); color:var(--ink); }
        main { max-width:720px; margin:0 auto; padding:24px 16px 64px; }
        .brand { font-size:13px; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--brand); }
        h1 { margin:8px 0 6px; font-size:1.45rem; }
        h2 { margin:22px 0 10px; font-size:1.05rem; }
        p, .muted { color:var(--muted); line-height:1.5; }
        .card { background:#fff; border:1px solid var(--border); border-radius:16px; padding:16px; margin:12px 0; box-shadow:0 8px 24px rgba(7,94,84,.08); overflow:hidden; }
        .row { display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap; align-items:baseline; }
        .row > * { min-width:0; }
        .addr { display:block; max-width:100%; margin-top:6px; font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:.78rem; line-height:1.4; color:var(--muted); overflow-wrap:anywhere; word-break:break-all; }
        .pill { font-size:.75rem; font-weight:700; text-transform:uppercase; letter-spacing:.04em; padding:3px 8px; border-radius:999px; background:#e8f5f0; color:var(--brand); }
        .pill.paused { background:#fff4e5; color:#b54708; }
        .pill.revoked { background:#fee4e2; color:var(--danger); }
        button, .btn { border:0; border-radius:10px; padding:10px 12px; font-weight:600; cursor:pointer; background:var(--brand); color:#fff; }
        button.secondary { background:#eef2f6; color:var(--ink); }
        button.danger { background:var(--danger); }
        button:disabled { opacity:.55; }
        input { width:100%; padding:10px; border:1px solid var(--border); border-radius:10px; margin:4px 0 8px; }
        label { font-size:.85rem; color:var(--muted); }
        table { width:100%; border-collapse:collapse; font-size:.88rem; }
        th, td { text-align:left; padding:8px 6px; border-bottom:1px solid var(--border); vertical-align:top; }
        .err { color:var(--danger); }
        .actions { display:flex; flex-wrap:wrap; gap:8px; margin-top:10px; }
        code { font-size:.82rem; overflow-wrap:anywhere; word-break:break-all; }
        td { overflow-wrap:anywhere; word-break:break-word; }
        a { color:var(--brand); }
    </style>
</head>
<body>
<main>
    <div class="brand">Sendra · Agents</div>
    <h1>Your agents</h1>
    <?php if (!$authed): ?>
        <p>This dashboard link is invalid or expired. Open WhatsApp and type <strong>agents</strong> for a new link.</p>
        <p><a href="<?= h($waUrl) ?>">Back to WhatsApp</a></p>
    <?php else: ?>
        <p class="muted">Balances, spend, approved merchants, and limits. Face ID is only required to reveal a key, fund a wallet, enable autonomous mode, or approve a passkey payment.</p>
        <div id="err" class="err"></div>
        <div id="app"></div>
    <?php endif; ?>
</main>
<?php if ($authed): ?>
<script>
const api = (action, body = {}) => fetch('agent-dashboard.php?api=1', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({ action, ...body }),
}).then(async (r) => {
  const j = await r.json();
  if (!r.ok || j.success === false) throw new Error(j.error || 'Request failed');
  return j;
});
const errEl = document.getElementById('err');
const app = document.getElementById('app');
const showErr = (e) => { errEl.textContent = e && e.message ? e.message : String(e || ''); };
const short = (a) => { a = String(a || ''); return a.length > 14 ? a.slice(0, 8) + '…' + a.slice(-4) : a; };

let state = { overview: null, detail: null };

function render() {
  const o = state.overview;
  if (!o) { app.innerHTML = '<p>Loading…</p>'; return; }
  if (state.detail) { renderDetail(state.detail); return; }
  const agents = o.agents || [];
  app.innerHTML = `
    <div class="card">
      <div class="row"><strong>Your Stellar passkey</strong><span>${o.owner_wallet.USDC} USDC · ${o.owner_wallet.USDT} USDT</span></div>
      <div class="addr">${o.owner_wallet.address || 'Passkey wallet not set up'}</div>
    </div>
    <div class="card">
      <label>Create agent</label>
      <input id="new-name" placeholder="Claude" value="Claude">
      <button id="create-btn">Create agent</button>
    </div>
    ${agents.map(a => `
      <div class="card">
        <div class="row">
          <strong>${escapeHtml(a.name)}</strong>
          <span class="pill ${a.status}">${a.status}</span>
        </div>
        <p class="muted">Spent today ${a.policy.spent_today_usd} / ${a.policy.daily_limit_usd} · cap ${a.policy.max_per_tx_usd}</p>
        <p class="muted">Agent wallet ${a.agent_wallet.address ? (a.agent_wallet.USDC + ' USDC') : 'not provisioned'}</p>
        <div class="actions"><button data-open="${a.agent_id}">Open</button></div>
      </div>
    `).join('') || '<p class="muted">No agents yet.</p>'}
  `;
  document.getElementById('create-btn').onclick = async () => {
    showErr('');
    try {
      const name = document.getElementById('new-name').value.trim() || 'Claude';
      const res = await api('create', { name });
      if (res.reveal_url) location.href = res.reveal_url;
    } catch (e) { showErr(e); }
  };
  app.querySelectorAll('[data-open]').forEach((btn) => {
    btn.onclick = async () => {
      showErr('');
      try {
        const res = await api('detail', { agent_id: btn.getAttribute('data-open') });
        state.detail = res.agent;
        render();
      } catch (e) { showErr(e); }
    };
  });
}

function renderDetail(a) {
  const p = a.policy || {};
  app.innerHTML = `
    <p><a href="#" id="back">← All agents</a></p>
    <div class="card">
      <div class="row"><h2 style="margin:0">${escapeHtml(a.name)}</h2><span class="pill ${a.status}">${a.status}</span></div>
      <p class="muted">Passkey mode on · Autonomous ${a.allow_autonomous ? 'on' : 'off'}</p>
      <p>Spent today <strong>${p.spent_today_usd}</strong> · remaining <strong>${p.remaining_daily_usd}</strong></p>
      <p>Agent wallet: <code>${a.agent_wallet.address || '—'}</code><br>${a.agent_wallet.USDC} USDC · ${a.agent_wallet.USDT} USDT</p>
      <p class="muted">MCP: <code>https://agents.usesendra.com/mcp</code> · key is never shown again</p>
      <div class="actions">
        ${a.paused ? '<button data-act="resume">Resume</button>' : '<button class="secondary" data-act="pause">Pause</button>'}
        ${a.allow_autonomous ? '<button class="secondary" data-act="autonomous_off">Autonomous off</button>' : '<button data-act="autonomous_on">Enable autonomous</button>'}
        <button class="secondary" data-act="rotate">Rotate key</button>
        <button class="danger" data-act="revoke">Revoke</button>
      </div>
      <p class="muted">Rotate issues a new API key for this same agent. Wallet, limits, and merchants stay. Revoke disables the agent.</p>
    </div>
    <div class="card">
      <h2>Limits</h2>
      <label>Max per payment (USD)</label>
      <input id="max-tx" value="${p.max_per_tx_usd || ''}">
      <label>Daily limit (USD)</label>
      <input id="daily" value="${p.daily_limit_usd || ''}">
      <button data-act="limits">Save limits</button>
    </div>
    <div class="card">
      <h2>Fund agent wallet</h2>
      <p class="muted">Moves USDC from your passkey wallet. Requires Face ID.</p>
      <input id="fund-amt" placeholder="10.00">
      <button data-act="fund">Fund with passkey</button>
    </div>
    <div class="card">
      <h2>Approved merchants</h2>
      <p class="muted">Add a wallet, or a domain such as stellar.org. On every x402 payment Sendra fetches the https URL, checks the TLS certificate, and matches that live host. A domain covers rotating payTo wallets on that site. Direct sends still need an approved wallet.</p>
      <input id="m-recip" name="merchant-recipient" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="G… / C…, Sendra phone, or domain">
      <input id="m-label" name="merchant-label" autocomplete="off" placeholder="Label (optional)">
      <button data-act="merchant_add">Add merchant</button>
      <table><thead><tr><th>Merchant</th><th></th></tr></thead><tbody>
        ${(p.merchants || []).map(m => `<tr><td>${escapeHtml(m.label || '')}${m.label ? '<br>' : ''}<span class="pill">${escapeHtml(m.kind || 'address')}</span><br><code>${escapeHtml(m.address)}</code></td><td><button class="secondary" data-deny="${escapeHtml(m.address)}">Remove</button></td></tr>`).join('') || '<tr><td class="muted">None yet — autonomous and passkey spends are blocked until you add merchants.</td></tr>'}
      </tbody></table>
    </div>
    <div class="card">
      <h2>Merchants paid</h2>
      <table><thead><tr><th>To</th><th>Total</th><th>Count</th></tr></thead><tbody>
        ${(a.merchants_paid || []).map(m => `<tr><td>${escapeHtml(m.label || short(m.address))}<br><code>${short(m.address)}</code></td><td>${m.total_paid}</td><td>${m.payment_count}</td></tr>`).join('') || '<tr><td class="muted" colspan="3">No completed payments yet.</td></tr>'}
      </tbody></table>
    </div>
    <div class="card">
      <h2>Payment history</h2>
      <table><thead><tr><th>When</th><th>Payment</th><th>Status</th></tr></thead><tbody>
        ${(a.history || []).map(h => `<tr><td>${escapeHtml(h.created_at)}</td><td>${h.amount} ${h.currency} · ${h.mode}<br>${escapeHtml(h.purpose)}<br><code>${short(h.recipient)}</code>${h.explorer_url ? ' · <a href="'+h.explorer_url+'" target="_blank" rel="noopener">tx</a>' : ''}</td><td>${h.status}${['awaiting_approval','needs_user_open_chat'].includes(h.status) ? ' <button class="secondary" data-cancel="'+h.id+'">Cancel</button>' : ''}</td></tr>`).join('') || '<tr><td class="muted" colspan="3">No intents yet.</td></tr>'}
      </tbody></table>
    </div>
  `;
  document.getElementById('back').onclick = (e) => { e.preventDefault(); state.detail = null; render(); };
  const reload = async () => {
    const res = await api('detail', { agent_id: a.agent_id });
    state.detail = res.agent;
    const ov = await api('overview');
    state.overview = ov;
    render();
  };
  app.querySelectorAll('[data-act]').forEach((btn) => {
    btn.onclick = async () => {
      showErr('');
      const act = btn.getAttribute('data-act');
      try {
        if (act === 'limits') {
          await api('limits', { agent_id: a.agent_id, max_per_tx_usd: document.getElementById('max-tx').value, daily_limit_usd: document.getElementById('daily').value });
        } else if (act === 'merchant_add') {
          const recipient = document.getElementById('m-recip').value;
          const label = document.getElementById('m-label').value;
          await api('merchant_add', { agent_id: a.agent_id, recipient, label });
        } else if (act === 'fund') {
          const res = await api('fund', { agent_id: a.agent_id, amount: document.getElementById('fund-amt').value, currency: 'USDC' });
          if (res.confirm_url) location.href = res.confirm_url;
          return;
        } else if (act === 'autonomous_on') {
          const res = await api('autonomous_on', { agent_id: a.agent_id });
          if (res.action_url) location.href = res.action_url;
          return;
        } else if (act === 'rotate') {
          const res = await api('rotate', { agent_id: a.agent_id });
          if (res.reveal_url) location.href = res.reveal_url;
          return;
        } else if (act === 'revoke') {
          if (!confirm('Revoke this agent? Claude will lose access immediately.')) return;
          await api('revoke', { agent_id: a.agent_id });
          state.detail = null;
          state.overview = await api('overview');
          render();
          return;
        } else {
          await api(act, { agent_id: a.agent_id });
        }
        await reload();
      } catch (e) { showErr(e); }
    };
  });
  app.querySelectorAll('[data-deny]').forEach((btn) => {
    btn.onclick = async () => {
      try { await api('merchant_remove', { agent_id: a.agent_id, address: btn.getAttribute('data-deny') }); await reload(); }
      catch (e) { showErr(e); }
    };
  });
  app.querySelectorAll('[data-cancel]').forEach((btn) => {
    btn.onclick = async () => {
      try { await api('cancel_intent', { intent_id: btn.getAttribute('data-cancel') }); await reload(); }
      catch (e) { showErr(e); }
    };
  });
}

function escapeHtml(s) {
  return String(s || '').replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

api('overview').then((o) => { state.overview = o; render(); }).catch(showErr);
</script>
<?php endif; ?>
</body>
</html>
