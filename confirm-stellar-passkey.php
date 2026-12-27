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
use App\Services\StellarMemoHopRouter;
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

/**
 * @param array<string, mixed> $pending
 * @param array<string, mixed> $meta
 * @return array<string, mixed>|null
 */
function x402UnlockPayload(array $pending, array $meta): ?array
{
    if (empty($meta['x402_client'])) {
        return null;
    }
    $x402 = is_array($meta['x402'] ?? null) ? $meta['x402'] : [];
    $hash = trim((string) ($pending['tx_hash'] ?? $meta['transfer_tx_hash'] ?? ''));
    $explorer = $hash !== '' ? 'https://stellar.expert/explorer/public/tx/' . $hash : '';

    return [
        'resource' => (string) ($x402['resource'] ?? ''),
        'amount' => (string) ($pending['amount'] ?? $x402['amount'] ?? ''),
        'body' => (string) ($meta['x402_body'] ?? ''),
        'content_type' => (string) ($meta['x402_content_type'] ?? ''),
        'tx_hash' => $hash,
        'explorer_url' => $explorer,
    ];
}

function x402LooksLikeHtml(string $body, string $contentType): bool
{
    if (stripos($contentType, 'text/html') !== false) {
        return true;
    }
    $t = strtolower(substr(ltrim($body), 0, 32));

    return str_starts_with($t, '<!doctype html') || str_starts_with($t, '<html');
}

