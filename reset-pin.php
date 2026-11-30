<?php

declare(strict_types=1);

/**
 * Transaction PIN reset: Firebase phone OTP → Prembly KYC → new PIN.
 */

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config/bootstrap_env.php';
require __DIR__ . '/config/Database.php';

use App\Models\User;
use App\Services\FirebaseIdTokenService;
use App\Services\PinConfirmTokenService;
use App\Services\PinResetTokenService;
use App\Services\PinResetVerificationService;
use App\Services\PinSecurityService;
use App\Services\SendraKycPhoneMatcher;
use App\Services\SendraKycVerificationService;
use AptosV2\Bootstrap\PinConfirmBootstrap;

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

function normalizeSendraPhone(string $raw): string
{
    $digits = preg_replace('/\D+/', '', trim($raw)) ?? '';
    if ($digits === '') {
        return '';
    }
    if (str_starts_with($digits, '0') && strlen($digits) === 11) {
        $digits = '234' . substr($digits, 1);
    }
    if (strlen($digits) === 10) {
        $digits = '234' . $digits;
    }

    return $digits;
}

function findUserByAnyPhone(User $users, string $digits): ?array
{
    $candidates = array_values(array_unique(array_filter([
        $digits,
        ltrim($digits, '+'),
        str_starts_with($digits, '234') ? '0' . substr($digits, 3) : '',
    ])));
    foreach ($candidates as $c) {
        $row = $users->findByPhone($c);
        if (is_array($row) && $row !== []) {
            return $row;
        }
    }

    return null;
}

function firebaseWebConfig(): array
{
    return [
        'apiKey' => (string) ($_ENV['FIREBASE_API_KEY'] ?? getenv('FIREBASE_API_KEY') ?: ''),
        'authDomain' => (string) ($_ENV['FIREBASE_AUTH_DOMAIN'] ?? getenv('FIREBASE_AUTH_DOMAIN') ?: ''),
        'projectId' => (string) ($_ENV['FIREBASE_PROJECT_ID'] ?? getenv('FIREBASE_PROJECT_ID') ?: ''),
        'storageBucket' => (string) ($_ENV['FIREBASE_STORAGE_BUCKET'] ?? getenv('FIREBASE_STORAGE_BUCKET') ?: ''),
        'messagingSenderId' => (string) ($_ENV['FIREBASE_MESSAGING_SENDER_ID'] ?? getenv('FIREBASE_MESSAGING_SENDER_ID') ?: ''),
        'appId' => (string) ($_ENV['FIREBASE_APP_ID'] ?? getenv('FIREBASE_APP_ID') ?: ''),
        'measurementId' => (string) ($_ENV['FIREBASE_MEASUREMENT_ID'] ?? getenv('FIREBASE_MEASUREMENT_ID') ?: ''),
    ];
}

[$db, $whatsappService, $pinWeb] = (static function () {
    [$db, $whatsappService, $pinWeb] = PinConfirmBootstrap::boot();

    return [$db, $whatsappService, $pinWeb];
})();

$userModel = new User($db);
$phoneMatcher = new SendraKycPhoneMatcher();
$pinSecurity = new PinSecurityService($db);
$waUrl = PinConfirmTokenService::whatsappChatUrl();

