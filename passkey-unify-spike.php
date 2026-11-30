<?php

declare(strict_types=1);

/**
 * Spike: can Aptos WebAuthn credential back a Circle Arc modular wallet?
 * Token-gated. Open on the device that holds the Aptos passkey.
 */

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config/bootstrap_env.php';
require __DIR__ . '/config/Database.php';

use App\Models\User;
use App\Services\PinConfirmTokenService;
use AptosV2\Bootstrap\PinConfirmBootstrap;
use AptosV2\Support\AptosAddress;
use AptosV2\Support\ArcAddress;

function h(?string $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function jsonOut(array $payload, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function circleCfg(): array
{
    return [
        'clientKey' => trim((string) ($_ENV['CIRCLE_CLIENT_KEY'] ?? getenv('CIRCLE_CLIENT_KEY') ?: '')),
        'clientUrl' => rtrim(trim((string) ($_ENV['CIRCLE_CLIENT_URL'] ?? getenv('CIRCLE_CLIENT_URL') ?: 'https://modular-sdk.circle.com/v1/rpc/w3s/buidl')), '/'),
        'chainPath' => trim((string) ($_ENV['CIRCLE_MODULAR_CHAIN_PATH'] ?? getenv('CIRCLE_MODULAR_CHAIN_PATH') ?: 'arcTestnet')),
    ];
}

/** @return array{x:string,y:string,compressed:string,xy:string}|null */
function parseAptosPubkey(array $credentialJson): ?array
{
    $hex = strtolower(trim((string) ($credentialJson['publicKey']['hex'] ?? '')));
    $hex = preg_replace('/^0x/', '', $hex) ?? $hex;
    if (strlen($hex) === 130 && str_starts_with($hex, '04')) {
        $hex = substr($hex, 2);
    }
    if (strlen($hex) !== 128 || !ctype_xdigit($hex)) {
        return null;
    }
    $xHex = substr($hex, 0, 64);
    $yHex = substr($hex, 64, 64);
    $yInt = gmp_init($yHex, 16);
    $prefix = (gmp_intval(gmp_mod($yInt, 2)) === 0) ? '02' : '03';

    return [
        'x' => gmp_strval(gmp_init($xHex, 16), 10),
        'y' => gmp_strval(gmp_init($yHex, 16), 10),
        'xy' => '0x' . $hex,
        'compressed' => '0x' . $prefix . $xHex,
    ];
}

function circleGetAddress(string $clientUrl, string $clientKey, string $chainPath, string $x, string $y, string $name): array
{
    $payload = [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'circle_getAddress',
        'params' => [[
            'scaConfiguration' => [
                'initialOwnershipConfiguration' => [
                    'weightedMultisig' => [
                        'webauthnOwners' => [[
                            'publicKeyX' => $x,
                            'publicKeyY' => $y,
                            'weight' => 1,
                        ]],
                        'thresholdWeight' => 1,
                    ],
                ],
                'scaCore' => 'circle_6900_v1',
            ],
            'metadata' => [
                'name' => $name,
                'privacy' => ['public' => true],
            ],
        ]],
    ];
    $ch = curl_init(rtrim($clientUrl, '/') . '/' . $chainPath);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $clientKey,
            'X-AppInfo: platform=web;version=1.0.16;uri=usesendra.com',
            'Origin: https://usesendra.com',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        return ['ok' => false, 'error' => $err ?: 'curl failed'];
    }
    $json = json_decode($raw, true);

    return is_array($json) ? $json : ['ok' => false, 'error' => 'bad json', 'raw' => $raw];
}

[$db] = PinConfirmBootstrap::boot();
$userModel = new User($db);
$token = trim((string) ($_GET['token'] ?? ''));
$claims = $token !== '' ? PinConfirmTokenService::verify($token) : null;
$valid = $claims !== null && in_array(($claims['mode'] ?? ''), [
    PinConfirmTokenService::MODE_APTOS_PASSKEY,
    PinConfirmTokenService::MODE_ARC_PASSKEY,
], true);
$phone = $valid ? (string) $claims['phone'] : '';
$user = ($valid && $phone !== '') ? $userModel->findByPhone($phone) : null;

if (isset($_GET['api']) && (string) $_GET['api'] === '1') {
    if (!$valid || !is_array($user)) {
        jsonOut(['success' => false, 'error' => 'Invalid or expired spike link'], 401);
    }
    $action = trim((string) ($_GET['action'] ?? 'context'));
    $aptosCredJson = json_decode((string) ($user['aptos_passkey_credential_json'] ?? '{}'), true);
    if (!is_array($aptosCredJson)) {
        $aptosCredJson = [];
    }
    $parsed = parseAptosPubkey($aptosCredJson);
    $circle = circleCfg();

    if ($action === 'context') {
        $derived = null;
        if ($parsed !== null) {
            $derived = circleGetAddress(
                $circle['clientUrl'],
                $circle['clientKey'],
                $circle['chainPath'],
                $parsed['x'],
                $parsed['y'],
                'spike-from-aptos-' . substr($phone, -4)
            );
        }
        jsonOut([
            'success' => true,
            'phone' => $phone,
            'aptos_passkey_address' => AptosAddress::passkeyFromUser($user),
            'aptos_credential_id' => (string) ($user['aptos_passkey_credential_id'] ?? ''),
            'arc_passkey_address' => ArcAddress::passkeyFromUser($user),
            'arc_credential_id' => (string) ($user['arc_passkey_credential_id'] ?? ''),
            'stellar_credential_id' => (string) ($user['stellar_passkey_credential_id'] ?? ''),
            'aptos_pubkey' => $parsed,
            'circle' => [
                'clientUrl' => $circle['clientUrl'],
                'chainPath' => $circle['chainPath'],
                'clientKey' => $circle['clientKey'],
            ],
            'circle_address_from_aptos_key' => $derived['result']['address'] ?? null,
            'circle_raw' => $derived,
            'same_as_existing_arc' => isset($derived['result']['address'])
                && strcasecmp((string) $derived['result']['address'], (string) ArcAddress::passkeyFromUser($user)) === 0,
        ]);
    }

    jsonOut(['success' => false, 'error' => 'Unknown action'], 400);
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Passkey unify spike · Sendra</title>
  <style>
    body{font-family:ui-sans-serif,system-ui,sans-serif;margin:0;padding:24px;background:#0b1220;color:#e8eefc}
    .card{max-width:640px;margin:0 auto;background:#121a2b;border-radius:16px;padding:20px;border:1px solid #243049}
    h1{font-size:1.2rem;margin:0 0 8px}
    p,li{font-size:.92rem;line-height:1.45;color:#c5d0e6}
    button{display:block;width:100%;margin:8px 0;padding:14px;border:0;border-radius:12px;background:#3b82f6;color:#fff;font-weight:600}
    button.secondary{background:#334155}
    pre{white-space:pre-wrap;word-break:break-word;background:#0b1220;padding:12px;border-radius:10px;font-size:.75rem;max-height:320px;overflow:auto}
    .ok{color:#4ade80}.bad{color:#f87171}.muted{color:#94a3b8}
  </style>
</head>
<body>
  <div class="card">
    <h1>Arc unify spike</h1>
    <?php if (!$valid || !is_array($user)): ?>
      <p class="bad">Invalid or expired link. Ask Sendra for a new spike URL.</p>
    <?php else: ?>
      <p>Phone <code><?= h($phone) ?></code>. Tests whether the <strong>Aptos</strong> passkey can drive a Circle Arc smart account without a separate Arc Register.</p>
      <ol>
        <li>Load server-side derivation (no Face ID)</li>
        <li>Circle Login with Aptos credentialId</li>
        <li>Local WebAuthn get() with Aptos credentialId</li>
      </ol>
      <button type="button" id="btn-context">1. Load context + derive Arc from Aptos key</button>
      <button type="button" id="btn-login" class="secondary" disabled>2. Circle Login (Aptos credentialId)</button>
      <button type="button" id="btn-get" class="secondary" disabled>3. Device get() Aptos passkey</button>
      <p id="status" class="muted">Ready.</p>
      <pre id="out">{}</pre>
    <?php endif; ?>
  </div>
<?php if ($valid && is_array($user)): ?>
<script type="module">
const token = <?= json_encode($token) ?>;
const api = (action) => `passkey-unify-spike.php?api=1&token=${encodeURIComponent(token)}&action=${encodeURIComponent(action)}`;
const out = document.getElementById('out');
const status = document.getElementById('status');
let ctx = null;

function show(obj) {
  out.textContent = typeof obj === 'string' ? obj : JSON.stringify(obj, null, 2);
}
function setStatus(msg, cls) {
  status.className = cls || 'muted';
  status.textContent = msg;
}
function b64urlToBuf(id) {
  const b64 = String(id).replace(/-/g, '+').replace(/_/g, '/');
  const pad = b64 + '==='.slice((b64.length + 3) % 4);
  return Uint8Array.from(atob(pad), (c) => c.charCodeAt(0));
}
function bufToB64url(buf) {
  let s = '';
  const bytes = new Uint8Array(buf);
  for (let i = 0; i < bytes.length; i++) s += String.fromCharCode(bytes[i]);
  return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
}
async function circleRpc(url, clientKey, method, params) {
  const res = await fetch(url, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      Authorization: `Bearer ${clientKey}`,
      'X-AppInfo': 'platform=web;version=1.0.16;uri=usesendra.com',
    },
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }),
  });
  return res.json();
}

document.getElementById('btn-context').onclick = async () => {
  setStatus('Loading…');
  const res = await fetch(api('context'));
  ctx = await res.json();
  show({
    aptos_passkey_address: ctx.aptos_passkey_address,
    aptos_credential_id: ctx.aptos_credential_id,
    arc_passkey_address: ctx.arc_passkey_address,
    arc_credential_id: ctx.arc_credential_id,
    stellar_credential_id: ctx.stellar_credential_id,
    circle_address_from_aptos_key: ctx.circle_address_from_aptos_key,
    same_as_existing_arc: ctx.same_as_existing_arc,
  });
  if (!ctx.success) {
    setStatus(ctx.error || 'Failed', 'bad');
    return;
  }
  setStatus(
    ctx.same_as_existing_arc
      ? 'Aptos key derives the SAME Arc address as stored.'
      : `Aptos key → Circle SA ${ctx.circle_address_from_aptos_key} ≠ stored Arc ${ctx.arc_passkey_address}. Address derivation works without Circle Register.`,
    'ok'
  );
  document.getElementById('btn-login').disabled = false;
  document.getElementById('btn-get').disabled = false;
};

document.getElementById('btn-login').onclick = async () => {
  if (!ctx?.circle) return;
  setStatus('Circle Login with Aptos credentialId — approve Face ID…');
  try {
    const opts = await circleRpc(ctx.circle.clientUrl, ctx.circle.clientKey, 'rp_getLoginOptions', [ctx.aptos_credential_id]);
    if (opts.error) throw new Error(JSON.stringify(opts.error));
    const challenge = b64urlToBuf(opts.result.challenge);
    const allow = opts.result.allowCredentials?.length
      ? opts.result.allowCredentials.map((c) => ({ type: 'public-key', id: b64urlToBuf(c.id) }))
      : [{ type: 'public-key', id: b64urlToBuf(ctx.aptos_credential_id) }];
    const assertion = await navigator.credentials.get({
      publicKey: {
        challenge,
        rpId: opts.result.rpId || location.hostname,
        userVerification: opts.result.userVerification || 'required',
        allowCredentials: allow,
        timeout: opts.result.timeout || 300000,
      },
    });
    const credPayload = {
      id: assertion.id,
      rawId: bufToB64url(assertion.rawId),
      type: assertion.type,
      response: {
        clientDataJSON: bufToB64url(assertion.response.clientDataJSON),
        authenticatorData: bufToB64url(assertion.response.authenticatorData),
        signature: bufToB64url(assertion.response.signature),
        userHandle: assertion.response.userHandle ? bufToB64url(assertion.response.userHandle) : null,
      },
    };
    const verify = await circleRpc(ctx.circle.clientUrl, ctx.circle.clientKey, 'rp_getLoginVerification', [credPayload]);
    show({ step: 'circle_login', assertionId: assertion.id, verify });
    if (verify.error) {
      setStatus('Face ID OK, but Circle Login verification FAILED — RP does not know this Aptos credential.', 'bad');
    } else {
      setStatus('Circle Login verification PASSED with Aptos credential — unify is viable.', 'ok');
    }
  } catch (e) {
    show({ step: 'circle_login_fail', error: String(e?.message || e) });
    setStatus('Circle Login flow failed.', 'bad');
  }
};

document.getElementById('btn-get').onclick = async () => {
  if (!ctx?.aptos_credential_id) return;
  setStatus('navigator.credentials.get with Aptos credentialId — approve Face ID…');
  try {
    const raw = b64urlToBuf(ctx.aptos_credential_id);
    const challenge = crypto.getRandomValues(new Uint8Array(32));
    const assertion = await navigator.credentials.get({
      publicKey: {
        challenge,
        rpId: location.hostname,
        userVerification: 'required',
        allowCredentials: [{ type: 'public-key', id: raw }],
      },
    });
    show({ step: 'device_get_ok', id: assertion?.id });
    setStatus('Device can assert with Aptos credentialId on usesendra.com.', 'ok');
  } catch (e) {
    show({ step: 'device_get_fail', error: String(e?.message || e) });
    setStatus('Device get() failed for Aptos credentialId.', 'bad');
  }
};
</script>
<?php endif; ?>
</body>
</html>
