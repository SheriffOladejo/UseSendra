<?php

declare(strict_types=1);

/**
 * OS-aware redirect to the passkey setup YouTube tutorial.
 * Opened from the WhatsApp "Watch tutorial" CTA.
 */

$iosUrl = 'https://youtu.be/xa8Gv-V3Gw4';
$androidUrl = 'https://youtu.be/8QIrFBdTY9c';

$ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
$isIos = (bool) preg_match('/iPhone|iPad|iPod/i', $ua);
$isAndroid = (bool) preg_match('/Android/i', $ua);

if ($isIos || $isAndroid) {
    $target = $isIos ? $iosUrl : $androidUrl;
    header('Cache-Control: no-store');
    header('Location: ' . $target, true, 302);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Passkey tutorial — Sendra</title>
  <style>
    :root { color-scheme: light; }
    body {
      margin: 0;
      min-height: 100vh;
      display: grid;
      place-items: center;
      padding: 1.5rem;
      font-family: ui-sans-serif, system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
      background: #f6f7f9;
      color: #111;
    }
    main {
      max-width: 22rem;
      text-align: center;
    }
    h1 { font-size: 1.25rem; margin: 0 0 0.5rem; }
    p { margin: 0 0 1.25rem; color: #444; line-height: 1.45; }
    a {
      display: block;
      margin: 0.5rem 0;
      padding: 0.85rem 1rem;
      border-radius: 0.75rem;
      background: #111;
      color: #fff;
      text-decoration: none;
      font-weight: 600;
    }
    a.secondary { background: #fff; color: #111; border: 1px solid #ddd; }
  </style>
  <script>
    (function () {
      var ua = navigator.userAgent || '';
      var ios = /iPhone|iPad|iPod/i.test(ua);
      var android = /Android/i.test(ua);
      if (ios) location.replace(<?= json_encode($iosUrl, JSON_UNESCAPED_SLASHES) ?>);
      else if (android) location.replace(<?= json_encode($androidUrl, JSON_UNESCAPED_SLASHES) ?>);
    })();
  </script>
</head>
<body>
  <main>
    <h1>Watch the passkey tutorial</h1>
    <p>Please take a minute to watch how to set up passkeys on your device.</p>
    <a href="<?= htmlspecialchars($iosUrl, ENT_QUOTES, 'UTF-8') ?>">iPhone tutorial</a>
    <a class="secondary" href="<?= htmlspecialchars($androidUrl, ENT_QUOTES, 'UTF-8') ?>">Android tutorial</a>
  </main>
</body>
</html>