// ─── API ─────────────────────────────────────────────────────────────────────
if (isset($_GET['api']) && (string) $_GET['api'] === '1') {
    $raw = file_get_contents('php://input') ?: '';
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        $body = $_POST;
    }
    $action = trim((string) ($body['action'] ?? $_GET['action'] ?? ''));

    if ($action === 'check_phone') {
        $phone = normalizeSendraPhone((string) ($body['phone'] ?? ''));
        if ($phone === '' || strlen($phone) < 10) {
            jsonOut(['ok' => false, 'error' => 'Enter a valid phone number with country code.'], 400);
        }
        $user = findUserByAnyPhone($userModel, $phone);
        if ($user === null) {
            jsonOut(['ok' => false, 'error' => 'No Sendra account found for that phone number.'], 404);
        }
        if (empty($user['pin_hash'])) {
            jsonOut(['ok' => false, 'error' => 'This account has no PIN yet. Open WhatsApp and set your PIN first.'], 400);
        }
        $stored = (string) ($user['phone_number'] ?? $phone);
        $cap = $pinSecurity->assertCanResetPin($stored);
        if (!$cap['ok']) {
            jsonOut(['ok' => false, 'error' => $cap['error'] ?? 'PIN reset limit reached.'], 429);
        }
        jsonOut([
            'ok' => true,
            'phone_digits' => preg_replace('/\D+/', '', $stored) ?? $phone,
            'phone_e164' => '+' . (preg_replace('/\D+/', '', $stored) ?? $phone),
            'resets_remaining' => $cap['remaining'] ?? null,
        ]);
    }

    if ($action === 'verify_otp') {
        $idToken = trim((string) ($body['id_token'] ?? ''));
        $claimed = normalizeSendraPhone((string) ($body['phone'] ?? ''));
        $firebase = new FirebaseIdTokenService();
        $verified = $firebase->verifyIdToken($idToken);
        if (!$verified['ok']) {
            jsonOut(['ok' => false, 'error' => $verified['error'] ?? 'OTP verification failed.'], 401);
        }
        $tokenPhone = (string) ($verified['phone_digits'] ?? '');
        if ($claimed !== '' && !$phoneMatcher->matches($claimed, $tokenPhone)) {
            jsonOut(['ok' => false, 'error' => 'Verified phone does not match the number you entered.'], 400);
        }
        $user = findUserByAnyPhone($userModel, $tokenPhone);
        if ($user === null) {
            jsonOut(['ok' => false, 'error' => 'No Sendra account found for that phone number.'], 404);
        }
        $stored = preg_replace('/\D+/', '', (string) ($user['phone_number'] ?? $tokenPhone)) ?? $tokenPhone;
        $cap = $pinSecurity->assertCanResetPin($stored);
        if (!$cap['ok']) {
            jsonOut(['ok' => false, 'error' => $cap['error'] ?? 'PIN reset limit reached.'], 429);
        }
        $resetToken = PinResetTokenService::issue(PinResetTokenService::STEP_OTP, $stored, 1800);
        jsonOut([
            'ok' => true,
            'reset_token' => $resetToken,
            'phone_digits' => $stored,
        ]);
    }

    if ($action === 'submit_kyc') {
        $claims = PinResetTokenService::verify((string) ($body['reset_token'] ?? ''), PinResetTokenService::STEP_OTP);
        if ($claims === null) {
            // Also accept a prior OTP token that was already upgraded? Only OTP step can submit KYC.
            $claims = PinResetTokenService::verify((string) ($body['reset_token'] ?? ''));
            if ($claims === null || $claims['step'] !== PinResetTokenService::STEP_OTP) {
                jsonOut(['ok' => false, 'error' => 'Session expired. Verify your phone again.'], 401);
            }
        }
        $phone = $claims['phone'];
        $user = findUserByAnyPhone($userModel, $phone);
        if ($user === null) {
            jsonOut(['ok' => false, 'error' => 'Account not found.'], 404);
        }

        $kyc = new PinResetVerificationService();
        $result = $kyc->verify($phone, $body);
        $storedPhone = (string) ($user['phone_number'] ?? $phone);
        $faceFile = trim((string) ($result['face_image_file'] ?? ''));
        if ($faceFile !== '') {
            $pinSecurity->recordFaceCapture(
                $storedPhone,
                $faceFile,
                (string) ($result['nin_digits'] ?? $body['nin'] ?? ''),
                !empty($result['nin_name_fallback']),
            );
        }
        if (!$result['ok']) {
            jsonOut(['ok' => false, 'error' => $result['error'] ?? 'KYC verification failed.'], 400);
        }

        $tierPromote = (new SendraKycVerificationService())->promoteTier1FromPinReset(
            $userModel,
            $whatsappService,
            $storedPhone,
            (string) ($result['full_name'] ?? $body['full_name'] ?? ''),
            (string) ($result['nin_digits'] ?? $body['nin'] ?? ''),
            (string) ($result['api_name'] ?? ''),
            (string) ($result['record_phone'] ?? ''),
        );
        if (!$tierPromote['ok']) {
            error_log('PIN reset KYC passed but Tier 1 promote failed for ' . $storedPhone . ': ' . ($tierPromote['error'] ?? ''));
        }

        $next = PinResetTokenService::issue(PinResetTokenService::STEP_KYC, $phone, 900);
        jsonOut([
            'ok' => true,
            'reset_token' => $next,
            'method' => $result['method'] ?? null,
            'kyc_tier' => $tierPromote['tier'] ?? null,
            'kyc_upgraded' => !empty($tierPromote['upgraded']),
        ]);
    }

    if ($action === 'set_pin') {
        $claims = PinResetTokenService::verify((string) ($body['reset_token'] ?? ''), PinResetTokenService::STEP_KYC);
        if ($claims === null) {
            jsonOut(['ok' => false, 'error' => 'Session expired. Start the reset again.'], 401);
        }
        $pin = preg_replace('/\D+/', '', (string) ($body['pin'] ?? '')) ?? '';
        $confirm = preg_replace('/\D+/', '', (string) ($body['pin_confirm'] ?? '')) ?? '';
        if (!preg_match('/^\d{6}$/', $pin)) {
            jsonOut(['ok' => false, 'error' => 'Enter a valid 6-digit PIN.'], 400);
        }
        if ($pin !== $confirm) {
            jsonOut(['ok' => false, 'error' => 'PIN confirmation does not match.'], 400);
        }

        $phone = $claims['phone'];
        $user = findUserByAnyPhone($userModel, $phone);
        if ($user === null) {
            jsonOut(['ok' => false, 'error' => 'Account not found.'], 404);
        }
        $storedPhone = (string) ($user['phone_number'] ?? $phone);
        $cap = $pinSecurity->assertCanResetPin($storedPhone);
        if (!$cap['ok']) {
            jsonOut(['ok' => false, 'error' => $cap['error'] ?? 'PIN reset limit reached.'], 429);
        }
        $out = $pinWeb->resetPin($storedPhone, $pin);
        if (empty($out['success'])) {
            jsonOut(['ok' => false, 'error' => $out['error'] ?? 'Could not reset PIN.'], 400);
        }
        $pinSecurity->recordPinReset($storedPhone);
        $pinSecurity->clearFailures($storedPhone);
        jsonOut(['ok' => true, 'whatsapp_url' => $waUrl]);
    }

    jsonOut(['ok' => false, 'error' => 'Unknown action.'], 400);
}

