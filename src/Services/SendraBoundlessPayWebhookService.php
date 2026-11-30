<?php

declare(strict_types=1);

namespace App\Services;

use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\WhatsAppBotResolver;

/**
 * BoundlessPay webhooks → transfer lifecycle + (legacy) VA checkout funding.
 *
 * Preferred funding for all BoundlessPay rails: Centiiv NGN VA → Centiiv pool →
 * BoundlessPay NGN wallet (see SendraCentiivWebhookService), then MoMo transfer.
 * BoundlessPay webhooks still own transfer.completed receipts.
 */
final class SendraBoundlessPayWebhookService
{
    public function __construct(
        private \PDO $db,
        private string $accessToken,
        private string $aptosPhoneId
    ) {
    }

    /**
     * Whether this pending sell is on the BoundlessPay XOF rail (not Centiiv XOF).
     *
     * @param array<string, mixed> $meta
     */
    public static function isBoundlessPayXofRail(array $meta): bool
    {
        $sellCtx = isset($meta['sell_ctx']) && is_array($meta['sell_ctx']) ? $meta['sell_ctx'] : [];
        $rail = strtolower(trim((string) ($meta['payout_rail'] ?? $sellCtx['payout_rail'] ?? '')));
        // Explicit Centiiv rail wins when/if Centiiv XOF is enabled later.
        if ($rail === 'centiiv') {
            return false;
        }
        if ($rail === 'boundlesspay' || $rail === 'boundless') {
            return true;
        }

        $funding = strtolower(trim((string) ($meta['funding_rail'] ?? $sellCtx['funding_rail'] ?? '')));
        if (in_array($funding, ['boundlesspay_va', 'boundlesspay', 'boundlesspay_wallet', 'centiiv_va'], true)) {
            // centiiv_va alone is ambiguous (Kora also uses it) — require BP rail/fiat below if only that.
            if ($funding !== 'centiiv_va') {
                return true;
            }
        }
        $kind = strtolower(trim((string) ($meta['kind'] ?? $meta['sendra_ramp_kind'] ?? $sellCtx['kind'] ?? '')));
        if (in_array($kind, [
            'boundlesspay_centiiv_va_funding',
            'boundlesspay_funding',
            'boundlesspay_xof_va_funding',
            'arc_centiiv_offramp',
            'stellar_centiiv_offramp',
        ], true) && ($rail === 'boundlesspay' || $rail === 'boundless'
            || strtoupper((string) ($meta['fiat'] ?? $sellCtx['fiat'] ?? '')) === 'XOF')
        ) {
            return true;
        }

        // Default XOF path while Centiiv XOF is not ready: BoundlessPay owns MoMo.
        $fiat = strtoupper(trim((string) ($meta['fiat'] ?? $sellCtx['fiat'] ?? '')));
        if ($fiat === 'XOF' && SendraBoundlessPayRampService::isXofRail()) {
            return true;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $event Full BoundlessPay webhook JSON
     */
    public function handle(array $event): void
    {
        $type = (string) ($event['type'] ?? $event['event'] ?? '');
        $object = self::unwrapObject($event);
        if ($object === null) {
            error_log('BOUNDLESSPAY WEBHOOK svc: no object for type=' . $type);

            return;
        }

        if (str_starts_with($type, 'transfer.')) {
            $this->handleTransferEvent($type, $object, $event);

            return;
        }

        if (str_starts_with($type, 'deposit.')
            || str_starts_with($type, 'checkout_session.')
            || str_starts_with($type, 'checkout.')
            || $type === 'payment.completed'
        ) {
            $this->handleFundingEvent($type, $object, $event);

            return;
        }

        error_log('BOUNDLESSPAY WEBHOOK svc: unhandled type=' . $type);
    }

    /**
     * Deposit / checkout paid → createXofTransfer.
     *
     * @param array<string, mixed> $object
     * @param array<string, mixed> $event
     */
    private function handleFundingEvent(string $type, array $object, array $event): void
    {
        $status = strtolower(trim((string) ($object['status'] ?? '')));
        $objectType = strtolower(trim((string) ($object['object'] ?? '')));
        $id = trim((string) ($object['id'] ?? ''));

        error_log(
            "BOUNDLESSPAY WEBHOOK svc: funding type={$type} id={$id} status={$status} object={$objectType}"
        );

        $failed = in_array($type, [
            'deposit.failed',
            'deposit.reversed',
            'checkout_session.failed',
            'checkout_session.expired',
            'checkout_session.cancelled',
            'checkout.failed',
            'checkout.expired',
            'checkout.cancelled',
        ], true) || in_array($status, ['failed', 'reversed', 'expired', 'cancelled'], true);

        if ($failed) {
            $this->notifyFundingFailure($type, $object);

            return;
        }

        $settled = in_array($type, [
            'deposit.completed',
            'deposit.settled',
            'checkout_session.paid',
            'checkout.paid',
            'payment.completed',
        ], true) || in_array($status, ['completed', 'settled', 'paid', 'success', 'successful'], true);

        // Early deposit.detected / checkout pending — log only.
        if (!$settled) {
            error_log('BOUNDLESSPAY WEBHOOK svc: funding non-terminal type=' . $type . ' status=' . $status);

            return;
        }

        $pending = $this->lookupPendingForFunding($object);
        if ($pending === null) {
            error_log(
                'BOUNDLESSPAY WEBHOOK svc: no pending for funding id=' . $id
                . ' checkout=' . ($object['checkout_id'] ?? $object['checkout_session_id'] ?? '')
                . ' va=' . $this->fundingAccountNumber($object)
            );

            return;
        }

        $repo = new PendingTransactionRepository($this->db);
        $meta = $repo->decodeMeta($pending);
        $pendingId = (string) $pending['id'];
        $phone = trim((string) ($pending['user_phone'] ?? $meta['user_phone'] ?? ''));

        $patch = array_filter([
            'payout_rail' => 'boundlesspay',
            'funding_rail' => 'boundlesspay_va',
            'boundlesspay_last_funding_event' => $type,
            'boundlesspay_last_funding_event_id' => (string) ($event['id'] ?? ''),
            'boundlesspay_deposit_id' => str_starts_with($id, 'dep_') ? $id : (string) ($object['deposit_id'] ?? ''),
            'boundlesspay_checkout_id' => str_starts_with($id, 'chk_')
                ? $id
                : (string) ($meta['boundlesspay_checkout_id'] ?? $object['checkout_id'] ?? ''),
            'boundlesspay_funding_status' => $status !== '' ? $status : 'paid',
            'boundlesspay_funded_at' => gmdate('c'),
        ], static fn ($v) => $v !== null && $v !== '');
        $repo->mergeMeta($pendingId, $patch);
        $meta = array_merge($meta, $patch);

        if (!empty($meta['boundlesspay_transfer_id'])) {
            error_log('BOUNDLESSPAY WEBHOOK svc: MoMo already created for pending ' . $pendingId);

            return;
        }

        $receivedNgn = null;
        foreach (['amount_paid', 'amount', 'settled_amount', 'credited_amount'] as $k) {
            if (isset($object[$k]) && is_numeric($object[$k]) && (float) $object[$k] > 0) {
                $receivedNgn = (float) $object[$k];
                break;
            }
        }

        $res = SendraBoundlessPayOrchestrator::triggerXofPayoutAfterVaFunding(
            $this->db,
            $pendingId,
            $meta,
            $object,
            $receivedNgn
        );

        if (empty($res['success'])) {
            $err = (string) ($res['error'] ?? 'unknown');
            error_log('BOUNDLESSPAY WEBHOOK svc: createXofTransfer failed pending=' . $pendingId . ' err=' . $err);
            if ($phone !== '') {
                try {
                    $this->whatsappFor($phone, $meta)->sendMessage(
                        $phone,
                        "⚠️ *MoMo payout delayed*\n\n" .
                        "We received your Naira funding, but could not start the XOF MoMo payout yet.\n\n" .
                        "{$err}\n\nContact support@usesendra.com if this persists."
                    );
                } catch (\Throwable $e) {
                    error_log('BOUNDLESSPAY WEBHOOK svc funding fail notify: ' . $e->getMessage());
                }
            }

            return;
        }

        if (!empty($res['already'])) {
            return;
        }

        if ($phone === '') {
            return;
        }

        $xof = (string) ($res['destination_amount'] ?? '');
        $ref = (string) ($res['reference'] ?? $res['transfer_id'] ?? '');
        $transferId = (string) ($res['transfer_id'] ?? '');
        $status = strtolower((string) ($res['status'] ?? ''));

        // Test rails often complete immediately; transfer.completed can race before meta is saved.
        if ($status === 'completed' && $transferId !== '') {
            $pending = $this->findPendingById($pendingId) ?? $pending;
            $freshMeta = array_merge($meta, [
                'boundlesspay_transfer_id' => $transferId,
                'boundlesspay_reference' => $ref,
                'boundlesspay_status' => 'completed',
                'boundlesspay_xof_amount' => $xof !== '' ? $xof : ($meta['boundlesspay_xof_amount'] ?? null),
                'boundlesspay_destination_currency' => 'XOF',
            ]);
            $transferObj = [
                'id' => $transferId,
                'reference' => $ref,
                'status' => 'completed',
                'destination_currency' => 'XOF',
                'destination_amount' => $xof,
                'amount' => isset($object['amount_paid']) ? (string) $object['amount_paid'] : (string) ($object['amount'] ?? ''),
                'account_number' => (string) ($freshMeta['account_number'] ?? $freshMeta['sell_ctx']['account_number'] ?? ''),
                'recipient_name' => (string) ($freshMeta['account_name'] ?? 'MoMo User'),
            ];
            $this->sendXofReceipt($phone, $pending, $freshMeta, $transferObj);

            return;
        }

        try {
            $msg = "✅ *Naira received — MoMo payout submitted*\n\nYour XOF transfer is being processed.";
            if ($xof !== '') {
                $msg .= "\nAmount: *{$xof} XOF*";
            }
            if ($ref !== '') {
                $msg .= "\nRef: `{$ref}`";
            }
            $msg .= "\n\nYou'll get a receipt when it completes.";
            $this->whatsappFor($phone, $meta)->sendMessage($phone, $msg);
        } catch (\Throwable $e) {
            error_log('BOUNDLESSPAY WEBHOOK svc submitted notify: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $object
     */
    private function notifyFundingFailure(string $type, array $object): void
    {
        $pending = $this->lookupPendingForFunding($object);
        if ($pending === null) {
            error_log('BOUNDLESSPAY WEBHOOK svc: funding failure unmatched type=' . $type);

            return;
        }
        $repo = new PendingTransactionRepository($this->db);
        $meta = $repo->decodeMeta($pending);
        if (!empty($meta['boundlesspay_funding_failure_notified'])) {
            return;
        }
        $phone = trim((string) ($pending['user_phone'] ?? $meta['user_phone'] ?? ''));
        if ($phone === '') {
            return;
        }
        $reason = trim((string) ($object['failure_reason'] ?? $object['status'] ?? $type));
        try {
            $this->whatsappFor($phone, $meta)->sendMessage(
                $phone,
                "⚠️ *Naira funding update*\n\n" .
                "Your Naira funding payment reported: *{$reason}*.\n\n" .
                "If you already transferred funds, contact support@usesendra.com with this message."
            );
            $repo->mergeMeta((string) $pending['id'], [
                'boundlesspay_funding_failure_notified' => true,
                'boundlesspay_funding_failure_at' => gmdate('c'),
                'boundlesspay_funding_status' => (string) ($object['status'] ?? $type),
            ]);
        } catch (\Throwable $e) {
            error_log('BOUNDLESSPAY WEBHOOK svc funding failure notify: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $object
     * @return array<string, mixed>|null
     */
    private function lookupPendingForFunding(array $object): ?array
    {
        $meta = isset($object['metadata']) && is_array($object['metadata']) ? $object['metadata'] : [];
        $pendingFromMeta = trim((string) ($meta['sendra_pending_id'] ?? $meta['pending_id'] ?? ''));
        if ($pendingFromMeta !== '') {
            $row = $this->findPendingById($pendingFromMeta);
            if ($row !== null) {
                return $row;
            }
        }

        $checkoutId = trim((string) (
            (str_starts_with((string) ($object['id'] ?? ''), 'chk_') ? $object['id'] : '')
            ?: ($object['checkout_id'] ?? $object['checkout_session_id'] ?? $meta['checkout_id'] ?? '')
        ));
        if ($checkoutId !== '') {
            $row = $this->findPendingByMetaField('boundlesspay_checkout_id', $checkoutId);
            if ($row !== null) {
                return $row;
            }
        }

        $va = $this->fundingAccountNumber($object);
        if ($va !== '') {
            $row = $this->findPendingByMetaField('boundlesspay_va_account_number', $va);
            if ($row !== null) {
                return $row;
            }
        }

        $depositId = trim((string) (
            (str_starts_with((string) ($object['id'] ?? ''), 'dep_') ? $object['id'] : '')
            ?: ($object['deposit_id'] ?? '')
        ));
        if ($depositId !== '') {
            $row = $this->findPendingByMetaField('boundlesspay_deposit_id', $depositId);
            if ($row !== null) {
                return $row;
            }
        }

        $reference = trim((string) ($object['reference'] ?? $meta['reference'] ?? ''));
        if ($reference !== '' && str_starts_with($reference, 'SENDRA-XOF-')) {
            $row = $this->findPendingByMetaField('boundlesspay_checkout_reference', $reference);
            if ($row !== null) {
                return $row;
            }
            // Reference embeds truncated pending id: SENDRA-XOF-{10 chars}
            $suffix = substr($reference, strlen('SENDRA-XOF-'));
            if ($suffix !== '') {
                $row = $this->findPendingByIdPrefix($suffix);
                if ($row !== null) {
                    return $row;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $object
     */
    private function fundingAccountNumber(array $object): string
    {
        $ins = isset($object['instructions']) && is_array($object['instructions']) ? $object['instructions'] : [];
        foreach ([
            $object['account_number'] ?? null,
            $object['virtual_account_number'] ?? null,
            $ins['account_number'] ?? null,
            $object['destination_account_number'] ?? null,
        ] as $cand) {
            $v = trim((string) ($cand ?? ''));
            if ($v !== '' && !str_starts_with($v, '+')) {
                return $v;
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $transfer
     * @param array<string, mixed> $event
     */
    private function handleTransferEvent(string $type, array $transfer, array $event): void
    {
        $transferId = trim((string) ($transfer['id'] ?? ''));
        $reference = trim((string) ($transfer['reference'] ?? ''));
        $status = strtolower(trim((string) ($transfer['status'] ?? '')));
        $destCcy = strtoupper(trim((string) ($transfer['destination_currency'] ?? '')));

        error_log(
            "BOUNDLESSPAY WEBHOOK svc: type={$type} id={$transferId} ref={$reference} status={$status} ccy={$destCcy}"
        );

        $pending = $this->lookupPending($transferId, $reference);
        if ($pending === null) {
            error_log(
                'BOUNDLESSPAY WEBHOOK svc: no pending_transactions match for transfer_id='
                . $transferId . ' ref=' . $reference
            );

            return;
        }

        $repo = new PendingTransactionRepository($this->db);
        $meta = $repo->decodeMeta($pending);
        $phone = trim((string) ($pending['user_phone'] ?? $meta['user_phone'] ?? ''));
        if ($phone === '') {
            error_log('BOUNDLESSPAY WEBHOOK svc: pending ' . ($pending['id'] ?? '') . ' has no user_phone');

            return;
        }

        // Keep correlation fresh even before terminal success.
        $patch = array_filter([
            'payout_rail' => 'boundlesspay',
            'boundlesspay_transfer_id' => $transferId !== '' ? $transferId : null,
            'boundlesspay_reference' => $reference !== '' ? $reference : null,
            'boundlesspay_status' => $status !== '' ? $status : null,
            'boundlesspay_destination_currency' => $destCcy !== '' ? $destCcy : 'XOF',
            'boundlesspay_xof_amount' => isset($transfer['destination_amount']) ? (string) $transfer['destination_amount'] : null,
            'boundlesspay_ngn_amount' => isset($transfer['amount']) ? (string) $transfer['amount'] : null,
            'boundlesspay_rate' => isset($transfer['rate']) ? (string) $transfer['rate'] : null,
            'boundlesspay_fee' => isset($transfer['fee']) ? (string) $transfer['fee'] : null,
            'boundlesspay_last_event' => $type,
            'boundlesspay_last_event_id' => (string) ($event['id'] ?? ''),
        ], static fn ($v) => $v !== null && $v !== '');
        $repo->mergeMeta((string) $pending['id'], $patch);
        $meta = array_merge($meta, $patch);

        if (in_array($type, ['transfer.failed', 'transfer.cancelled'], true)
            || in_array($status, ['failed', 'cancelled'], true)
        ) {
            $this->notifyFailure($phone, $meta, $transfer, $type);

            return;
        }

        if ($type !== 'transfer.completed' && $status !== 'completed') {
            return;
        }

        if (!self::isBoundlessPayXofRail($meta) && $destCcy !== 'XOF') {
            error_log('BOUNDLESSPAY WEBHOOK svc: skip non-XOF receipt ccy=' . $destCcy);

            return;
        }

        $this->sendXofReceipt($phone, $pending, $meta, $transfer);
    }

    /**
     * @param array<string, mixed> $pending
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $transfer
     */
    private function sendXofReceipt(string $phone, array $pending, array $meta, array $transfer): void
    {
        if (!empty($meta['sell_receipt_sent']) || !empty($meta['boundlesspay_receipt_sent'])) {
            error_log('BOUNDLESSPAY WEBHOOK svc: receipt already sent for pending ' . ($pending['id'] ?? ''));

            return;
        }

        $transferId = trim((string) ($transfer['id'] ?? $meta['boundlesspay_transfer_id'] ?? ''));
        $lockKey = $transferId !== '' ? $transferId : (string) ($pending['id'] ?? '');
        if ($lockKey === '' || !$this->tryClaimNotifyLock($lockKey)) {
            error_log('BOUNDLESSPAY WEBHOOK svc: duplicate notify lock for ' . $lockKey);

            return;
        }

        $ok = false;
        try {
            $model = SendraCentiivPayoutReceiptFactory::buildFromBoundlessTransfer($transfer, $meta, $pending);
            if (strtoupper((string) ($model['fiat_currency'] ?? '')) !== 'XOF'
                && strtoupper((string) ($transfer['destination_currency'] ?? '')) === 'XOF'
            ) {
                $model['fiat_currency'] = 'XOF';
                $model['fiat_symbol'] = SendraCentiivPayoutReceiptFactory::fiatCurrencySymbol('XOF');
            }

            $path = SendraPayoutReceiptImageService::renderToTempFile($model);
            if ($path === null || !is_readable($path)) {
                error_log('BOUNDLESSPAY WEBHOOK svc: receipt render failed for ' . $lockKey);

                return;
            }

            $wa = $this->whatsappFor($phone, $meta);
            $imgRes = $wa->sendImage($phone, $path, '✅ Sendra — MoMo payout receipt');
            @unlink($path);
            $ok = is_array($imgRes) && !empty($imgRes['success']);
            if ($imgRes === false) {
                error_log('BOUNDLESSPAY WEBHOOK svc: sendImage upload failed for ' . $phone);
            } elseif (is_array($imgRes) && empty($imgRes['success'])) {
                error_log('BOUNDLESSPAY WEBHOOK svc: sendImage API failed for ' . $phone . ' ' . json_encode($imgRes));
            }

            if ($ok) {
                $repo = new PendingTransactionRepository($this->db);
                $repo->mergeMeta((string) $pending['id'], [
                    'sell_receipt_sent' => true,
                    'boundlesspay_receipt_sent' => true,
                    'boundlesspay_receipt_sent_at' => gmdate('c'),
                ]);
            }
        } catch (\Throwable $e) {
            error_log('BOUNDLESSPAY WEBHOOK svc receipt: ' . $e->getMessage());
        } finally {
            if (!$ok) {
                $this->releaseNotifyLock($lockKey);
            }
        }
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $transfer
     */
    private function notifyFailure(string $phone, array $meta, array $transfer, string $type): void
    {
        if (!empty($meta['boundlesspay_failure_notified'])) {
            return;
        }
        $ref = (string) ($transfer['reference'] ?? $transfer['id'] ?? '');
        $reason = trim((string) ($transfer['failure_reason'] ?? ''));
        $amt = (string) ($transfer['destination_amount'] ?? '');
        $ccy = strtoupper((string) ($transfer['destination_currency'] ?? 'XOF'));
        $msg = "⚠️ *MoMo payout update*\n\n"
            . "Your XOF transfer reported: *" . ($transfer['status'] ?? $type) . "*.";
        if ($amt !== '') {
            $msg .= "\nAmount: *{$amt} {$ccy}*";
        }
        if ($ref !== '') {
            $msg .= "\nRef: `{$ref}`";
        }
        if ($reason !== '') {
            $msg .= "\nReason: {$reason}";
        }
        $msg .= "\n\nIf funds left your wallet, contact support@usesendra.com with this message.";

        try {
            $wa = $this->whatsappFor($phone, $meta);
            $wa->sendMessage($phone, $msg);
            $repo = new PendingTransactionRepository($this->db);
            $row = $this->lookupPending(
                (string) ($transfer['id'] ?? ''),
                (string) ($transfer['reference'] ?? '')
            );
            if (is_array($row)) {
                $repo->mergeMeta((string) $row['id'], [
                    'boundlesspay_failure_notified' => true,
                    'boundlesspay_failure_notified_at' => gmdate('c'),
                ]);
            }
        } catch (\Throwable $e) {
            error_log('BOUNDLESSPAY WEBHOOK svc failure notify: ' . $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lookupPending(string $transferId, string $reference): ?array
    {
        foreach (
            [
                ['boundlesspay_transfer_id', $transferId],
                ['boundlesspay_reference', $reference],
                ['boundlesspay_pending_id', $transferId],
            ] as [$field, $value]
        ) {
            $value = trim($value);
            if ($value === '') {
                continue;
            }
            $row = $this->findPendingByMetaField($field, $value);
            if ($row !== null) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findPendingById(string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        $stmt = $this->db->prepare("
            SELECT id, user_phone, tx_type, amount, currency, status, human_description, created_at
            FROM pending_transactions
            WHERE id = :id
            LIMIT 1
        ");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findPendingByIdPrefix(string $prefix): ?array
    {
        $prefix = trim($prefix);
        if ($prefix === '' || strlen($prefix) < 8) {
            return null;
        }
        $stmt = $this->db->prepare("
            SELECT id, user_phone, tx_type, amount, currency, status, human_description, created_at
            FROM pending_transactions
            WHERE id LIKE :p
              AND tx_type = 'offramp_boundlesspay_xof'
            ORDER BY created_at DESC
            LIMIT 1
        ");
        $stmt->execute(['p' => $prefix . '%']);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findPendingByMetaField(string $field, string $value): ?array
    {
        $stmt = $this->db->prepare("
            SELECT id, user_phone, tx_type, amount, currency, status, human_description, created_at
            FROM pending_transactions
            WHERE human_description LIKE :a
               OR human_description LIKE :b
            ORDER BY created_at DESC
            LIMIT 1
        ");
        $stmt->execute([
            'a' => '%"' . $field . '":"' . $value . '"%',
            'b' => '%"' . $field . '": "' . $value . '"%',
        ]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function whatsappFor(string $phone, array $meta): WhatsAppService
    {
        $bots = require dirname(__DIR__, 2) . '/config/Bots.php';
        $phoneId = WhatsAppBotResolver::resolvePhoneNumberIdForOutbound(
            $this->db,
            $phone,
            $meta,
            $this->aptosPhoneId
        );
        $token = $this->accessToken;
        if (isset($bots[$phoneId]['token']) && is_string($bots[$phoneId]['token']) && $bots[$phoneId]['token'] !== '') {
            $token = $bots[$phoneId]['token'];
        }

        return new WhatsAppService($token, $phoneId);
    }

    private function tryClaimNotifyLock(string $key): bool
    {
        $safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', $key) ?: 'unknown';
        $path = sys_get_temp_dir() . '/sendra_boundlesspay_terminal_' . $safe;
        $fh = @fopen($path, 'c+');
        if ($fh === false) {
            return true;
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);

            return false;
        }
        $existing = stream_get_contents($fh);
        if (is_string($existing) && trim($existing) === '1') {
            flock($fh, LOCK_UN);
            fclose($fh);

            return false;
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, '1');
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);

        return true;
    }

    private function releaseNotifyLock(string $key): void
    {
        $safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', $key) ?: 'unknown';
        $path = sys_get_temp_dir() . '/sendra_boundlesspay_terminal_' . $safe;
        @unlink($path);
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>|null
     */
    public static function unwrapTransfer(array $event): ?array
    {
        return self::unwrapObject($event);
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>|null
     */
    public static function unwrapObject(array $event): ?array
    {
        $data = $event['data'] ?? null;
        if (is_array($data) && isset($data['object']) && is_array($data['object'])) {
            return $data['object'];
        }
        if (is_array($data) && isset($data['id'])) {
            return $data;
        }
        if (isset($event['id']) && (
            isset($event['destination_currency'])
            || isset($event['account_number'])
            || isset($event['instructions'])
            || isset($event['amount'])
            || (($event['object'] ?? '') !== 'event')
        )) {
            return $event;
        }

        return is_array($data) ? $data : null;
    }
}
