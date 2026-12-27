<?php

/**
 * Poll 1Click for Sendra sells where Aptos funding tx is confirmed but swap not yet SUCCESS.
 * Also recovers missed Centiiv intermediary bank disbursements for Arc/Stellar/1Click sells
 * without hammering GET /requests (rate-limit budget + backoff).
 *
 * Crontab example (every minute):
 *   * * * * * php /var/www/sendra/wallet/src/scripts/cron_oneclick_offramp_poll.php >> /var/log/oneclick_poll.log 2>&1
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/config/bootstrap_env.php';
// After bootstrap, error_log() goes to SENDRA_PHP_ERROR_LOG (e.g. same file as webhook php-debug.log)
require dirname(__DIR__, 2) . '/config/Database.php';

$bots = require dirname(__DIR__, 2) . '/config/Bots.php';
$aptosPhoneId = sendra_env_required('WHATSAPP_APTOS_PHONE_NUMBER_ID');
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

$wa = new \App\Services\WhatsAppService($access, $aptosPhoneId);
$centiiv = new \App\Services\SendraCentiivRampService();

/** @var int Max Centiiv GET /requests calls per cron run (stops 429 storms). */
$GLOBALS['sendra_centiiv_get_budget'] = (int) ($_ENV['SENDRA_CENTIIV_POLL_MAX_GETS'] ?? getenv('SENDRA_CENTIIV_POLL_MAX_GETS') ?: 8);
if ($GLOBALS['sendra_centiiv_get_budget'] < 1) {
    $GLOBALS['sendra_centiiv_get_budget'] = 8;
}
$GLOBALS['sendra_centiiv_gets_used'] = 0;