function x402PrettyJson(string $body): ?string
{
    json_decode($body);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return null;
    }
    $pretty = json_encode(json_decode($body), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return is_string($pretty) ? $pretty : null;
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
$liveClaims = $token !== '' ? PinConfirmTokenService::verify($token) : null;
$claims = $liveClaims;
$tokenExpired = false;
if ($claims === null && $token !== '') {
    $expiredClaims = PinConfirmTokenService::verify($token, true);
    if (is_array($expiredClaims)) {
        $claims = $expiredClaims;
        $tokenExpired = true;
    }
}

if (isset($_GET['api']) && (string) $_GET['api'] === '1') {
    if ($liveClaims === null || ($liveClaims['mode'] ?? '') !== PinConfirmTokenService::MODE_STELLAR_PASSKEY_CONFIRM) {
        jsonOut(['success' => false, 'error' => 'Invalid or expired confirm link.'], 401);
    }
    $claims = $liveClaims;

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
        $memoHop = !empty($meta[StellarMemoHopRouter::META_FLAG]);
        $hopsPending = ($feeHop && empty($meta['fee_hop_forward_tx_hash']))
            || ($memoHop && empty($meta['memo_hop_forward_tx_hash']));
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
                && !$hopsPending,
            'tx_hash' => (string) ($pending['tx_hash'] ?? ''),
            'relayerUrl' => $relayerUrl,
            'rpId' => 'usesendra.com',
            'rpName' => 'Sendra',
            'whatsapp_url' => $waUrl,
            'summary' => (string) ($meta['summary'] ?? ''),
            'x402_client' => !empty($meta['x402_client']),
            'x402' => (!empty($meta['x402_client']) && is_array($meta['x402'] ?? null)) ? [
                'resource' => (string) ($meta['x402']['resource'] ?? ''),
                'asset' => (string) ($meta['x402']['asset'] ?? ''),
                'payTo' => (string) ($meta['x402']['pay_to'] ?? $recipient),
                'amount' => (string) ($meta['x402']['amount'] ?? ($pending['amount'] ?? '')),
                'amountStroops' => (string) ($meta['x402']['amount_stroops'] ?? ''),
                'maxTimeoutSeconds' => (int) ($meta['x402']['maxTimeoutSeconds'] ?? 60),
                'network' => (string) ($meta['x402']['network'] ?? ''),
            ] : null,
            'x402_unlock' => (!empty($meta['x402_client']) && in_array($status, ['confirmed'], true))
                ? x402UnlockPayload($pending, $meta)
                : null,
            'fee_hop' => $feeHop ? [
                'gross_amount' => (string) ($pending['amount'] ?? ''),
                'net_amount' => (string) ($meta['net_amount'] ?? ''),
                'fee_amount' => (string) ($meta['fee_amount'] ?? ''),
                'final_destination' => (string) ($meta['final_destination'] ?? ''),
                'fee_wallet' => (string) ($meta['fee_wallet'] ?? $recipient),
            ] : null,
            'memo_hop' => $memoHop ? [
                'amount' => (string) ($pending['amount'] ?? ''),
                'final_destination' => (string) ($meta['final_destination'] ?? ''),
                'memo' => is_array($stellarMemo) ? (string) ($stellarMemo['value'] ?? '') : '',
                'pool' => $recipient,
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
            if (!empty($meta[StellarMemoHopRouter::META_FLAG]) && empty($meta['memo_hop_forward_tx_hash'])) {
                $retry = (new StellarMemoHopRouter($pendingTx))->forwardIfNeeded($pending);
                jsonOut([
                    'success' => !empty($retry['success']),
                    'already' => true,
                    'tx_hash' => (string) ($pending['tx_hash'] ?? ''),
                    'forward_tx_hash' => (string) ($retry['tx_hash'] ?? ''),
                    'forward_ok' => !empty($retry['success']),
                    'error' => empty($retry['success']) ? (string) ($retry['error'] ?? 'memo forward failed') : null,
                    'whatsapp_url' => $waUrl,
                ], !empty($retry['success']) ? 200 : 500);
            }
            $unlock = x402UnlockPayload($pending, $meta);
            jsonOut([
                'success' => true,
                'already' => true,
                'tx_hash' => (string) ($pending['tx_hash'] ?? ''),
                'explorer_url' => (string) ($unlock['explorer_url'] ?? ''),
                'whatsapp_url' => $waUrl,
                'x402_unlock' => $unlock,
            ]);
        }

        if (!empty($meta['x402_client'])) {
            $signed = trim((string) ($body['signed_transaction'] ?? $body['transaction'] ?? ''));
            if ($signed === '') {
                jsonOut(['success' => false, 'error' => 'Missing signed_transaction'], 400);
            }
            if ($status === 'pending' && empty($meta['pin_claimed'])) {
                if (!$pendingTx->claimForExecution($pendingId)) {
                    $fresh = $pendingTx->findById($pendingId);
                    if ($fresh && (string) ($fresh['status'] ?? '') === 'confirmed') {
                        $freshMeta = $pendingTx->decodeMeta($fresh);
                        jsonOut([
                            'success' => true,
                            'already' => true,
                            'tx_hash' => (string) ($fresh['tx_hash'] ?? ''),
                            'whatsapp_url' => $waUrl,
                            'x402_unlock' => x402UnlockPayload($fresh, $freshMeta),
                        ]);
                    }
                    jsonOut(['success' => false, 'error' => 'Could not claim transaction (already processing).'], 409);
                }
            }
            try {
                $intentSvc = new \App\Services\Agent\AgentIntentService(
                    $db,
                    $userModel,
                    $pendingTx,
                    $whatsapp
                );
                $done = $intentSvc->completeX402Passkey($pending, $user, $signed);
                jsonOut([
                    'success' => true,
                    'tx_hash' => (string) ($done['tx_hash'] ?? ''),
                    'explorer_url' => (string) ($done['explorer_url'] ?? ''),
                    'whatsapp_url' => $waUrl,
                    'x402_unlock' => [
                        'resource' => (string) ($done['resource'] ?? ''),
                        'amount' => (string) ($done['amount'] ?? ($pending['amount'] ?? '')),
                        'body' => (string) ($done['body'] ?? ''),
                        'content_type' => (string) ($done['content_type'] ?? ''),
                        'tx_hash' => (string) ($done['tx_hash'] ?? ''),
                        'explorer_url' => (string) ($done['explorer_url'] ?? ''),
                    ],
                ]);
            } catch (\Throwable $e) {
                $pendingTx->mergeMeta($pendingId, ['pin_claimed' => false, 'x402_error' => mb_substr($e->getMessage(), 0, 300)]);
                jsonOut(['success' => false, 'error' => $e->getMessage()], 400);
            }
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
        if (!empty($meta[StellarMemoHopRouter::META_FLAG]) && !empty($meta['final_destination'])) {
            $recipient = trim((string) $meta['final_destination']);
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
        } elseif (!empty($meta[StellarMemoHopRouter::META_FLAG])) {
            $freshPending = $pendingTx->findById($pendingId) ?? $pending;
            $memoHopForward = (new StellarMemoHopRouter($pendingTx))->forwardIfNeeded($freshPending);
            $finalDest = (string) ($meta['final_destination'] ?? '');
            $shortFinal = strlen($finalDest) > 12
                ? substr($finalDest, 0, 8) . '...' . substr($finalDest, -4)
                : $finalDest;
            $memoVal = is_array($meta['stellar_memo'] ?? null)
                ? (string) ($meta['stellar_memo']['value'] ?? '')
                : '';
            if (!empty($memoHopForward['success']) && empty($memoHopForward['skipped'])) {
                $fwdExplorer = (string) ($memoHopForward['explorer_url'] ?? $explorer);
                $confirmBody = "✅ *Stellar transfer confirmed!*\n\n" .
                    "Sent: *{$pending['amount']} {$asset}*\n" .
                    "To: `{$shortFinal}`\n" .
                    ($memoVal !== '' ? "Memo: *{$memoVal}*\n" : '');
                if ($fwdExplorer !== '') {
                    $whatsapp->sendCTAUrlButton($phone, $confirmBody, 'View on Stellar', $fwdExplorer);
                } else {
                    $whatsapp->sendMessage($phone, $confirmBody);
                }
            } elseif (empty($memoHopForward['success'])) {
                $err = (string) ($memoHopForward['error'] ?? 'forward failed');
                $whatsapp->sendMessage(
                    $phone,
                    "✅ Your passkey payment reached Sendra.\n⚠️ Could not forward with memo yet ({$err}). Support will retry — funds are safe."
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

$claimMode = is_array($claims) ? (string) ($claims['mode'] ?? '') : '';
$valid = $claims !== null && in_array($claimMode, [
    PinConfirmTokenService::MODE_STELLAR_PASSKEY_CONFIRM,
    PinConfirmTokenService::MODE_STELLAR_X402_UNLOCK,
], true);
$phone = $valid ? (string) $claims['phone'] : '';
$pendingId = $valid ? (string) ($claims['pending_id'] ?? '') : '';
$user = ($valid && $phone !== '') ? $userModel->findByPhone($phone) : null;
$pending = ($valid && $pendingId !== '') ? $pendingTx->findById($pendingId) : null;
$okUser = is_array($user) && StellarPasskeyUrls::userHasPasskey($user);
$okPending = is_array($pending) && (string) ($pending['user_phone'] ?? '') === $phone;
$unlock = null;
$showUnlock = false;
$pageMeta = [];
if ($okPending) {
    $pageMeta = $pendingTx->decodeMeta($pending);
    if (!empty($pageMeta['x402_client']) && (string) ($pending['status'] ?? '') === 'confirmed') {
        $unlock = x402UnlockPayload($pending, $pageMeta);
        $showUnlock = is_array($unlock);
    }
}
if ($tokenExpired || $claimMode === PinConfirmTokenService::MODE_STELLAR_X402_UNLOCK) {
    $valid = $valid && $showUnlock;
}
if ($claimMode === PinConfirmTokenService::MODE_STELLAR_X402_UNLOCK && !$showUnlock) {
    $valid = false;
}

$unlockViewUrl = '';
$unlockOpenUrl = '';
if ($showUnlock && $pendingId !== '' && $phone !== '') {
    $unlockViewUrl = StellarPasskeyUrls::buildUnlockViewUrl($pendingId, $phone);
    $unlockOpenUrl = StellarPasskeyUrls::buildUnlockOpenUrl($pendingId, $phone);
}

if (isset($_GET['open']) && (string) $_GET['open'] === '1') {
    if (!$showUnlock || !is_array($unlock)) {
        http_response_code($valid ? 404 : 401);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo $valid ? 'Unlocked resource is not available.' : 'Invalid or expired unlock link.';
        exit;
    }
    $openBody = (string) ($unlock['body'] ?? '');
    $openCt = trim((string) ($unlock['content_type'] ?? ''));
    if ($openCt === '') {
        $openCt = x402LooksLikeHtml($openBody, '') ? 'text/html; charset=UTF-8' : 'text/plain; charset=UTF-8';
    }
    header('Content-Type: ' . $openCt);
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    if (x402LooksLikeHtml($openBody, $openCt)) {
        header('Content-Security-Policy: sandbox allow-scripts allow-popups allow-popups-to-escape-sandbox allow-forms');
    }
    echo $openBody !== '' ? $openBody : 'The merchant returned an empty body.';
    exit;
}

$pageConfig = [
    'token' => $token,
    'apiUrl' => 'confirm-stellar-passkey.php?api=1&token=' . rawurlencode($token),
    'whatsappUrl' => $waUrl,
    'unlockViewUrl' => $unlockViewUrl,
    'unlockOpenUrl' => $unlockOpenUrl,
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#075E54">
    <title><?= $showUnlock ? 'Unlocked' : 'Authenticate' ?> · Sendra</title>
    <style>
        :root { --brand:#075E54; --accent:#25D366; --bg:#f4f7f6; --muted:#667085; --danger:#d92d20; --border:#e4e7ec; }
        * { box-sizing: border-box; }
        body { margin:0; min-height:100vh; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
            background:linear-gradient(160deg,#e8f5f0 0%,var(--bg) 45%,#eef2ff 100%); display:flex; align-items:center; justify-content:center; padding:24px 16px; }
        body.unlock-page { display:block; padding:0; background:#fff; }
        .card { width:100%; max-width:400px; background:#fff; border-radius:20px; border:1px solid var(--border); padding:28px 24px; box-shadow:0 12px 40px rgba(7,94,84,.12); }
        .unlock-shell { display:grid; grid-template-columns:280px minmax(0,1fr); min-height:100vh; height:100vh; }
        .unlock-shell:has(.unlock-rail.collapsed) { grid-template-columns:96px minmax(0,1fr); }
        .unlock-rail { display:flex; flex-direction:column; border-right:1px solid var(--border); background:#f8faf9; min-width:0; }
        .unlock-tab { appearance:none; border:0; border-bottom:1px solid var(--border); background:#fff; color:var(--brand); font:700 .92rem/1 inherit;
            letter-spacing:.04em; text-transform:uppercase; text-align:left; padding:16px 18px; cursor:pointer; }
        .unlock-tab[aria-expanded="false"] { border-bottom:0; }
        .unlock-rail-body { padding:16px 18px 20px; overflow:auto; }
        .unlock-rail.collapsed .unlock-rail-body { display:none; }
        .unlock-rail h1 { margin:0 0 8px; font-size:1.2rem; color:#101828; }
        .unlock-meta { font-size:.92rem; color:#344054; line-height:1.55; margin:12px 0; word-break:break-word; }
        .unlock-meta a { color:var(--brand); }
        .unlock-main { min-width:0; min-height:0; height:100vh; display:flex; flex-direction:column; background:#fff; }
        pre.unlock-json { margin:0; padding:20px; border:0; border-radius:0; background:#0f172a; color:#e2e8f0; overflow:auto; flex:1; min-height:0;
            font-size:.88rem; white-space:pre-wrap; word-break:break-word; }
        iframe.unlock-html { width:100%; height:100%; flex:1; min-height:0; border:0; border-radius:0; background:#fff; margin:0; }
        .unlock-rail .btn { margin-top:12px; }
        .unlock-rail .btn:not(.wa) { background:#fff; color:var(--brand); border:1px solid var(--border); }
        @media (max-width: 800px) {
            .unlock-shell, .unlock-shell:has(.unlock-rail.collapsed) { grid-template-columns:1fr; grid-template-rows:auto minmax(0,1fr); height:100vh; }
            .unlock-rail { border-right:0; border-bottom:1px solid var(--border); }
            .unlock-main { height:auto; min-height:0; }
        }
        .brand { font-size:13px; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--brand); }
        h1 { margin:8px 0; font-size:1.35rem; }
        p { color:var(--muted); line-height:1.5; margin:0 0 10px; }
        .btn { display:none; width:100%; border:0; border-radius:12px; padding:14px; font-size:1rem; font-weight:600; cursor:pointer; background:var(--brand); color:#fff; margin-top:16px; text-align:center; text-decoration:none; }
        .btn.show { display:block; }
        .btn:disabled { opacity:.55; cursor:not-allowed; }
        .btn.wa { background:var(--accent); }
        .err { color:var(--danger); display:none; margin-top:12px; white-space:pre-wrap; }
        .status-wrap { margin:10px 0 0; }
        .status-wrap[hidden] { display:none !important; }
        .progress { height:6px; background:#e8eef0; border-radius:999px; overflow:hidden; margin:0 0 10px; }
        .progress-bar { height:100%; width:42%; background:linear-gradient(90deg,var(--brand),var(--accent)); border-radius:999px; transition:width .35s ease; }
        .progress.indeterminate .progress-bar { width:42%; transition:none; animation:sendra-progress-slide 1.15s ease-in-out infinite; }
        .progress.done .progress-bar { width:100%; animation:none; }
        @keyframes sendra-progress-slide { 0% { transform:translateX(-120%); } 100% { transform:translateX(260%); } }
        .status { color:var(--muted); font-size:.95rem; line-height:1.5; margin:0; min-height:1.2em; }
    </style>
</head>
<body class="<?= $showUnlock ? 'unlock-page' : '' ?>">
<?php if ($showUnlock && is_array($unlock) && $valid && $okUser && $okPending): ?>
    <?php
        $unlockBody = (string) ($unlock['body'] ?? '');
        $unlockCt = (string) ($unlock['content_type'] ?? '');
        $unlockJson = x402PrettyJson($unlockBody);
        $unlockIsHtml = x402LooksLikeHtml($unlockBody, $unlockCt);
        $unlockExplorer = (string) ($unlock['explorer_url'] ?? '');
        $unlockHash = (string) ($unlock['tx_hash'] ?? '');
    ?>
    <div class="unlock-shell">
      <aside class="unlock-rail" id="unlock-rail">
        <button class="unlock-tab" id="unlock-tab" type="button" aria-expanded="true" aria-controls="unlock-rail-body">Payment</button>
        <div class="unlock-rail-body" id="unlock-rail-body">
          <div class="brand">Sendra · Stellar</div>
          <h1>Unlocked</h1>
          <p>Payment settled.</p>
          <div class="unlock-meta">
            <?php if ((string) ($unlock['amount'] ?? '') !== ''): ?>
              <strong>Paid</strong> <?= h((string) $unlock['amount']) ?> USDC<br>
            <?php endif; ?>
            <?php if ((string) ($unlock['resource'] ?? '') !== ''): ?>
              <strong>Resource</strong> <?= h((string) $unlock['resource']) ?><br>
            <?php endif; ?>
            <?php if ($unlockHash !== ''): ?>
              <strong>Tx</strong> <?= h($unlockHash) ?><br>
            <?php endif; ?>
            <?php if ($unlockExplorer !== '' && str_starts_with($unlockExplorer, 'https://stellar.expert/')): ?>
              <a href="<?= h($unlockExplorer) ?>" target="_blank" rel="noopener">View transaction on Stellar</a>
            <?php endif; ?>
          </div>
          <?php if ($unlockOpenUrl !== ''): ?>
            <a class="btn show" href="<?= h($unlockOpenUrl) ?>" target="_blank" rel="noopener">Open unlocked resource</a>
          <?php endif; ?>
          <a class="btn wa show" href="<?= h($waUrl) ?>">Back to WhatsApp</a>
        </div>
      </aside>
      <main class="unlock-main">
        <?php if ($unlockJson !== null && !$unlockIsHtml): ?>
          <pre class="unlock-json"><?= h($unlockJson) ?></pre>
        <?php elseif ($unlockIsHtml): ?>
          <iframe class="unlock-html" sandbox="allow-scripts allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" title="Unlocked content" srcdoc="<?= h($unlockBody) ?>"></iframe>
        <?php else: ?>
          <pre class="unlock-json"><?= h($unlockBody !== '' ? $unlockBody : 'The merchant returned an empty body.') ?></pre>
        <?php endif; ?>
      </main>
    </div>
    <script>
      (function () {
        var rail = document.getElementById('unlock-rail');
        var tab = document.getElementById('unlock-tab');
        if (!rail || !tab) return;
        function setOpen(open) {
          tab.setAttribute('aria-expanded', open ? 'true' : 'false');
          rail.classList.toggle('collapsed', !open);
        }
        if (window.matchMedia('(max-width: 800px)').matches) setOpen(false);
        tab.addEventListener('click', function () {
          setOpen(tab.getAttribute('aria-expanded') === 'false');
        });
      })();
      <?php if ($unlockViewUrl !== ''): ?>
      if (window.history && history.replaceState) {
        history.replaceState(null, '', <?= json_encode($unlockViewUrl, JSON_UNESCAPED_SLASHES) ?>);
      }
      <?php endif; ?>
    </script>
<?php else: ?>
<div class="card" id="card">
    <div class="brand">Sendra · Stellar</div>
    <h1 id="title">Authenticate</h1>
    <?php if (!$valid || !$okUser || !$okPending): ?>
        <p>This link is invalid or expired.</p>
        <a class="btn wa show" href="<?= h($waUrl) ?>">Back to WhatsApp</a>
    <?php else: ?>
        <div class="status-wrap" id="status-wrap">
          <div class="progress indeterminate" id="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-label="Authentication progress">
            <div class="progress-bar" id="progress-bar"></div>
          </div>
          <p class="status" id="hint" aria-live="polite">Opening your device authenticator…</p>
        </div>
        <div id="details" style="display:none;margin:12px 0;padding:12px;border:1px solid var(--border);border-radius:12px;background:#fafafa;font-size:.92rem;color:#344054;line-height:1.45;"></div>
        <div id="unlock" hidden>
          <div class="unlock-meta" id="unlock-meta"></div>
          <pre class="unlock-json" id="unlock-json" hidden></pre>
          <iframe class="unlock-html" id="unlock-html" hidden sandbox="allow-scripts allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" title="Unlocked content"></iframe>
        </div>
        <a class="btn wa" id="wa-back" href="<?= h($waUrl) ?>">Back to WhatsApp</a>
        <div class="err" id="err"></div>
    <?php endif; ?>
</div>
<?php if ($valid && $okUser && $okPending && !$showUnlock): ?>
<?php $confirmJsVer = @filemtime(__DIR__ . '/../public/stellar-passkey/confirm.js') ?: time(); ?>
<script type="module">
import '/stellar-passkey/confirm.js?v=<?= (int) $confirmJsVer ?>';

const page = <?= json_encode($pageConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const hint = document.getElementById('hint');
const details = document.getElementById('details');
const statusWrap = document.getElementById('status-wrap');
const progressEl = document.getElementById('progress');
const progressBar = document.getElementById('progress-bar');
const errEl = document.getElementById('err');
const card = document.getElementById('card');
const titleEl = document.getElementById('title');
const unlockEl = document.getElementById('unlock');
const unlockMeta = document.getElementById('unlock-meta');
const unlockJson = document.getElementById('unlock-json');
let unlockHtml = document.getElementById('unlock-html');
const waBack = document.getElementById('wa-back');
let ctx = null;
let busy = false;

function setStatus(m, { showBar = true } = {}) {
  const msg = m || '';
  if (hint) hint.textContent = msg;
  if (!msg) {
    if (statusWrap) statusWrap.hidden = true;
    return;
  }
  if (statusWrap) statusWrap.hidden = false;
  if (!progressEl || !progressBar) return;
  if (!showBar) {
    progressEl.style.display = 'none';
    return;
  }
  progressEl.style.display = '';
  if (/done|already confirmed/i.test(msg)) {
    progressEl.classList.remove('indeterminate');
    progressEl.classList.add('done');
    progressBar.style.width = '100%';
  } else if (/finishing/i.test(msg)) {
    progressEl.classList.remove('indeterminate', 'done');
    progressBar.style.width = '75%';
  } else {
    progressEl.classList.add('indeterminate');
    progressEl.classList.remove('done');
    progressBar.style.width = '42%';
  }
}
function setErr(m) { errEl.style.display = m ? 'block' : 'none'; errEl.textContent = m || ''; }
function goWhatsApp(url) {
  const dest = url || page.whatsappUrl;
  if (dest) window.location.replace(dest);
}
function looksLikeHtml(body, contentType) {
  const ct = String(contentType || '').toLowerCase();
  if (ct.includes('text/html')) return true;
  const t = String(body || '').trim().slice(0, 32).toLowerCase();
  return t.startsWith('<!doctype html') || t.startsWith('<html');
}
function prettyJson(body) {
  try { return JSON.stringify(JSON.parse(body), null, 2); }
  catch (e) { return null; }
}
function escHtml(value) {
  return String(value || '').replace(/[&<>"']/g, (ch) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[ch]));
}
function mountHtmlUnlock(body) {
  if (!unlockEl) return;
  const frame = document.createElement('iframe');
  frame.className = 'unlock-html';
  frame.id = 'unlock-html';
  frame.setAttribute('sandbox', 'allow-scripts allow-popups allow-popups-to-escape-sandbox');
  frame.setAttribute('referrerpolicy', 'no-referrer');
  frame.title = 'Unlocked content';
  if (unlockHtml) unlockHtml.replaceWith(frame);
  else unlockEl.appendChild(frame);
  unlockHtml = frame;
  frame.srcdoc = body;
}
function showUnlock(unlock, whatsappUrl) {
  const data = unlock || {};
  const body = String(data.body || '');
  const ct = String(data.content_type || '');
  if (card) card.classList.add('unlock');
  if (titleEl) titleEl.textContent = 'Unlocked';
  if (details) details.style.display = 'none';
  setStatus('Payment settled. Here is the paid resource.', { showBar: false });
  if (unlockEl) unlockEl.hidden = false;
  const bits = [];
  if (data.amount) bits.push('<strong>Paid</strong> ' + escHtml(data.amount) + ' USDC');
  if (data.resource) bits.push('<strong>Resource</strong> ' + escHtml(data.resource));
  if (data.explorer_url && /^https:\/\/stellar\.expert\//.test(String(data.explorer_url))) {
    bits.push('<a href="' + escHtml(data.explorer_url) + '" target="_blank" rel="noopener">View transaction on Stellar</a>');
  }
  if (unlockMeta) unlockMeta.innerHTML = bits.join('<br>');
  const json = prettyJson(body);
  if (unlockJson) unlockJson.hidden = true;
  if (unlockHtml) unlockHtml.hidden = true;
  if (json !== null && !looksLikeHtml(body, ct)) {
    if (unlockJson) {
      unlockJson.hidden = false;
      unlockJson.textContent = json;
    }
  } else if (looksLikeHtml(body, ct)) {
    mountHtmlUnlock(body);
  } else if (unlockJson) {
    unlockJson.hidden = false;
    unlockJson.textContent = body || 'The merchant returned an empty body.';
  }
  if (waBack) {
    waBack.href = whatsappUrl || page.whatsappUrl;
    waBack.classList.add('show');
  }
}
function shortAddr(a) {
  a = String(a || '');
  return a.length > 12 ? a.slice(0, 8) + '…' + a.slice(-4) : a;
}
function renderDetails(data) {
  if (!details) return;
  const cur = data.currency || 'USDC';
  const hop = data.fee_hop;
  const memoHop = data.memo_hop;
  let html = '';
  if (hop && hop.net_amount) {
    html =
      '<strong>Send</strong> ' + hop.net_amount + ' ' + cur + '<br>' +
      '<strong>To</strong> ' + shortAddr(hop.final_destination) + '<br>' +
      '<strong>WhatsApp fee</strong> ' + hop.fee_amount + ' ' + cur + '<br>' +
      '<strong>Total you sign</strong> ' + (hop.gross_amount || data.amount) + ' ' + cur + '<br>' +
      '<span style="color:#667085">Fee is routed via Sendra, then the net amount is forwarded.</span>';
  } else if (memoHop && memoHop.final_destination) {
    html =
      '<strong>Amount</strong> ' + (memoHop.amount || data.amount || '') + ' ' + cur + '<br>' +
      '<strong>To</strong> ' + shortAddr(memoHop.final_destination) +
      (memoHop.memo ? ('<br><strong>Memo</strong> ' + memoHop.memo) : '');
  } else if (data.x402_client && data.x402) {
    html =
      '<strong>Pay</strong> ' + (data.x402.amount || data.amount || '') + ' ' + cur + '<br>' +
      '<strong>Merchant</strong> ' + shortAddr(data.x402.payTo || data.recipient) + '<br>' +
      '<span style="color:#667085">Unlocks ' + String(data.x402.resource || 'the paid resource') + '</span>';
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
  setStatus('Opening your device authenticator…');
  try {
    if (!ctx) ctx = await loadContext();
    if (ctx.already_done) {
      if (ctx.x402_client && ctx.x402_unlock) {
        window.location.reload();
        return;
      }
      setStatus('Already confirmed. Returning to WhatsApp…');
      goWhatsApp(page.whatsappUrl);
      return;
    }
    setStatus('Confirm on your device…');
    let completeBody;
    if (ctx.x402_client) {
      const signed = await window.SendraStellarPasskeyConfirm.signX402Payment(ctx);
      completeBody = { action: 'complete', signed_transaction: signed.signedTransaction };
    } else {
      const { txHash } = await window.SendraStellarPasskeyConfirm.signStellarUsdcTransfer(ctx);
      completeBody = { action: 'complete', tx_hash: txHash };
    }
    setStatus('Finishing…');
    const res = await fetch(page.apiUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(completeBody),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) throw new Error(data.error || 'Complete failed');
    if (ctx.x402_client) {
      setStatus('Payment settled. Loading the paid resource…', { showBar: false });
      window.location.reload();
      return;
    }
    setStatus('Done. Returning to WhatsApp…');
    goWhatsApp(data.whatsapp_url || page.whatsappUrl);
  } catch (e) {
    console.error(e);
    busy = false;
    setStatus('Authentication failed.', { showBar: false });
    setErr(e?.message || String(e) || 'Could not authenticate with passkey.');
  }
}

authenticate();
</script>
<?php endif; ?>
<?php endif; ?>
</body>
</html>
