<?php

/**
 * Poll 1Click for incoming cross-chain deposits (Solana/Base/Arbitrum/etc → Aptos).
 *
 * Crontab example (every minute):
 *   * * * * * php /var/www/sendra/wallet/src/scripts/cron_oneclick_deposit_poll.php >> /var/log/oneclick_deposit_poll.log 2>&1
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/config/bootstrap_env.php';
require dirname(__DIR__, 2) . '/config/Database.php';

$bots = require dirname(__DIR__, 2) . '/config/Bots.php';
$aptosPhoneId = $_ENV['WHATSAPP_APTOS_PHONE_NUMBER_ID'] ?? getenv('WHATSAPP_APTOS_PHONE_NUMBER_ID') ?: '851265871413834';
$bot = $bots[$aptosPhoneId] ?? null;
if ($bot === null) {
    fwrite(STDERR, "Unknown WHATSAPP_APTOS_PHONE_NUMBER_ID\n");
    exit(1);
}

$db = Database::getInstance($bot['db_config'], false)->getConnection();
$access = $_ENV['WHATSAPP_ACCESS_TOKEN'] ?? getenv('WHATSAPP_ACCESS_TOKEN') ?: '';

$oneClick = new \App\Services\SendraOneClickService();
if (!$oneClick->isConfigured()) {
    echo "SENDRA_ONECLICK_JWT not set; nothing to do.\n";
    exit(0);
}

$stmt = $db->query("
    SELECT pt.id, pt.user_phone, pt.amount, pt.currency, pt.human_description, pt.created_at
    FROM pending_transactions pt
    WHERE pt.tx_type IN ('deposit_1click_solana', 'deposit_1click_crosschain')
      AND pt.status = 'pending'
");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($rows)) {
    echo "No pending cross-chain deposit transactions found.\n";
    exit(0);
}

foreach ($rows as $row) {
    $meta = json_decode((string) ($row['human_description'] ?? ''), true);
    if (!is_array($meta)) {
        continue;
    }

    $depositAddress = (string) ($meta['deposit_address'] ?? '');
    if ($depositAddress === '') {
        continue;
    }

    $phone = (string) ($row['user_phone'] ?? '');
    $asset = (string) ($row['currency'] ?? 'USDC');
    $phoneId = \AptosV2\Support\WhatsAppBotResolver::resolvePhoneNumberIdForOutbound(
        $db,
        $phone,
        $meta,
        $aptosPhoneId
    );
    if ($phoneId === '') {
        $phoneId = $aptosPhoneId;
    }
    $userWa = new \App\Services\WhatsAppService($access, $phoneId);

    $st = $oneClick->getStatus($depositAddress);
    if (!($st['success'] ?? false) || !is_array($st['parsed'] ?? null)) {
        continue;
    }

    $parsed = $st['parsed'];
    $status = strtoupper((string) ($parsed['status'] ?? ''));

    if (in_array($status, ['SUCCESS', 'SUCCESSFUL', 'COMPLETED'], true)) {
        $swapDetails = $parsed['swapDetails'] ?? [];
        $receivedAmount = $swapDetails['amountOutFormatted']
            ?? $parsed['quoteResponse']['quote']['amountOutFormatted']
            ?? (string) $row['amount'];

        $network = (string) ($meta['network'] ?? 'Solana');
        $txHash = (string) (
            $swapDetails['destinationTxHash']
            ?? $swapDetails['destinationChainTxHashes'][0]
            ?? $parsed['destinationTxHash']
            ?? ''
        );

        $meta['oneclick_swap_status'] = $status;
        $meta['oneclick_completed_at'] = gmdate('c');
        $meta['received_amount'] = $receivedAmount;

        $up = $db->prepare(
            "UPDATE pending_transactions
             SET status = 'confirmed', tx_hash = ?, human_description = ?
             WHERE id = ?"
        );
        $up->execute([
            $txHash !== '' ? substr($txHash, 0, 100) : null,
            json_encode($meta, JSON_UNESCAPED_UNICODE),
            $row['id'],
        ]);

        // Aptos indexer usually records the inbound credit; insert only if missing.
        if ($phone !== '' && $txHash !== '') {
            try {
                $exists = $db->prepare(
                    'SELECT 1 FROM transaction_history WHERE user_phone = ? AND tx_hash = ? LIMIT 1'
                );
                $exists->execute([$phone, $txHash]);
                if ($exists->fetchColumn() === false) {
                    $histId = bin2hex(random_bytes(16));
                    $txh = $db->prepare('
                        INSERT INTO transaction_history
                            (id, user_phone, direction, amount, currency, chain, status, aptos_address, counterparty, tx_hash, created_at)
                        VALUES
                            (?, ?, \'in\', ?, ?, \'aptos\', \'confirmed\', NULL, ?, ?, NOW())
                    ');
                    $txh->execute([
                        $histId,
                        $phone,
                        $receivedAmount,
                        $asset,
                        substr($depositAddress, 0, 70),
                        substr($txHash, 0, 100),
                    ]);
                }
            } catch (\Throwable $e) {
                error_log("Failed to insert transaction_history for deposit row {$row['id']}: " . $e->getMessage());
            }
        }

        if ($phone !== '' && $userWa !== null) {
            $userWa->sendMessage(
                $phone,
                "✅ *Deposit Confirmed!*\n\n" .
                "Your deposit from *{$network}* has been processed and credited to your Sendra Wallet.\n\n" .
                "• *Amount Credited:* ~{$receivedAmount} {$asset} (Aptos)\n" .
                "• *Source Network:* {$network}\n" .
                "• *Deposit Address:* `{$depositAddress}`\n\n" .
                "Type *balance* to check your updated wallet balance."
            );
        }
        echo "Deposit transaction #{$row['id']} completed successfully.\n";
    } elseif ($status === 'EXPIRED' || $status === 'FAILED' || $status === 'REFUNDED') {
        $meta['oneclick_swap_status'] = $status;
        $up = $db->prepare(
            "UPDATE pending_transactions SET status = 'failed', human_description = ? WHERE id = ?"
        );
        $up->execute([json_encode($meta, JSON_UNESCAPED_UNICODE), $row['id']]);

        if ($phone !== '' && $userWa !== null) {
            $network = (string) ($meta['network'] ?? 'cross-chain');
            $userWa->sendMessage(
                $phone,
                "ℹ️ *Deposit Status Update*\n\n" .
                "Your {$network} deposit request (Address: `{$depositAddress}`) has expired or was refunded.\n\n" .
                "Type *deposit* anytime to request a fresh deposit address."
            );
        }
        echo "Deposit transaction #{$row['id']} marked failed ({$status}).\n";
    }
}
