<?php

declare(strict_types=1);

/**
 * Public receipt verification page: https://usesendra.com/verify?t=…
 */

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config/bootstrap_env.php';

use App\Services\SendraReceiptVerificationService;

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$token = '';
$code = '';
if (isset($_GET['c']) && is_string($_GET['c'])) {
    $code = trim($_GET['c']);
} elseif (isset($_GET['code']) && is_string($_GET['code'])) {
    $code = trim($_GET['code']);
}
if (isset($_GET['t']) && is_string($_GET['t'])) {
    $token = trim($_GET['t']);
} elseif (isset($_GET['token']) && is_string($_GET['token'])) {
    $token = trim($_GET['token']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCode = $_POST['c'] ?? $_POST['code'] ?? '';
    if (is_string($postedCode) && trim($postedCode) !== '') {
        $code = trim($postedCode);
    }
    $posted = $_POST['t'] ?? $_POST['token'] ?? '';
    if (is_string($posted) && trim($posted) !== '') {
        $token = trim($posted);
    } elseif (isset($_POST['reference']) && is_string($_POST['reference'])) {
        // Manual paste of a full verify URL, short code, or raw token.
        $raw = trim($_POST['reference']);
        if (preg_match('#[?&]c=([^&]+)#', $raw, $m)) {
            $code = rawurldecode($m[1]);
        } elseif (preg_match('#[?&]t=([^&]+)#', $raw, $m)) {
            $token = rawurldecode($m[1]);
        } elseif (preg_match('/^[A-Za-z0-9]{6,16}$/', $raw)) {
            $code = $raw;
        } else {
            $token = $raw;
        }
    }
}

$verified = null;
if ($code !== '') {
    $verified = SendraReceiptVerificationService::lookupShortCode($code);
}
if ($verified === null && $token !== '') {
    $verified = SendraReceiptVerificationService::verifyToken($token);
}
$hasToken = $code !== '' || $token !== '';

header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />
  <meta name="theme-color" content="#0f3e2e" />
  <title>Verify receipt · Sendra</title>
  <style>
    :root {
      --brand: #0f3e2e;
      --bg: #f3f4f6;
      --card: #ffffff;
      --text: #121923;
      --muted: #6b7280;
      --ok: #1a7a45;
      --ok-bg: #e8f6ee;
      --bad: #b42318;
      --bad-bg: #fef3f2;
      --border: #e5e7eb;
      --buy: #1a7a45;
      --sell: #c45c28;
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      font-family: Inter, ui-sans-serif, system-ui, -apple-system, Segoe UI, Roboto, Helvetica, Arial, sans-serif;
      background:
        radial-gradient(rgba(15, 62, 46, 0.05) 0.8px, transparent 0.8px),
        linear-gradient(180deg, #eef2f0 0%, var(--bg) 40%, #eef1f5 100%);
      background-size: 3px 3px, auto;
      color: var(--text);
      padding: 28px 16px 48px;
    }
    .wrap { max-width: 440px; margin: 0 auto; }
    .brand {
      display: flex; align-items: center; justify-content: center;
      gap: 10px; margin-bottom: 22px; color: var(--brand); font-weight: 700; font-size: 1.25rem;
      letter-spacing: -0.02em;
    }
    .brand svg { width: 28px; height: 28px; }
    .card {
      background: var(--card);
      border-radius: 18px;
      padding: 22px 20px;
      box-shadow: 0 10px 30px rgba(18, 25, 35, 0.06);
      border: 1px solid rgba(18, 25, 35, 0.04);
    }
    h1 { margin: 0 0 8px; font-size: 1.35rem; letter-spacing: -0.02em; }
    .lead { margin: 0 0 18px; color: var(--muted); font-size: 0.95rem; line-height: 1.45; }
    .status {
      display: inline-flex; align-items: center; gap: 6px;
      border-radius: 999px; padding: 6px 12px; font-size: 0.85rem; font-weight: 700;
      margin-bottom: 16px;
    }
    .status.ok { background: var(--ok-bg); color: var(--ok); }
    .status.bad { background: var(--bad-bg); color: var(--bad); }
    .pill {
      display: inline-flex; align-items: center; gap: 4px;
      border-radius: 999px; padding: 4px 10px; font-size: 0.8rem; font-weight: 700;
    }
    .pill.buy { background: #e8f6ee; color: var(--buy); }
    .pill.sell { background: #fce8dc; color: var(--sell); }
    .amount {
      font-size: 2rem; font-weight: 700; color: var(--brand);
      letter-spacing: -0.03em; margin: 4px 0 6px;
    }
    .sub { color: var(--muted); font-size: 0.95rem; margin-bottom: 18px; }
    .rows { border-top: 1px solid var(--border); padding-top: 8px; }
    .row {
      display: flex; justify-content: space-between; gap: 12px;
      padding: 10px 0; border-bottom: 1px solid var(--border); font-size: 0.92rem;
    }
    .row span:first-child { color: var(--muted); }
    .row span:last-child { font-weight: 700; text-align: right; }
    form { margin-top: 8px; }
    label { display: block; font-size: 0.85rem; color: var(--muted); margin-bottom: 8px; font-weight: 600; }
    input[type="text"] {
      width: 100%; border: 1px solid var(--border); border-radius: 12px;
      padding: 12px 14px; font-size: 1rem; margin-bottom: 12px;
    }
    button {
      width: 100%; border: 0; border-radius: 12px; background: var(--brand); color: #fff;
      font-weight: 700; padding: 13px 16px; font-size: 1rem; cursor: pointer;
    }
    .foot { margin-top: 18px; text-align: center; color: var(--muted); font-size: 0.8rem; }
  </style>
</head>
<body>
  <div class="wrap">
    <div class="brand" aria-label="Sendra">
      <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
        <path d="M3 12.5L21 4l-6.5 16-2.2-6.3L3 12.5z" fill="currentColor"/>
      </svg>
      sendra
    </div>

    <div class="card">
      <?php if ($verified !== null): ?>
        <div class="status ok">✓ Verified Sendra receipt</div>
        <h1>This receipt is authentic</h1>
        <p class="lead">The amount and status below were signed by Sendra when the receipt was issued.</p>
        <span class="pill <?= h($verified['kind']) ?>">✓ <?= h($verified['kind']) ?></span>
        <div class="amount"><?= h($verified['amount_fiat']) ?></div>
        <div class="sub"><?= $verified['kind'] === 'buy' ? 'Received' : 'From' ?> <?= h($verified['crypto_label']) ?></div>
        <div class="rows">
          <div class="row"><span>Status</span><span><?= h($verified['status']) ?></span></div>
          <div class="row"><span>Rate</span><span><?= h($verified['rate']) ?></span></div>
          <div class="row"><span>Fee</span><span><?= h($verified['fee']) ?></span></div>
          <div class="row"><span>Bank</span><span><?= h($verified['bank_name']) ?></span></div>
          <div class="row"><span>Account</span><span><?= h($verified['account_name']) ?></span></div>
          <div class="row"><span>Account no.</span><span><?= h($verified['account_number']) ?></span></div>
          <div class="row"><span>Reference</span><span><?= h($verified['reference']) ?></span></div>
          <div class="row"><span>Date</span><span><?= h($verified['completed_at']) ?></span></div>
        </div>
      <?php elseif ($hasToken): ?>
        <div class="status bad">✗ Not verified</div>
        <h1>This receipt could not be verified</h1>
        <p class="lead">The QR code or link is invalid, incomplete, or was not issued by Sendra. Treat the receipt as untrusted.</p>
        <form method="post" action="/verify/">
          <label for="reference">Paste another verify link or token</label>
          <input id="reference" name="reference" type="text" placeholder="usesendra.com/verify?t=…" autocomplete="off" />
          <button type="submit">Try again</button>
        </form>
      <?php else: ?>
        <h1>Verify a Sendra receipt</h1>
        <p class="lead">Scan the QR on a Sendra buy or sell receipt, or paste the verify link / token below to confirm the amount and status.</p>
        <form method="post" action="/verify/">
          <label for="reference">Verify link or token</label>
          <input id="reference" name="reference" type="text" placeholder="usesendra.com/verify?t=…" autocomplete="off" required />
          <button type="submit">Verify receipt</button>
        </form>
      <?php endif; ?>
    </div>
    <p class="foot">usesendra.com/verify · USESENDRA LTD</p>
  </div>
</body>
</html>
