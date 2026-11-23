<?php

declare(strict_types=1);

/**
 * Render redesigned buy + sell receipts and send them over WhatsApp for QA.
 *
 *   php src/scripts/send_receipt_redesign_tests.php 2348164727987
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/config/bootstrap_env.php';

use App\Services\SendraPayoutReceiptImageService;
use App\Services\WhatsAppService;

$phone = preg_replace('/\D+/', '', (string) ($argv[1] ?? '2348164727987')) ?: '2348164727987';

$access = (string) ($_ENV['WHATSAPP_ACCESS_TOKEN'] ?? getenv('WHATSAPP_ACCESS_TOKEN') ?: '');
$phoneNumberId = (string) ($_ENV['WHATSAPP_APTOS_PHONE_NUMBER_ID'] ?? getenv('WHATSAPP_APTOS_PHONE_NUMBER_ID') ?: '');
if ($access === '' || $phoneNumberId === '') {
    fwrite(STDERR, "Missing WHATSAPP_ACCESS_TOKEN or WHATSAPP_APTOS_PHONE_NUMBER_ID\n");
    exit(3);
}

$outDir = dirname(__DIR__, 2) . '/var/receipts';
if (!is_dir($outDir)) {
    mkdir($outDir, 0755, true);
}

$sell = [
    'bank_name' => 'Access Bank',
    'account_name' => 'Victor K. Ozieh',
    'account_number' => '9076553934',
    'sender_name' => 'UseSendra LTD',
    'display_reference' => 'SND-4F2K-9QXT',
    'withdraw_asset' => 'USDC',
    'withdraw_amount' => 5,
    'amount_ngn' => 6782.60,
    'conversion_rate' => '₦1,376.97 / USDC',
    'completed_at' => '10 Nov 2026, 1:33 PM WAT',
    'status_label' => 'Successful',
];

$buy = [
    'bank_name' => 'Flutterwave MFB',
    'account_name' => 'SENDRAUSER',
    'account_number' => '9076553934',
    'display_reference' => 'SND-4F2K-9QXT',
    'receive_asset' => 'USDC',
    'receive_amount' => 30.000412,
    'amount_ngn' => 42355.00,
    'conversion_rate' => '₦1,392.20 / USDC',
    'completed_at' => '10 Nov 2026, 1:33 PM WAT',
    'status_label' => 'Successful',
    'payment_method' => 'Bank transfer',
];

$wa = (new WhatsAppService($access, $phoneNumberId))->allowOutsideMessagingWindow(true);

$jobs = [
    'sell' => [
        'model' => $sell,
        'render' => static fn (array $m): ?string => SendraPayoutReceiptImageService::renderToTempFile($m),
        'caption' => '✅ Sendra — sell receipt (redesign test)',
        'file' => $outDir . '/sendra_receipt_redesign_sell.png',
    ],
    'buy' => [
        'model' => $buy,
        'render' => static fn (array $m): ?string => SendraPayoutReceiptImageService::renderBuyToTempFile($m),
        'caption' => '✅ Sendra — buy receipt (redesign test)',
        'file' => $outDir . '/sendra_receipt_redesign_buy.png',
    ],
];

foreach ($jobs as $kind => $job) {
    $png = ($job['render'])($job['model']);
    if ($png === null || !is_readable($png)) {
        fwrite(STDERR, "Failed to render {$kind} receipt\n");
        exit(1);
    }
    if (!@rename($png, $job['file'])) {
        copy($png, $job['file']);
        @unlink($png);
    }
    echo "Wrote {$job['file']}\n";

    $res = $wa->sendImage($phone, $job['file'], $job['caption']);
    if ($res === false) {
        fwrite(STDERR, "Failed to send {$kind} receipt to {$phone}\n");
        exit(5);
    }
    $ok = is_array($res) ? !empty($res['success']) : true;
    if (!$ok) {
        fwrite(STDERR, "WhatsApp API error sending {$kind}: " . json_encode($res) . "\n");
        exit(6);
    }
    echo "Sent {$kind} receipt to {$phone}\n";
}

echo "Done.\n";
