<?php

declare(strict_types=1);

/**
 * Generate Sendra-controlled voucher escrow wallets and print env lines to save.
 *
 * Usage:
 *   php /var/www/sendra/wallet/src/scripts/generate_voucher_escrow_wallet.php
 *   php /var/www/sendra/wallet/src/scripts/generate_voucher_escrow_wallet.php aptos
 *   php /var/www/sendra/wallet/src/scripts/generate_voucher_escrow_wallet.php stellar
 *   php /var/www/sendra/wallet/src/scripts/generate_voucher_escrow_wallet.php arc
 *   php /var/www/sendra/wallet/src/scripts/generate_voucher_escrow_wallet.php all
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/config/bootstrap_env.php';

$secret = trim((string) ($_ENV['INTERNAL_API_SECRET'] ?? getenv('INTERNAL_API_SECRET') ?: ''));
if ($secret === '') {
    fwrite(STDERR, "INTERNAL_API_SECRET is not set.\n");
    exit(1);
}

$which = strtolower(trim((string) ($argv[1] ?? 'all')));
if ($which === '') {
    $which = 'all';
}
$targets = $which === 'all' ? ['aptos', 'stellar', 'arc'] : [$which];
foreach ($targets as $chain) {
    if (!in_array($chain, ['aptos', 'stellar', 'arc'], true)) {
        fwrite(STDERR, "Unknown chain: {$chain}\n");
        exit(1);
    }
}

/**
 * @return array{success: bool, error?: string, body?: array<string, mixed>}
 */
function createEscrow(string $url, string $secret, string $phone): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['phone_number' => $phone]),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-Internal-Secret: ' . $secret,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
    ]);
    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = $errno ? curl_error($ch) : '';
    curl_close($ch);

    $decoded = json_decode((string) $raw, true);
    if (!is_array($decoded) || empty($decoded['success'])) {
        return [
            'success' => false,
            'error' => $error !== '' ? $error : ('bad response: ' . (string) $raw),
        ];
    }

    return ['success' => true, 'body' => $decoded];
}

echo "Save these env values:\n\n";

foreach ($targets as $chain) {
    if ($chain === 'aptos') {
        $url = 'http://127.0.0.1:3001/accounts/create';
        $out = createEscrow($url, $secret, 'voucher_escrow_wallet');
        if (!$out['success']) {
            fwrite(STDERR, "Aptos escrow create failed: {$out['error']}\n");
            exit(1);
        }
        $body = $out['body'];
        echo 'SENDRA_VOUCHER_ESCROW_ADDRESS=' . (string) ($body['aptos_address'] ?? '') . PHP_EOL;
        echo 'SENDRA_VOUCHER_ESCROW_ENCRYPTED_PRIVATE_KEY=' . (string) ($body['encrypted_private_key'] ?? '') . PHP_EOL;
        echo PHP_EOL;
        continue;
    }

    if ($chain === 'stellar') {
        $base = rtrim((string) ($_ENV['STELLAR_SERVICE_URL'] ?? getenv('STELLAR_SERVICE_URL') ?: 'http://127.0.0.1:3002'), '/');
        $out = createEscrow($base . '/accounts/create', $secret, 'voucher_escrow_stellar');
        if (!$out['success']) {
            fwrite(STDERR, "Stellar escrow create failed: {$out['error']}\n");
            exit(1);
        }
        $body = $out['body'];
        echo 'SENDRA_VOUCHER_ESCROW_STELLAR_ADDRESS=' . (string) ($body['stellar_address'] ?? '') . PHP_EOL;
        echo 'SENDRA_VOUCHER_ESCROW_STELLAR_ENCRYPTED_PRIVATE_KEY=' . (string) ($body['encrypted_stellar_private_key'] ?? '') . PHP_EOL;
        echo PHP_EOL;
        continue;
    }

    $base = rtrim((string) ($_ENV['ARC_SERVICE_URL'] ?? getenv('ARC_SERVICE_URL') ?: 'http://127.0.0.1:3003'), '/');
    $out = createEscrow($base . '/accounts/create', $secret, 'voucher_escrow_arc');
    if (!$out['success']) {
        fwrite(STDERR, "Arc escrow create failed: {$out['error']}\n");
        exit(1);
    }
    $body = $out['body'];
    echo 'SENDRA_VOUCHER_ESCROW_ARC_ADDRESS=' . (string) ($body['arc_address'] ?? '') . PHP_EOL;
    echo 'SENDRA_VOUCHER_ESCROW_ARC_ENCRYPTED_PRIVATE_KEY=' . (string) ($body['encrypted_arc_private_key'] ?? '') . PHP_EOL;
    echo PHP_EOL;
}