// ─── Page ────────────────────────────────────────────────────────────────────
$fb = firebaseWebConfig();
$recaptchaKey = (string) ($_ENV['FIREBASE_RECAPTCHA_SITE_KEY'] ?? getenv('FIREBASE_RECAPTCHA_SITE_KEY') ?: '');
$firebaseReady = ($fb['apiKey'] ?? '') !== '' && ($fb['projectId'] ?? '') !== '' && $recaptchaKey !== '';

header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#075E54">
    <title>Reset PIN · Sendra</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/intl-tel-input@23.1.0/build/css/intlTelInput.css">
    <style>
        :root {
            --brand: #075E54;
            --brand-dark: #054c44;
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
            margin: 0; min-height: 100vh;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background: linear-gradient(160deg, #e8f5f0 0%, var(--bg) 45%, #eef2ff 100%);
            color: var(--text); padding: 24px 16px 40px;
        }
        .wrap { max-width: 440px; margin: 0 auto; }
        .brand { display: flex; align-items: center; gap: 10px; margin-bottom: 20px; }
        .logo {
            width: 42px; height: 42px; border-radius: 12px; background: var(--brand); color: #fff;
            display: grid; place-items: center; font-weight: 700; font-size: 18px; box-shadow: var(--shadow);
        }
        .brand h1 { margin: 0; font-size: 1.15rem; font-weight: 700; }
        .brand p { margin: 2px 0 0; font-size: 0.85rem; color: var(--muted); }
        .card {
            background: var(--card); border-radius: 18px; padding: 22px 20px;
            box-shadow: var(--shadow); border: 1px solid rgba(7,94,84,0.06);
        }
        h2 {
            margin: 0 0 8px; font-size: 1.45rem; line-height: 1.25;
            font-family: Georgia, "Times New Roman", serif;
        }
        .lead { margin: 0 0 18px; color: var(--muted); font-size: 0.95rem; line-height: 1.45; }
        .steps { display: flex; gap: 6px; margin-bottom: 18px; }
        .steps span {
            flex: 1; height: 4px; border-radius: 99px; background: var(--border);
        }
        .steps span.on { background: var(--brand); }
        label { display: block; font-size: 0.8rem; font-weight: 650; margin: 0 0 6px; color: #344054; }
        .field { margin-bottom: 14px; }
        input[type="text"], input[type="tel"], input[type="password"], input[type="date"], select, textarea {
            width: 100%; border: 1.5px solid var(--border); border-radius: 12px;
            padding: 12px 14px; font-size: 1rem; background: #fff; color: var(--text);
        }
        input:focus, select:focus { outline: none; border-color: var(--brand); box-shadow: 0 0 0 3px rgba(7,94,84,0.12); }
        .pin-input { letter-spacing: 0.35em; font-size: 1.25rem !important; text-align: center; font-weight: 600; }
        .btn {
            width: 100%; border: 0; border-radius: 12px; padding: 14px 16px;
            background: var(--brand); color: #fff; font-weight: 700; font-size: 1rem;
            cursor: pointer; margin-top: 6px;
        }
        .btn:disabled { opacity: 0.55; cursor: not-allowed; }
        .btn.secondary {
            background: #fff; color: var(--brand); border: 1.5px solid var(--brand); margin-top: 10px;
        }
        .alert {
            border-radius: 12px; padding: 12px 14px; margin-bottom: 14px; font-size: 0.92rem; line-height: 1.4;
        }
        .alert-error { background: #fef3f2; border: 1px solid #fecdca; color: #b42318; }
        .alert-ok { background: #ecfdf3; border: 1px solid #abefc6; color: #067647; }
        .hint { font-size: 0.82rem; color: var(--muted); margin-top: 6px; line-height: 1.4; }
        .method-grid { display: grid; gap: 8px; margin-bottom: 14px; }
        .method-grid label.choice {
            display: flex; gap: 10px; align-items: flex-start; border: 1.5px solid var(--border);
            border-radius: 12px; padding: 12px; cursor: pointer; font-weight: 500; font-size: 0.92rem;
        }
        .method-grid label.choice.on { border-color: var(--brand); background: #f3faf7; }
        .method-grid input { margin-top: 3px; }
        .hidden { display: none !important; }
        #recaptcha-container { min-height: 1px; }
        .iti { width: 100%; }
        .footer { text-align: center; margin-top: 18px; font-size: 0.8rem; color: var(--muted); }
        video.selfie, img.preview {
            width: 100%; border-radius: 12px; background: #111; max-height: 240px; object-fit: cover;
        }
        .cam-actions { display: flex; gap: 8px; margin-top: 8px; }
        .cam-actions button { flex: 1; }
    </style>
</head>
<body>
<div class="wrap">
    <div class="brand">
        <div class="logo">S</div>
        <div>
            <h1>Sendra</h1>
            <p>Secure PIN reset</p>
        </div>
    </div>
    <div class="card">
        <div class="steps" id="progress">
            <span class="on" data-step="1"></span>
            <span data-step="2"></span>
            <span data-step="3"></span>
            <span data-step="4"></span>
        </div>
        <div id="alert" class="alert alert-error hidden"></div>

        <?php if (!$firebaseReady): ?>
            <h2>Unavailable</h2>
            <p class="lead">PIN reset is temporarily unavailable. Contact support@usesendra.com.</p>
        <?php else: ?>
            <!-- Step 1: phone -->
            <section id="step-phone">
                <h2>Reset your PIN</h2>
                <p class="lead">Enter the phone number you use on Sendra WhatsApp. We’ll text a verification code.</p>
                <div class="field">
                    <label for="phone">Sendra phone number</label>
                    <input id="phone" type="tel" autocomplete="tel" placeholder="8012345678">
                </div>
                <div id="recaptcha-host"><div id="recaptcha-container"></div></div>
                <button class="btn" id="btn-send-otp" type="button">Send code</button>
            </section>

            <!-- Step 2: OTP -->
            <section id="step-otp" class="hidden">
                <h2>Enter code</h2>
                <p class="lead">We sent an SMS code to <strong id="otp-phone-label"></strong>.</p>
                <div class="field">
                    <label for="otp">6-digit code</label>
                    <input class="pin-input" id="otp" type="text" inputmode="numeric" maxlength="6" autocomplete="one-time-code" placeholder="••••••">
                </div>
                <button class="btn" id="btn-verify-otp" type="button">Verify code</button>
                <button class="btn secondary" id="btn-resend" type="button">Resend code</button>
            </section>

            <!-- Step 3: KYC -->
            <section id="step-kyc" class="hidden">
                <h2>Verify your identity</h2>
                <p class="lead">Confirm it’s you before creating a new PIN. Prefer <strong>NIN with face</strong> if your NIN phone no longer matches Sendra — passport/license still check NIN phone.</p>
                <div class="field">
                    <label for="full_name">Full name</label>
                    <input id="full_name" type="text" autocomplete="name" placeholder="Exactly as on your NIN">
                </div>
                <div class="field">
                    <label for="nin">NIN</label>
                    <input id="nin" type="text" inputmode="numeric" maxlength="11" placeholder="11-digit NIN">
                </div>
                <div class="field">
                    <label>ID method</label>
                    <div class="method-grid" id="method-grid">
                        <label class="choice on"><input type="radio" name="method" value="drivers_license" checked>
                            <span><strong>Driver’s license</strong><br><span class="hint">Upload a photo of your license</span></span></label>
                        <label class="choice"><input type="radio" name="method" value="passport">
                            <span><strong>International passport</strong><br><span class="hint">Passport number + NIN + date of birth</span></span></label>
                        <label class="choice"><input type="radio" name="method" value="nin_face">
                            <span><strong>NIN with face</strong><br><span class="hint">Live selfie matched to your NIN — works even if NIN phone differs</span></span></label>
                    </div>
                </div>
                <div class="field method-panel" data-for="drivers_license,passport">
                    <label for="dob">Date of birth</label>
                    <input id="dob" type="date">
                </div>
                <div class="field method-panel" data-for="drivers_license">
                    <label for="license_number">License number</label>
                    <input id="license_number" type="text" placeholder="License number">
                </div>
                <div class="field method-panel" data-for="drivers_license">
                    <label>License photo</label>
                    <input id="license_file" type="file" accept="image/jpeg,image/png,image/*" capture="environment">
                    <p class="hint">Clear photo of the front of your driver’s license.</p>
                </div>
                <div class="field method-panel hidden" data-for="passport">
                    <label for="passport_number">Passport number</label>
                    <input id="passport_number" type="text" placeholder="e.g. A00400000">
                </div>
                <div class="field method-panel hidden" data-for="nin_face">
                    <label>Selfie (live)</label>
                    <video class="selfie" id="selfie-video" playsinline autoplay muted></video>
                    <canvas id="selfie-canvas" class="hidden"></canvas>
                    <img class="preview hidden" id="selfie-preview" alt="Selfie preview">
                    <div class="cam-actions">
                        <button class="btn secondary" type="button" id="btn-start-cam">Start camera</button>
                        <button class="btn secondary" type="button" id="btn-capture">Capture</button>
                    </div>
                    <p class="hint">Face the camera in good light. This is matched to your NIN photo.</p>
                </div>
                <button class="btn" id="btn-kyc" type="button">Continue</button>
            </section>

            <!-- Step 4: new PIN -->
            <section id="step-pin" class="hidden">
                <h2>Create a new PIN</h2>
                <p class="lead">Choose a new 6-digit transaction PIN.</p>
                <div class="field">
                    <label for="pin">New PIN</label>
                    <input class="pin-input" id="pin" type="password" inputmode="numeric" maxlength="6" autocomplete="new-password">
                </div>
                <div class="field">
                    <label for="pin_confirm">Confirm PIN</label>
                    <input class="pin-input" id="pin_confirm" type="password" inputmode="numeric" maxlength="6" autocomplete="new-password">
                </div>
                <button class="btn" id="btn-set-pin" type="button">Save new PIN</button>
            </section>

            <section id="step-done" class="hidden">
                <h2>PIN reset</h2>
                <div class="alert alert-ok">Your transaction PIN was updated. Return to WhatsApp to continue.</div>
                <a class="btn" id="wa-link" href="<?= h($waUrl) ?>">Open WhatsApp</a>
            </section>
        <?php endif; ?>
    </div>
    <p class="footer">Your PIN is verified securely and is not saved in WhatsApp chat.</p>
</div>

<?php if ($firebaseReady): ?>
<script src="https://cdn.jsdelivr.net/npm/intl-tel-input@23.1.0/build/js/intlTelInput.min.js"></script>
<script type="module">
import { initializeApp } from "https://www.gstatic.com/firebasejs/10.7.1/firebase-app.js";
import { initializeAppCheck, ReCaptchaEnterpriseProvider } from "https://www.gstatic.com/firebasejs/10.7.1/firebase-app-check.js";
import { getAuth, RecaptchaVerifier, signInWithPhoneNumber } from "https://www.gstatic.com/firebasejs/10.7.1/firebase-auth.js";

const firebaseConfig = <?= json_encode($fb, JSON_UNESCAPED_SLASHES) ?>;
const recaptchaSiteKey = <?= json_encode($recaptchaKey) ?>;
const apiUrl = "reset-pin.php?api=1";

const app = initializeApp(firebaseConfig);
initializeAppCheck(app, {
  provider: new ReCaptchaEnterpriseProvider(recaptchaSiteKey),
  isTokenAutoRefreshEnabled: true,
});
const auth = getAuth(app);

const phoneInput = document.getElementById("phone");
const iti = window.intlTelInput(phoneInput, {
  initialCountry: "ng",
  preferredCountries: ["ng", "gh", "ke", "za", "us", "gb"],
  utilsScript: "https://cdn.jsdelivr.net/npm/intl-tel-input@23.1.0/build/js/utils.js",
  separateDialCode: true,
});

let confirmationResult = null;
let resetToken = null;
let e164Phone = null;
let faceDataUrl = null;
let camStream = null;

const alertEl = document.getElementById("alert");
function showError(msg) {
  alertEl.textContent = msg || "Something went wrong.";
  alertEl.classList.remove("hidden", "alert-ok");
  alertEl.classList.add("alert-error");
}
function clearAlert() {
  alertEl.classList.add("hidden");
  alertEl.textContent = "";
}
function setStep(name) {
  ["phone","otp","kyc","pin","done"].forEach((s) => {
    document.getElementById("step-" + s)?.classList.toggle("hidden", s !== name);
  });
  const map = { phone: 1, otp: 2, kyc: 3, pin: 4, done: 4 };
  const n = map[name] || 1;
  document.querySelectorAll("#progress span").forEach((el) => {
    el.classList.toggle("on", Number(el.dataset.step) <= n);
  });
  clearAlert();
  window.scrollTo({ top: 0, behavior: "smooth" });
}
async function api(action, payload) {
  const res = await fetch(apiUrl, {
    method: "POST",
    headers: { "Content-Type": "application/json", "Accept": "application/json" },
    body: JSON.stringify({ action, ...payload }),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || !data.ok) {
    throw new Error(data.error || "Request failed.");
  }
  return data;
}
function resetRecaptcha() {
  try { window.__sendraRecaptcha?.clear(); } catch (_) {}
  window.__sendraRecaptcha = null;
  const host = document.getElementById("recaptcha-host");
  if (host) host.innerHTML = '<div id="recaptcha-container"></div>';
}
function ensureRecaptcha() {
  if (window.__sendraRecaptcha) return window.__sendraRecaptcha;
  if (!document.getElementById("recaptcha-container")) {
    const host = document.getElementById("recaptcha-host");
    if (host) host.innerHTML = '<div id="recaptcha-container"></div>';
  }
  window.__sendraRecaptcha = new RecaptchaVerifier(auth, "recaptcha-container", { size: "invisible" });
  return window.__sendraRecaptcha;
}
function friendlyAuthError(err) {
  const code = err?.code || "";
  const msg = err?.message || String(err || "");
  if (code === "auth/billing-not-enabled" || /billing-not-enabled/i.test(msg)) {
    return "SMS verification needs Firebase Blaze billing enabled on this project. Upgrade the Firebase project to Blaze (pay-as-you-go), then try again. Test numbers still need Blaze enabled.";
  }
  if (/already been rendered/i.test(msg)) {
    return "Security check failed to load. Tap Send code again.";
  }
  if (code === "auth/too-many-requests") {
    return "Too many attempts. Wait a few minutes and try again.";
  }
  if (code === "auth/invalid-phone-number") {
    return "That phone number looks invalid. Check the country code and try again.";
  }
  return msg.replace(/^Firebase:\s*/i, "").replace(/\s*\(auth\/[^)]+\)\.?/i, "").trim() || "Could not send code.";
}
async function sendOtp() {
  clearAlert();
  const btn = document.getElementById("btn-send-otp");
  const prev = btn.textContent;
  btn.disabled = true;
  btn.textContent = "Sending…";
  try {
    if (!iti.isValidNumber()) {
      throw new Error("Enter a valid phone number with country code.");
    }
    e164Phone = iti.getNumber(); // +234...
    await api("check_phone", { phone: e164Phone });
    resetRecaptcha();
    const verifier = ensureRecaptcha();
    confirmationResult = await signInWithPhoneNumber(auth, e164Phone, verifier);
    document.getElementById("otp-phone-label").textContent = e164Phone;
    setStep("otp");
  } catch (err) {
    resetRecaptcha();
    showError(friendlyAuthError(err));
  } finally {
    btn.disabled = false;
    btn.textContent = prev;
  }
}
async function verifyOtp() {
  clearAlert();
  const btn = document.getElementById("btn-verify-otp");
  const prev = btn.textContent;
  btn.disabled = true;
  btn.textContent = "Verifying…";
  try {
    const code = (document.getElementById("otp").value || "").replace(/\D/g, "");
    if (code.length < 6) throw new Error("Enter the 6-digit SMS code.");
    if (!confirmationResult) throw new Error("Request a new code.");
    const cred = await confirmationResult.confirm(code);
    const idToken = await cred.user.getIdToken(true);
    const data = await api("verify_otp", { id_token: idToken, phone: e164Phone });
    resetToken = data.reset_token;
    setStep("kyc");
    syncMethodPanels();
  } catch (err) {
    showError(friendlyAuthError(err));
  } finally {
    btn.disabled = false;
    btn.textContent = prev;
  }
}
function selectedMethod() {
  return document.querySelector('input[name="method"]:checked')?.value || "drivers_license";
}
function syncMethodPanels() {
  const method = selectedMethod();
  document.querySelectorAll("#method-grid .choice").forEach((el) => {
    el.classList.toggle("on", el.querySelector("input")?.checked);
  });
  document.querySelectorAll(".method-panel").forEach((panel) => {
    const allow = (panel.dataset.for || "").split(",");
    panel.classList.toggle("hidden", !allow.includes(method));
  });
}
document.getElementById("method-grid")?.addEventListener("change", syncMethodPanels);

function fileToDataUrl(file) {
  return new Promise((resolve, reject) => {
    if (!file) return reject(new Error("Choose a license photo."));
    if (file.size > 5 * 1024 * 1024) return reject(new Error("Image must be under 5 MB."));
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result || ""));
    reader.onerror = () => reject(new Error("Could not read image."));
    reader.readAsDataURL(file);
  });
}
async function startCam() {
  clearAlert();
  try {
    if (camStream) camStream.getTracks().forEach((t) => t.stop());
    camStream = await navigator.mediaDevices.getUserMedia({
      video: { facingMode: "user" },
      audio: false,
    });
    const video = document.getElementById("selfie-video");
    video.srcObject = camStream;
    video.classList.remove("hidden");
    document.getElementById("selfie-preview").classList.add("hidden");
    faceDataUrl = null;
  } catch (err) {
    showError("Camera permission is required for NIN face verification.");
  }
}
function captureSelfie() {
  const video = document.getElementById("selfie-video");
  const canvas = document.getElementById("selfie-canvas");
  if (!video.srcObject) {
    showError("Start the camera first.");
    return;
  }
  canvas.width = video.videoWidth || 640;
  canvas.height = video.videoHeight || 480;
  canvas.getContext("2d").drawImage(video, 0, 0, canvas.width, canvas.height);
  faceDataUrl = canvas.toDataURL("image/jpeg", 0.92);
  const preview = document.getElementById("selfie-preview");
  preview.src = faceDataUrl;
  preview.classList.remove("hidden");
  video.classList.add("hidden");
  if (camStream) {
    camStream.getTracks().forEach((t) => t.stop());
    camStream = null;
  }
}
async function submitKyc() {
  clearAlert();
  const btn = document.getElementById("btn-kyc");
  btn.disabled = true;
  try {
    const method = selectedMethod();
    const payload = {
      reset_token: resetToken,
      full_name: document.getElementById("full_name").value.trim(),
      nin: document.getElementById("nin").value.trim(),
      method,
      dob: document.getElementById("dob").value.trim(),
      license_number: document.getElementById("license_number").value.trim(),
      passport_number: document.getElementById("passport_number").value.trim(),
    };
    if (method === "drivers_license") {
      const file = document.getElementById("license_file").files?.[0];
      payload.id_image = await fileToDataUrl(file);
    }
    if (method === "nin_face") {
      if (!faceDataUrl) throw new Error("Capture a selfie first.");
      payload.face_image = faceDataUrl;
    }
    const data = await api("submit_kyc", payload);
    resetToken = data.reset_token;
    setStep("pin");
  } catch (err) {
    showError(err.message || String(err));
  } finally {
    btn.disabled = false;
  }
}
async function setPin() {
  clearAlert();
  const btn = document.getElementById("btn-set-pin");
  btn.disabled = true;
  try {
    const pin = (document.getElementById("pin").value || "").replace(/\D/g, "");
    const pin_confirm = (document.getElementById("pin_confirm").value || "").replace(/\D/g, "");
    const data = await api("set_pin", { reset_token: resetToken, pin, pin_confirm });
    if (data.whatsapp_url) document.getElementById("wa-link").href = data.whatsapp_url;
    setStep("done");
  } catch (err) {
    showError(err.message || String(err));
  } finally {
    btn.disabled = false;
  }
}

document.getElementById("btn-send-otp")?.addEventListener("click", sendOtp);
document.getElementById("btn-resend")?.addEventListener("click", () => { setStep("phone"); });
document.getElementById("btn-verify-otp")?.addEventListener("click", verifyOtp);
document.getElementById("btn-kyc")?.addEventListener("click", submitKyc);
document.getElementById("btn-set-pin")?.addEventListener("click", setPin);
document.getElementById("btn-start-cam")?.addEventListener("click", startCam);
document.getElementById("btn-capture")?.addEventListener("click", captureSelfie);
syncMethodPanels();
</script>
<?php endif; ?>
</body>
</html>