// Do not gate on expires_at: PHP stores UTC via date() while MySQL NOW() may be local,
// which caused confirmed off-ramps to never be polled after ~30 minutes.
$stmt = $db->query("
    SELECT id, user_phone, recipient_address, human_description, expires_at, tx_type, amount, currency, created_at, status
    FROM pending_transactions
    WHERE (
            tx_type IN ('offramp_oneclick_centiiv', 'offramp_panora_oneclick_centiiv', 'offramp_stellar_centiiv', 'offramp_arc_centiiv')
            AND status = 'confirmed'
          )
       OR (
            tx_type = 'deposit_centiiv_direct_offramp'
            AND status IN ('pending', 'confirmed')
          )
");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($rows as $row) {
    $meta = json_decode((string) ($row['human_description'] ?? ''), true);
    if (!is_array($meta)) {
        continue;
    }
    $txType = (string) ($row['tx_type'] ?? '');

    // Base/Solana/Arbitrum → bank (Centiiv-native): no 1Click hop; poll Centiiv for receipt/admin settle.
    if ($txType === 'deposit_centiiv_direct_offramp') {
        sendra_try_recover_centiiv_offramp($centiiv, $wa, $db, $row, $meta);
        continue;
    }

    if (empty($meta['need_oneclick_poll'])) {
        $tryReceipt = $txType === 'offramp_stellar_centiiv'
            || $txType === 'offramp_arc_centiiv'
            || ($meta['oneclick_swap_status'] ?? '') === 'SUCCESS';
        if ($tryReceipt) {
            sendra_try_recover_centiiv_offramp($centiiv, $wa, $db, $row, $meta);
        }
        continue;
    }
    if (!empty($meta['oneclick_bridge_user_notified'])) {
        continue;
    }

    $deposit = (string) ($row['recipient_address'] ?? '');
    if ($deposit === '') {
        continue;
    }
    $memo = isset($meta['oneclick_deposit_memo']) && is_string($meta['oneclick_deposit_memo']) && $meta['oneclick_deposit_memo'] !== ''
        ? $meta['oneclick_deposit_memo'] : null;

    $st = $oneClick->getStatus($deposit, $memo);
    if (!$st['success']) {
        $http = (int) ($st['http_code'] ?? 0);
        if ($http === 404) {
            $failCount = (int) ($meta['oneclick_404_count'] ?? 0) + 1;
            if ($failCount >= 3) {
                $merge = json_encode(array_merge($meta, [
                    'need_oneclick_poll' => false,
                    'oneclick_swap_status' => 'NOT_FOUND',
                    'oneclick_404_count' => $failCount,
                ]), JSON_UNESCAPED_UNICODE);
                $u = $db->prepare('UPDATE pending_transactions SET human_description = ? WHERE id = ?');
                $u->execute([$merge, $row['id']]);
                echo "404 stale cleared id={$row['id']}\n";
            } else {
                $merge = json_encode(array_merge($meta, ['oneclick_404_count' => $failCount]), JSON_UNESCAPED_UNICODE);
                $u = $db->prepare('UPDATE pending_transactions SET human_description = ? WHERE id = ?');
                $u->execute([$merge, $row['id']]);
            }

            continue;
        }

        $logE = (string) ($_ENV['SENDRA_1CLICK_TRACE'] ?? getenv('SENDRA_1CLICK_TRACE') ?: '1');
        if ($logE !== '0' && $logE !== 'off') {
            error_log('[Sendra 1Click offramp cron] ' . json_encode([
                'step' => 'getStatus_fail',
                'id' => $row['id'],
                'user' => $row['user_phone'] ?? null,
                'oneclick_deposit' => $deposit,
                'http' => (int) ($st['http_code'] ?? 0),
                'error' => $st['error'] ?? null,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        continue;
    }

    $code = \App\Services\SendraOneClickService::parseStatus($st['data']);
    $phone = (string) ($row['user_phone'] ?? '');
    $correlation = (string) ($meta['oneclick_correlation_id'] ?? '');

    if (strtolower((string) ($_ENV['SENDRA_1CLICK_TRACE'] ?? getenv('SENDRA_1CLICK_TRACE') ?: '1')) !== '0') {
        error_log('[Sendra 1Click offramp cron] ' . json_encode([
            'step' => 'poll',
            'id' => $row['id'],
            'user' => $phone,
            'oneclick_status' => $code,
            'correlation' => $correlation !== '' ? $correlation : null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    if ($code === 'SUCCESS') {
        $merge = json_encode(array_merge($meta, [
            'need_oneclick_poll' => false,
            'oneclick_swap_status' => 'SUCCESS',
            'oneclick_bridge_user_notified' => true,
        ]), JSON_UNESCAPED_UNICODE);
        $u = $db->prepare('UPDATE pending_transactions SET human_description = ? WHERE id = ?');
        $u->execute([$merge, $row['id']]);

        $metaAfter = array_merge($meta, [
            'need_oneclick_poll' => false,
            'oneclick_swap_status' => 'SUCCESS',
            'oneclick_bridge_user_notified' => true,
        ]);
        sendra_try_recover_centiiv_offramp($centiiv, $wa, $db, $row, $metaAfter);

        echo "SUCCESS id={$row['id']}\n";

        continue;
    }

    if (in_array($code, ['FAILED', 'REFUNDED'], true)) {
        $merge = json_encode(array_merge($meta, [
            'need_oneclick_poll' => false,
            'oneclick_swap_status' => $code,
            'oneclick_bridge_user_notified' => true,
        ]), JSON_UNESCAPED_UNICODE);
        $u = $db->prepare('UPDATE pending_transactions SET human_description = ? WHERE id = ?');
        $u->execute([$merge, $row['id']]);

        echo "terminal {$code} id={$row['id']}\n";
    }
}

echo 'Done. Rows scanned: ' . count($rows)
    . ' centiiv_gets=' . (int) ($GLOBALS['sendra_centiiv_gets_used'] ?? 0)
    . '/' . (int) ($GLOBALS['sendra_centiiv_get_budget'] ?? 0)
    . "\n";

/**
 * Recover missed Centiiv FULFILLED handling:
 * - Intermediary exact-₦: disburse from pool + receipt
 * - Direct bank beneficiary: receipt image only
 *
 * Rate-limits GET /requests and stops polling settled / manual / terminal rows.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $meta
 */
function sendra_try_recover_centiiv_offramp(
    \App\Services\SendraCentiivRampService $centiiv,
    \App\Services\WhatsAppService $wa,
    \PDO $db,
    array $row,
    array $meta
): void {
    $orderId = trim((string) ($meta['centiiv_order_id'] ?? $meta['order_id'] ?? ''));
    $phone = trim((string) ($row['user_phone'] ?? ''));
    if ($orderId === '' || $phone === '' || !$centiiv->isConfigured()) {
        return;
    }

    // Permanently handled — never GET again.
    if (sendra_centiiv_meta_is_poll_done($meta)) {
        return;
    }

    $existingDisburse = \App\Services\SendraCentiivRampService::loadIntermediaryDisburseContextForOrder($orderId);
    if (is_array($existingDisburse) && !empty($existingDisburse['disburse_tracking_id'])) {
        sendra_centiiv_mark_meta($db, $row['id'], $meta, [
            'intermediary_disburse_complete' => true,
            'centiiv_offramp_poll_done' => gmdate('c'),
            'centiiv_offramp_poll_done_reason' => 'disburse_cache',
        ]);

        return;
    }

    // Webhook keeps the terminal lock only when notify/disburse completed successfully.
    // Mark poll-done without another GET /requests (major 429 fix).
    if (sendra_centiiv_terminal_lock_exists($orderId)) {
        $lockPatch = [
            'centiiv_offramp_poll_done' => gmdate('c'),
            'centiiv_offramp_poll_done_reason' => 'terminal_lock',
        ];
        if (sendra_centiiv_meta_looks_intermediary($meta)) {
            $lockPatch['intermediary_disburse_complete'] = true;
        }
        sendra_centiiv_mark_meta($db, $row['id'], $meta, $lockPatch);

        return;
    }

    // Non-intermediary receipt already recovered.
    if (!empty($meta['centiiv_receipt_sent_via_cron']) && !sendra_centiiv_meta_looks_intermediary($meta)) {
        sendra_centiiv_mark_meta($db, $row['id'], $meta, [
            'centiiv_offramp_poll_done' => gmdate('c'),
            'centiiv_offramp_poll_done_reason' => 'receipt_sent',
        ]);

        return;
    }

    // Backoff after 429 / transient failures.
    $pollAfter = trim((string) ($meta['centiiv_poll_after'] ?? ''));
    if ($pollAfter !== '') {
        $afterTs = strtotime($pollAfter);
        if ($afterTs !== false && $afterTs > time()) {
            return;
        }
    }

    // Stop forever-polling ancient confirmed rows (webhook should have finished them).
    $maxAgeDays = (int) ($_ENV['SENDRA_CENTIIV_POLL_MAX_AGE_DAYS'] ?? getenv('SENDRA_CENTIIV_POLL_MAX_AGE_DAYS') ?: 14);
    if ($maxAgeDays < 1) {
        $maxAgeDays = 14;
    }
    $createdAt = trim((string) ($row['created_at'] ?? ''));
    if ($createdAt !== '') {
        $createdTs = strtotime($createdAt . ' UTC');
        if ($createdTs === false) {
            $createdTs = strtotime($createdAt);
        }
        if ($createdTs !== false && (time() - $createdTs) > ($maxAgeDays * 86400)) {
            sendra_centiiv_mark_meta($db, $row['id'], $meta, [
                'centiiv_offramp_poll_done' => gmdate('c'),
                'centiiv_offramp_poll_done_reason' => 'max_age',
            ]);

            return;
        }
    }

    // Budget: avoid 429 storms across hundreds of confirmed rows.
    $budget = (int) ($GLOBALS['sendra_centiiv_get_budget'] ?? 8);
    $used = (int) ($GLOBALS['sendra_centiiv_gets_used'] ?? 0);
    if ($used >= $budget) {
        return;
    }

    $GLOBALS['sendra_centiiv_gets_used'] = $used + 1;
    $res = $centiiv->getRequest($orderId);
    if (empty($res['success'])) {
        $http = (int) ($res['http_code'] ?? 0);
        $failCount = (int) ($meta['centiiv_poll_fail_count'] ?? 0) + 1;
        $backoffSec = $http === 429
            ? min(3600, 300 * (2 ** min(4, $failCount - 1)))
            : min(1800, 120 * $failCount);
        sendra_centiiv_mark_meta($db, $row['id'], $meta, [
            'centiiv_poll_fail_count' => $failCount,
            'centiiv_poll_after' => gmdate('c', time() + $backoffSec),
            'centiiv_poll_last_http' => $http,
        ]);
        if ($http === 429) {
            // Global cool-down: burn remaining budget this minute.
            $GLOBALS['sendra_centiiv_gets_used'] = $budget;
            echo "centiiv 429 backoff order={$orderId} sec={$backoffSec}\n";
        }

        return;
    }

    $data = is_array($res['data']['data'] ?? null) ? $res['data']['data'] : ($res['data'] ?? []);
    if (!is_array($data)) {
        return;
    }
    $status = strtolower(trim((string) ($data['status'] ?? '')));
    if ($status === '') {
        return;
    }

    if (sendra_centiiv_status_is_terminal_failure($status)) {
        sendra_centiiv_mark_meta($db, $row['id'], $meta, [
            'centiiv_offramp_poll_done' => gmdate('c'),
            'centiiv_offramp_poll_done_reason' => 'terminal_' . $status,
            'centiiv_last_status' => (string) ($data['status'] ?? $status),
        ]);
        sendra_centiiv_mark_pending_status(
            $db,
            (string) $row['id'],
            (string) ($row['tx_type'] ?? ''),
            str_contains($status, 'expir') ? 'expired' : 'failed'
        );
        echo "centiiv terminal {$status} order={$orderId} id={$row['id']}\n";

        return;
    }

    if (!sendra_centiiv_status_is_success($status)) {
        // Still pending/processing — soft backoff so we don't re-GET every minute.
        // Kora/BoundlessPay MoMo: shorter backup window when Centiiv order.fulfilled webhook is missed.
        $isFastRail = \AptosV2\Support\PayoutRailResolver::isKoraRail($meta)
            || \App\Services\SendraBoundlessPayWebhookService::isBoundlessPayXofRail($meta)
            || in_array(strtolower(trim((string) ($meta['payout_rail'] ?? ''))), ['kora', 'korapay', 'boundlesspay'], true);
        $backoffSec = $isFastRail ? 60 : 180;
        sendra_centiiv_mark_meta($db, $row['id'], $meta, [
            'centiiv_poll_fail_count' => 0,
            'centiiv_poll_after' => gmdate('c', time() + $backoffSec),
            'centiiv_last_status' => (string) ($data['status'] ?? $status),
        ]);

        return;
    }

    $isIntermediary = sendra_centiiv_order_is_intermediary($data, $meta);
    if ($isIntermediary) {
        if (!sendra_centiiv_claim_terminal_lock($orderId)) {
            return;
        }

        // BoundlessPay XOF wallet path: Centiiv NGN pool → fund BP wallet → MoMo (not bank disburse).
        if (\App\Services\SendraBoundlessPayWebhookService::isBoundlessPayXofRail($meta)
            || strtolower(trim((string) ($meta['payout_rail'] ?? ''))) === 'boundlesspay'
            || strtolower(trim((string) ($meta['funding_rail'] ?? ''))) === 'boundlesspay_wallet'
        ) {
            $ok = sendra_centiiv_recover_boundlesspay_momo($db, $wa, $row, $meta, $orderId, $phone);
            if (!$ok) {
                sendra_centiiv_release_terminal_lock($orderId);
                sendra_centiiv_mark_meta($db, $row['id'], $meta, [
                    'centiiv_poll_after' => gmdate('c', time() + 300),
                    'centiiv_last_status' => (string) ($data['status'] ?? 'FULFILLED'),
                ]);
                echo "boundlesspay momo recover failed order={$orderId} id={$row['id']}\n";

                return;
            }
            sendra_centiiv_mark_meta($db, $row['id'], $meta, [
                'boundlesspay_recovered_via_cron' => gmdate('c'),
                'centiiv_offramp_poll_done' => gmdate('c'),
                'centiiv_offramp_poll_done_reason' => 'boundlesspay_momo',
                'centiiv_poll_fail_count' => 0,
            ]);
            echo "boundlesspay momo recovered order={$orderId} id={$row['id']}\n";

            return;
        }

        // Kora MoMo/bank path (KES/GHS/TZS/EGP/…): Centiiv NGN pool → fund Kora → (webhook/cron) convert+disburse.
        if (\AptosV2\Support\PayoutRailResolver::isKoraRail($meta)) {
            $koraRepo = new \AptosV2\Persistence\PendingTransactionRepository($db);
            $ok = sendra_centiiv_recover_kora_momo($db, $wa, $row, $meta, $orderId, $phone, $data);
            if (!$ok) {
                sendra_centiiv_release_terminal_lock($orderId);
                // mergeMeta only — never full-replace stale $meta (wipes funding tracking / errors).
                $koraRepo->mergeMeta((string) $row['id'], [
                    'centiiv_poll_after' => gmdate('c', time() + 60),
                    'centiiv_last_status' => (string) ($data['status'] ?? 'FULFILLED'),
                ]);
                echo "kora momo recover pending/failed order={$orderId} id={$row['id']}\n";

                return;
            }
            $koraRepo->mergeMeta((string) $row['id'], [
                'kora_recovered_via_cron' => gmdate('c'),
                'centiiv_offramp_poll_done' => gmdate('c'),
                'centiiv_offramp_poll_done_reason' => 'kora_momo',
                'centiiv_poll_fail_count' => 0,
            ]);
            echo "kora momo recovered order={$orderId} id={$row['id']}\n";

            return;
        }

        $ok = sendra_centiiv_recover_intermediary_disburse($centiiv, $wa, $db, $row, $meta, $data, $orderId, $phone);
        if (!$ok) {
            // Pool shortfall will not self-heal via re-GET; stop polling and keep lock after one notify.
            if (\App\Services\SendraCentiivRampService::poolShortfallUserNotifyClaimed($orderId)) {
                sendra_centiiv_mark_meta($db, $row['id'], $meta, [
                    'centiiv_offramp_poll_done' => gmdate('c'),
                    'centiiv_offramp_poll_done_reason' => 'pool_shortfall',
                    'pool_shortfall_notified' => gmdate('c'),
                    'centiiv_last_status' => (string) ($data['status'] ?? 'FULFILLED'),
                ]);
                echo "pool shortfall stop-poll order={$orderId} id={$row['id']}\n";

                return;
            }
            sendra_centiiv_release_terminal_lock($orderId);
            sendra_centiiv_mark_meta($db, $row['id'], $meta, [
                'centiiv_poll_after' => gmdate('c', time() + 600),
                'centiiv_last_status' => (string) ($data['status'] ?? 'FULFILLED'),
            ]);

            return;
        }
        sendra_centiiv_mark_meta($db, $row['id'], $meta, [
            'intermediary_disburse_complete' => true,
            'centiiv_receipt_sent_via_cron' => gmdate('c'),
            'centiiv_offramp_poll_done' => gmdate('c'),
            'centiiv_offramp_poll_done_reason' => 'intermediary_disburse',
            'centiiv_poll_fail_count' => 0,
        ]);
        echo "intermediary disburse recovered order={$orderId} id={$row['id']}\n";

        return;
    }

    // Direct-to-bank fulfilment: receipt only (legacy path).
    if (!empty($meta['centiiv_receipt_sent_via_cron'])) {
        return;
    }
    if (!sendra_centiiv_claim_terminal_lock($orderId)) {
        return;
    }

    $event = ['data' => $data, 'timestamp' => gmdate('c')];
    $ledger = \App\Services\SendraCentiivPayoutReceiptFactory::resolveUserSellLedger(
        $meta,
        isset($row['amount']) ? (string) $row['amount'] : null,
        isset($row['currency']) ? (string) $row['currency'] : null
    );
    $norm = [
        'user_phone' => $phone,
        'status' => (string) ($data['status'] ?? 'FULFILLED'),
        'order_label' => $orderId,
        'oneclick_correlation_id' => (string) ($meta['oneclick_correlation_id'] ?? $meta['sendra_oneclick_correlation_id'] ?? ''),
    ];
    if ($ledger['amount'] !== null) {
        $norm['ledger_asset'] = $ledger['asset'];
        $norm['ledger_amount'] = (string) $ledger['amount'];
    }

    $path = null;
    try {
        $model = \App\Services\SendraCentiivPayoutReceiptFactory::build(
            $event,
            $norm,
            trim((string) ($meta['sendra_payout_reference'] ?? '')) ?: null
        );
        $path = \App\Services\SendraPayoutReceiptImageService::renderToTempFile($model);
        if ($path === null || !is_readable($path)) {
            sendra_centiiv_release_terminal_lock($orderId);

            return;
        }
        $img = $wa->sendImage($phone, $path, '✅ Sendra — bank payout receipt');
        if ($img === false || (is_array($img) && empty($img['success']))) {
            sendra_centiiv_release_terminal_lock($orderId);

            return;
        }
        sendra_centiiv_mark_meta($db, $row['id'], $meta, [
            'centiiv_receipt_sent_via_cron' => gmdate('c'),
            'centiiv_offramp_poll_done' => gmdate('c'),
            'centiiv_offramp_poll_done_reason' => 'receipt_sent',
            'centiiv_poll_fail_count' => 0,
        ]);
        sendra_centiiv_mark_pending_status(
            $db,
            (string) $row['id'],
            (string) ($row['tx_type'] ?? ''),
            'confirmed'
        );
        echo "receipt recovered order={$orderId} id={$row['id']}\n";
    } catch (\Throwable $e) {
        sendra_centiiv_release_terminal_lock($orderId);
        error_log('[Sendra 1Click offramp cron] receipt recovery failed: ' . $e->getMessage());
    } finally {
        if ($path !== null) {
            @unlink($path);
        }
    }
}

/**
 * Confirm/fail Base/Solana/Arbitrum direct bank cash-outs once Centiiv settles
 * so admin OFFRAMP_TYPES volume includes them.
 */
function sendra_centiiv_mark_pending_status(\PDO $db, string $id, string $txType, string $status): void
{
    if ($id === '' || $txType !== 'deposit_centiiv_direct_offramp') {
        return;
    }
    if (!in_array($status, ['confirmed', 'failed', 'expired'], true)) {
        return;
    }
    try {
        $u = $db->prepare(
            "UPDATE pending_transactions SET status = ? WHERE id = ? AND status IN ('pending', 'confirmed')"
        );
        $u->execute([$status, $id]);
    } catch (\Throwable $e) {
        error_log('[Sendra offramp cron] mark pending status failed: ' . $e->getMessage());
    }
}

/**
 * @param array<string, mixed> $meta
 */
function sendra_centiiv_meta_is_poll_done(array $meta): bool
{
    if (!empty($meta['centiiv_offramp_poll_done'])) {
        return true;
    }
    if (!empty($meta['manual_settled_at']) || !empty($meta['manual_user_paid_ngn'])) {
        return true;
    }
    if (!empty($meta['intermediary_disburse_complete'])) {
        return true;
    }
    if (!empty($meta['intermediary_disburse_skipped_manual'])) {
        return true;
    }

    return false;
}

/**
 * Exact-₦ sells (target_receive_ngn / send-naira) use the intermediary pool when enabled.
 * Direct USDC/USDT amount sells pay the user's bank on the Centiiv order — never the pool.
 *
 * @param array<string, mixed> $meta
 */
function sendra_centiiv_meta_looks_intermediary(array $meta): bool
{
    $sellCtx = is_array($meta['sell_ctx'] ?? null) ? $meta['sell_ctx'] : [];

    return \App\Services\SendraCentiivRampService::isExactNgnIntermediarySell($meta, $sellCtx);
}

/**
 * @param array<string, mixed> $data Centiiv order body
 * @param array<string, mixed> $meta
 */
function sendra_centiiv_order_is_intermediary(array $data, array $meta): bool
{
    $ben = $data['beneficiary'] ?? null;
    if (is_array($ben)) {
        $ext = trim((string) ($ben['externalId'] ?? $ben['external_id'] ?? ''));
        if ($ext === 'sendra_intermediary_ngn') {
            return true;
        }
    }

    return sendra_centiiv_meta_looks_intermediary($meta);
}

/**
 * Kora MoMo/bank after Centiiv USDC→NGN pool credit.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $meta
 * @param array<string, mixed> $orderData Centiiv GET /requests/{id} data (for live fulfillment NGN)
 */
function sendra_centiiv_recover_kora_momo(
    \PDO $db,
    \App\Services\WhatsAppService $wa,
    array $row,
    array $meta,
    string $orderId,
    string $phone,
    array $orderData = []
): bool {
    unset($wa);
    if (!empty($meta['kora_disburse_reference'])) {
        return true;
    }

    $pendingId = (string) ($row['id'] ?? '');
    if ($pendingId === '') {
        return false;
    }

    if (is_array($meta['sell_ctx'] ?? null)) {
        $meta = array_merge($meta['sell_ctx'], $meta);
    }

    $repo = new \AptosV2\Persistence\PendingTransactionRepository($db);

    // Prefer live Centiiv fulfillment over quote-time kora_transfer_ngn gross-up.
    $fulfillmentNgn = \App\Services\SendraKoraRampService::fulfillmentNgnFromCentiivOrder($orderData);
    if ($fulfillmentNgn === null || $fulfillmentNgn < 100) {
        $stored = (float) ($meta['centiiv_fulfillment_ngn'] ?? 0);
        if ($stored >= 100) {
            $fulfillmentNgn = $stored;
        }
    }
    if ($fulfillmentNgn === null || $fulfillmentNgn < 100) {
        error_log('oneclick poll Kora: missing Centiiv fulfillment NGN for order ' . $orderId);

        return false;
    }

    $quotedTransferWas = (float) ($meta['kora_transfer_ngn'] ?? 0);
    // Capture prior attempted fund BEFORE size patch overwrites kora_funding_amount_ngn.
    $priorFundAttempt = (float) ($meta['kora_funding_amount_ngn'] ?? $meta['kora_transfer_ngn'] ?? 0);
    $priorTracking = trim((string) ($meta['kora_funding_tracking_id'] ?? ''));
    $sizePatch = \App\Services\SendraKoraRampService::sizeFromActualCentiivCredit($meta, $fulfillmentNgn);
    $meta = array_merge($meta, $sizePatch);
    $transferNgn = (float) $sizePatch['kora_transfer_ngn'];
    $needNgn = (float) $sizePatch['kora_ngn_amount'];
    $repo->mergeMeta($pendingId, $sizePatch);
    error_log(
        'oneclick poll Kora: sized from fulfillment order=' . $orderId
        . ' fulfillment=' . $fulfillmentNgn
        . ' transfer=' . $transferNgn
        . ' need_on_kora=' . $needNgn
        . ' quoted_transfer_was=' . $quotedTransferWas
    );

    // Already funded → convert only when Kora NGN balance covers need.
    // Oversize failed funds (quoted gross > fulfillment, credit never arrived): clear and re-fund.
    if ($priorTracking !== '') {
        $meta['kora_funding_tracking_id'] = $priorTracking;
        $avail = \App\Services\SendraKoraApiClient::availableBalance('NGN');
        $priorFund = $priorFundAttempt;
        $oversizeFailed = $avail + 0.5 < $needNgn
            && $priorFund > $fulfillmentNgn + 0.5
            && $avail < 100.0;
        if ($oversizeFailed) {
            error_log(
                'oneclick poll Kora: clearing oversize failed fund order=' . $orderId
                . ' prior=' . $priorFund . ' fulfillment=' . $fulfillmentNgn . ' avail=' . $avail
            );
            $repo->mergeMeta($pendingId, [
                'kora_funding_tracking_id' => '',
                'kora_funding_error' => 'cleared_oversize_vs_fulfillment',
                'kora_oversize_fund_cleared_at' => gmdate('c'),
                'kora_oversize_fund_prior_ngn' => $priorFund,
                'awaiting_kora_credit' => false,
                'status_hint' => 'kora_refund_oversize',
            ]);
            $meta['kora_funding_tracking_id'] = '';
        } elseif ($needNgn >= 1 && $avail + 0.5 < $needNgn) {
            $repo->mergeMeta($pendingId, [
                'awaiting_kora_credit' => true,
                'kora_balance_poll_ngn' => $avail,
                'kora_balance_poll_at' => gmdate('c'),
            ]);
            error_log(
                'oneclick poll Kora: awaiting credit order=' . $orderId
                . ' avail=' . $avail . ' need=' . $needNgn
            );

            return false;
        } else {
            $claim = $db->prepare(
                "UPDATE pending_transactions
                 SET human_description = JSON_SET(
                    COALESCE(NULLIF(human_description, ''), '{}'),
                    '$.kora_disburse_started', true,
                    '$.kora_disburse_started_at', ?
                 )
                 WHERE id = ?
                   AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(human_description, '$.kora_disburse_reference')), '') = ''
                   AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(human_description, '$.kora_disburse_started')), '') <> 'true'"
            );
            $claim->execute([gmdate('c'), $pendingId]);
            if ($claim->rowCount() < 1) {
                $fresh = $repo->findById($pendingId);
                $decoded = is_array($fresh)
                    ? (json_decode((string) ($fresh['human_description'] ?? ''), true) ?: [])
                    : [];
                if (!empty($decoded['kora_disburse_reference'])) {
                    return true;
                }
                error_log('oneclick poll Kora: convert claim lost order=' . $orderId);

                return false;
            }

            $result = \App\Services\SendraKoraRampService::convertAndDisburseFromMeta($meta);
            if (empty($result['success'])) {
                $err = (string) ($result['error'] ?? 'Kora transfer failed');
                error_log('oneclick poll Kora transfer failed order=' . $orderId . ' err=' . $err);
                $repo->mergeMeta($pendingId, [
                    'kora_disburse_error' => $err,
                    'kora_disburse_failed_at' => gmdate('c'),
                    'kora_disburse_started' => false,
                    'awaiting_kora_credit' => true,
                ]);

                return false;
            }

            $ref = (string) ($result['transfer_reference'] ?? '');
            $destAmt = (float) ($result['dest_amount'] ?? 0);
            $repo->mergeMeta($pendingId, [
                'kora_disburse_reference' => $ref,
                'kora_disburse_dest_amount' => $destAmt,
                'kora_disburse_status' => 'submitted',
                'kora_disburse_submitted_at' => gmdate('c'),
                'status_hint' => 'kora_submitted',
                'awaiting_kora_credit' => false,
            ]);
            // Receipt on Kora transfer.success webhook.

            return true;
        }
    }

    // Not funded yet — Centiiv → Kora with actual fulfillment; convert deferred to webhook / balance poll.
    $fund = \App\Services\SendraKoraRampService::fundKoraReservedFromCentiiv(
        $transferNgn,
        '',
        'Sendra Kora MoMo ' . $phone
    );
    if (empty($fund['success'])) {
        $err = (string) ($fund['error'] ?? 'Could not fund Kora');
        error_log('oneclick poll Kora funding failed order=' . $orderId . ' err=' . $err);
        $repo->mergeMeta($pendingId, [
            'kora_funding_error' => $err,
            'kora_disburse_error' => $err,
            'kora_disburse_failed_at' => gmdate('c'),
        ]);

        return false;
    }
    $repo->mergeMeta($pendingId, array_merge($sizePatch, [
        'kora_funding_tracking_id' => (string) ($fund['tracking_id'] ?? ''),
        'kora_funding_amount_ngn' => $transferNgn,
        'kora_funding_at' => gmdate('c'),
        'awaiting_kora_credit' => true,
        'status_hint' => 'kora_awaiting_credit',
        'kora_funding_error' => null,
    ]));
    error_log(
        'oneclick poll Kora funded awaiting credit order=' . $orderId
        . ' tracking=' . (string) ($fund['tracking_id'] ?? '')
        . ' amount=' . $transferNgn
        . ' (fulfillment)'
    );

    return false;
}

/**
 * BoundlessPay MoMo after Centiiv USDC→NGN pool credit.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $meta
 */
function sendra_centiiv_recover_boundlesspay_momo(
    \PDO $db,
    \App\Services\WhatsAppService $wa,
    array $row,
    array $meta,
    string $orderId,
    string $phone
): bool {
    if (!empty($meta['boundlesspay_transfer_id'])) {
        return true;
    }

    $pendingId = (string) ($row['id'] ?? '');
    if ($pendingId === '') {
        return false;
    }

    $transferNgn = (float) ($meta['boundlesspay_transfer_ngn'] ?? 0);
    if ($transferNgn < 100) {
        $transferNgn = (float) ($meta['boundlesspay_ngn_amount'] ?? $meta['sendra_requested_ngn'] ?? 0);
    }
    if ($transferNgn < 100) {
        error_log('oneclick poll BoundlessPay: missing transfer NGN for order ' . $orderId);

        return false;
    }

    $repo = new \AptosV2\Persistence\PendingTransactionRepository($db);

    if (empty($meta['boundlesspay_funding_tracking_id'])) {
        if ($phone !== '') {
            $wa->sendMessage(
                $phone,
                "✅ *Naira settlement received*\n\n"
                . "Order `{$orderId}` — funding MoMo payout now…"
            );
        }
        $fund = \App\Services\SendraBoundlessPayRampService::fundBoundlessPayWalletFromCentiiv(
            $transferNgn,
            '',
            'Sendra BoundlessPay MoMo ' . $phone
        );
        if (empty($fund['success'])) {
            $err = (string) ($fund['error'] ?? 'Could not fund BoundlessPay');
            error_log('oneclick poll BoundlessPay funding failed order=' . $orderId . ' err=' . $err);
            $repo->mergeMeta($pendingId, [
                'boundlesspay_funding_error' => $err,
                'boundlesspay_disburse_error' => $err,
                'boundlesspay_disburse_failed_at' => gmdate('c'),
            ]);

            return false;
        }
        $repo->mergeMeta($pendingId, [
            'boundlesspay_funding_tracking_id' => (string) ($fund['tracking_id'] ?? ''),
            'boundlesspay_funding_amount_ngn' => $transferNgn,
            'boundlesspay_funding_at' => gmdate('c'),
        ]);
        $meta['boundlesspay_funding_tracking_id'] = (string) ($fund['tracking_id'] ?? '');
        usleep(2500000);
        $fresh = $repo->findById($pendingId);
        if (is_array($fresh)) {
            $decoded = json_decode((string) ($fresh['human_description'] ?? ''), true);
            if (is_array($decoded)) {
                $meta = array_merge($meta, $decoded);
            }
        }
    }

    $result = \App\Services\SendraBoundlessPayOrchestrator::triggerXofPayoutAfterCentiivNgn(
        $db,
        $pendingId,
        $meta,
        $row,
        $transferNgn
    );
    if (empty($result['success'])) {
        $err = (string) ($result['error'] ?? 'BoundlessPay transfer failed');
        error_log('oneclick poll BoundlessPay transfer failed order=' . $orderId . ' err=' . $err);
        $repo->mergeMeta($pendingId, [
            'boundlesspay_disburse_error' => $err,
            'boundlesspay_disburse_failed_at' => gmdate('c'),
        ]);

        return false;
    }

    if ($phone !== '' && empty($result['already'])) {
        $xof = (string) ($result['destination_amount'] ?? $meta['boundlesspay_xof_amount'] ?? '');
        $ref = (string) ($result['reference'] ?? $result['transfer_id'] ?? '');
        $wa->sendMessage(
            $phone,
            "✅ *MoMo payout submitted*\n\n"
            . ($xof !== '' ? "≈ CFA " . number_format((float) $xof, 0, '.', ',') . "\n" : '')
            . ($ref !== '' ? "Ref: `{$ref}`\n" : '')
            . "You'll get a receipt when it completes."
        );
    }

    return true;
}

/**
 * @param array<string, mixed> $row
 * @param array<string, mixed> $meta
 * @param array<string, mixed> $orderData
 */
function sendra_centiiv_recover_intermediary_disburse(
    \App\Services\SendraCentiivRampService $centiiv,
    \App\Services\WhatsAppService $wa,
    \PDO $db,
    array $row,
    array $meta,
    array $orderData,
    string $orderId,
    string $phone
): bool {
    $sellCtx = is_array($meta['sell_ctx'] ?? null) ? $meta['sell_ctx'] : [];
    $requested = \App\Services\SendraCentiivRampService::resolveIntermediaryRequestedNgnFromPendingMeta($meta, $sellCtx);
    $userBank = \App\Services\SendraCentiivRampService::resolveIntermediaryUserBankFromPendingMeta($meta, $sellCtx);

    $receivedNgn = null;
    foreach ($orderData['fulfillments'] ?? [] as $f) {
        if (!is_array($f)) {
            continue;
        }
        $amt = $f['amount'] ?? null;
        // Ignore tiny placeholder amounts Centiiv sometimes puts before real NGN fulfilment.
        if ($amt !== null && is_numeric($amt) && (float) $amt >= 100) {
            $receivedNgn = (float) $amt;
            break;
        }
    }
    if ($receivedNgn === null) {
        foreach ($orderData['fulfillments'] ?? [] as $f) {
            if (!is_array($f)) {
                continue;
            }
            $amt = $f['amount'] ?? null;
            if ($amt !== null && is_numeric($amt) && (float) $amt > 0) {
                $receivedNgn = (float) $amt;
                break;
            }
        }
    }

    $ctx = [
        'user_phone' => $phone,
        'order_label' => $orderId,
        'centiiv_order_id' => $orderId,
        'requested_ngn' => $requested,
        'received_ngn' => $receivedNgn,
        'user_account_number' => $userBank['account_number'],
        'user_bank_code' => $userBank['bank_code'],
        'user_account_name' => $userBank['account_name'],
        'user_bank_name' => $userBank['bank_name'],
        'sendra_ledger_asset' => (string) ($meta['sendra_ledger_asset'] ?? $row['currency'] ?? 'USDC'),
        'sendra_ledger_amount' => (string) ($meta['sendra_ledger_amount'] ?? $row['amount'] ?? ''),
        'quoted_receive_ngn' => isset($meta['sendra_quoted_receive_ngn']) ? (float) $meta['sendra_quoted_receive_ngn'] : null,
        'centiiv_order_rate' => \App\Services\SendraCentiivRampService::extractOfficialNgnRateFromOrder($orderData),
        'sender_name' => \App\Services\SendraCentiivPayoutReceiptFactory::resolveReceiptSenderLabel(true, $orderData),
    ];

    return \App\Services\SendraIntermediaryDisburse::payUserFromPool($db, $wa, $ctx);
}

/**
 * @param array<string, mixed> $meta
 * @param array<string, mixed> $patch
 */
function sendra_centiiv_mark_meta(\PDO $db, string $id, array &$meta, array $patch): void
{
    $meta = array_merge($meta, $patch);
    $u = $db->prepare('UPDATE pending_transactions SET human_description = ? WHERE id = ?');
    $u->execute([json_encode($meta, JSON_UNESCAPED_UNICODE), $id]);
}

function sendra_centiiv_status_is_success(string $status): bool
{
    foreach (['fulfilled', 'complete', 'completed', 'success', 'paid', 'settled'] as $needle) {
        if (str_contains($status, $needle)) {
            return true;
        }
    }

    return false;
}

function sendra_centiiv_status_is_terminal_failure(string $status): bool
{
    foreach (['expired', 'failed', 'refunded', 'cancelled', 'canceled', 'rejected'] as $needle) {
        if (str_contains($status, $needle)) {
            return true;
        }
    }

    return false;
}

function sendra_centiiv_terminal_lock_path(string $orderId): string
{
    $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $orderId . '_sell') ?: 'order_sell';

    return sys_get_temp_dir() . '/sendra_centiiv_terminal_' . $safe;
}

function sendra_centiiv_terminal_lock_exists(string $orderId): bool
{
    return is_file(sendra_centiiv_terminal_lock_path($orderId));
}

function sendra_centiiv_claim_terminal_lock(string $orderId): bool
{
    $h = @fopen(sendra_centiiv_terminal_lock_path($orderId), 'xb');
    if ($h === false) {
        return false;
    }
    fwrite($h, (string) time());
    fclose($h);

    return true;
}

function sendra_centiiv_release_terminal_lock(string $orderId): void
{
    @unlink(sendra_centiiv_terminal_lock_path($orderId));
}
