<?php

declare(strict_types=1);

namespace App\Services;

use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\PayoutRailResolver;
use AptosV2\Support\WhatsAppBotResolver;

/**
 * Kora webhooks → reserved-account credits (gate convert) + payout debits (receipts).
 *
 * Currency-agnostic: convert/disburse uses pending kora_dest_currency / payout type.
 */
final class SendraKoraWebhookService
{
    public function __construct(
        private \PDO $db,
        private string $accessToken,
        private string $aptosPhoneId
    ) {
    }

    /**
     * @param array<string, mixed> $event
     */
    public function handle(array $event): void
    {
        $type = strtolower(trim((string) ($event['event'] ?? $event['type'] ?? '')));
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        if ($type === '' || $data === []) {
            error_log('KORA WEBHOOK svc: missing event/data');

            return;
        }

        if ($type === 'charge.success') {
            $this->handleChargeSuccess($data);

            return;
        }
        if ($type === 'charge.failed') {
            $this->handleChargeFailed($data);

            return;
        }
        if ($type === 'transfer.success') {
            $this->handleTransferSuccess($data);

            return;
        }
        if ($type === 'transfer.failed') {
            $this->handleTransferFailed($data);

            return;
        }
        if (str_starts_with($type, 'refund.')) {
            error_log('KORA WEBHOOK svc: refund event logged ref=' . (string) ($data['reference'] ?? ''));

            return;
        }

        error_log('KORA WEBHOOK svc: unhandled event=' . $type);
    }

    /**
     * NGN (or other) credit onto our funding VBA → convert+disburse when balance ready.
     *
     * @param array<string, mixed> $data
     */
    private function handleChargeSuccess(array $data): void
    {
        $ref = trim((string) ($data['reference'] ?? $data['payment_reference'] ?? ''));
        $amount = is_numeric($data['amount'] ?? null) ? (float) $data['amount'] : 0.0;
        $currency = strtoupper(trim((string) ($data['currency'] ?? 'NGN')));

        if (!$this->chargeTargetsOurFundingAccount($data)) {
            error_log('KORA WEBHOOK svc: charge.success ignored (not funding account) ref=' . $ref);

            return;
        }

        if ($ref !== '' && $this->findPendingByMetaField('kora_credit_reference', $ref) !== null) {
            error_log('KORA WEBHOOK svc: charge.success already processed ref=' . $ref);

            return;
        }

        $pending = $this->findAwaitingCreditPending($amount, $currency);
        if ($pending === null) {
            error_log(
                'KORA WEBHOOK svc: charge.success no awaiting pending amount='
                . $amount . ' ' . $currency . ' ref=' . $ref
            );

            return;
        }

        $pendingId = (string) ($pending['id'] ?? '');
        $repo = new PendingTransactionRepository($this->db);
        $meta = $this->decodeMeta($pending);
        if (is_array($meta['sell_ctx'] ?? null)) {
            $meta = array_merge($meta['sell_ctx'], $meta);
        }

        if (!$this->claimConvert($pendingId)) {
            error_log('KORA WEBHOOK svc: convert claim lost pending=' . $pendingId);

            return;
        }

        $avail = SendraKoraApiClient::availableBalance('NGN');
        $creditAmt = $amount >= 100.0 ? $amount : null;
        $sizePatch = SendraKoraRampService::sizeConvertMetaForAvailableBalance($meta, $avail, $creditAmt);
        $meta = array_merge($meta, $sizePatch);
        $needNgn = round((float) ($meta['kora_ngn_amount'] ?? 0), 2);

        $repo->mergeMeta($pendingId, array_merge($sizePatch, [
            'kora_credit_reference' => $ref,
            'kora_credit_amount' => $amount,
            'kora_credit_currency' => $currency,
            'kora_credit_at' => gmdate('c'),
            'awaiting_kora_credit' => false,
        ]));

        if ($needNgn >= 1 && $avail + 0.5 < $needNgn) {
            error_log(
                'KORA WEBHOOK svc: NGN balance ' . $avail . ' < need ' . $needNgn
                . ' pending=' . $pendingId . ' — leave for cron'
            );
            $repo->mergeMeta($pendingId, [
                'awaiting_kora_credit' => true,
                'kora_convert_deferred' => 'insufficient_balance',
                'kora_convert_deferred_at' => gmdate('c'),
                'kora_disburse_started' => false,
            ]);

            return;
        }

        $result = SendraKoraRampService::convertAndDisburseFromMeta($meta);
        if (empty($result['success'])) {
            $err = (string) ($result['error'] ?? 'Kora convert/disburse failed');
            error_log('KORA WEBHOOK svc: convert failed pending=' . $pendingId . ' err=' . $err);
            $repo->mergeMeta($pendingId, [
                'kora_disburse_error' => $err,
                'kora_disburse_failed_at' => gmdate('c'),
                'kora_disburse_started' => false,
                'awaiting_kora_credit' => true,
            ]);

            return;
        }

        $xferRef = (string) ($result['transfer_reference'] ?? '');
        $destAmt = (float) ($result['dest_amount'] ?? 0);
        $repo->mergeMeta($pendingId, [
            'kora_disburse_reference' => $xferRef,
            'kora_disburse_dest_amount' => $destAmt,
            'kora_disburse_status' => 'submitted',
            'kora_disburse_submitted_at' => gmdate('c'),
            'status_hint' => 'kora_submitted',
            'awaiting_kora_credit' => false,
            'kora_disburse_error' => null,
        ]);
        error_log('KORA WEBHOOK svc: convert+disburse submitted pending=' . $pendingId . ' ref=' . $xferRef);
        // Receipt on transfer.success only.
    }

    /**
     * @param array<string, mixed> $data
     */
    private function handleChargeFailed(array $data): void
    {
        $ref = trim((string) ($data['reference'] ?? $data['payment_reference'] ?? ''));
        $amount = is_numeric($data['amount'] ?? null) ? (float) $data['amount'] : 0.0;
        error_log('KORA WEBHOOK svc: charge.failed ref=' . $ref . ' amount=' . $amount);
        if (!$this->chargeTargetsOurFundingAccount($data)) {
            return;
        }
        $pending = $this->findAwaitingCreditPending($amount, strtoupper((string) ($data['currency'] ?? 'NGN')));
        if ($pending === null) {
            return;
        }
        $repo = new PendingTransactionRepository($this->db);
        $repo->mergeMeta((string) $pending['id'], [
            'kora_credit_failed_reference' => $ref,
            'kora_credit_failed_at' => gmdate('c'),
            'kora_funding_error' => 'Kora charge.failed',
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function handleTransferSuccess(array $data): void
    {
        $ref = trim((string) ($data['reference'] ?? ''));
        if ($ref === '') {
            return;
        }
        $pending = $this->findPendingByMetaField('kora_disburse_reference', $ref);
        if ($pending === null) {
            error_log('KORA WEBHOOK svc: transfer.success no pending for ref=' . $ref);

            return;
        }
        $pendingId = (string) ($pending['id'] ?? '');
        $meta = $this->decodeMeta($pending);
        if (!empty($meta['kora_receipt_sent']) || !empty($meta['sell_receipt_sent'])) {
            $repo = new PendingTransactionRepository($this->db);
            $repo->mergeMeta($pendingId, [
                'kora_disburse_status' => 'success',
                'kora_disburse_completed_at' => gmdate('c'),
            ]);

            return;
        }
        if (is_array($meta['sell_ctx'] ?? null)) {
            $meta = array_merge($meta['sell_ctx'], $meta);
        }
        $repo = new PendingTransactionRepository($this->db);
        $repo->mergeMeta($pendingId, [
            'kora_disburse_status' => 'success',
            'kora_disburse_completed_at' => gmdate('c'),
            'centiiv_offramp_poll_done' => gmdate('c'),
            'centiiv_offramp_poll_done_reason' => 'kora_transfer_success',
        ]);

        $phone = trim((string) ($pending['user_phone'] ?? $meta['user_phone'] ?? ''));
        if ($phone === '') {
            return;
        }
        $koraResult = [
            'transfer_reference' => $ref,
            'dest_amount' => (float) ($meta['kora_disburse_dest_amount'] ?? $meta['kora_dest_amount'] ?? 0),
            'ngn_amount' => (float) ($meta['kora_ngn_amount'] ?? 0),
        ];
        $this->sendReceipt($phone, $koraResult, $meta, $pending, $pendingId, $repo);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function handleTransferFailed(array $data): void
    {
        $ref = trim((string) ($data['reference'] ?? ''));
        if ($ref === '') {
            return;
        }
        $pending = $this->findPendingByMetaField('kora_disburse_reference', $ref);
        if ($pending === null) {
            error_log('KORA WEBHOOK svc: transfer.failed no pending for ref=' . $ref);

            return;
        }
        $pendingId = (string) ($pending['id'] ?? '');
        $meta = $this->decodeMeta($pending);
        if (!empty($meta['kora_transfer_failed_notified'])) {
            return;
        }
        $repo = new PendingTransactionRepository($this->db);
        $repo->mergeMeta($pendingId, [
            'kora_disburse_status' => 'failed',
            'kora_disburse_failed_at' => gmdate('c'),
            'kora_transfer_failed_notified' => true,
        ]);
        $phone = trim((string) ($pending['user_phone'] ?? $meta['user_phone'] ?? ''));
        if ($phone === '') {
            return;
        }
        $wa = $this->whatsappFor($phone, $meta);
        $wa->sendMessage(
            $phone,
            "❌ MoMo/bank payout failed after submission.\n\n"
            . "Ref: `{$ref}`\n"
            . "Support: support@usesendra.com"
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function chargeTargetsOurFundingAccount(array $data): bool
    {
        $expected = '';
        try {
            $expected = preg_replace('/\D/', '', SendraKoraRampService::koraReservedFundingAccount()['account_number']) ?? '';
        } catch (\Throwable $e) {
            error_log('KORA WEBHOOK svc: funding account env missing: ' . $e->getMessage());

            return false;
        }
        if ($expected === '') {
            return false;
        }

        $vba = [];
        $details = is_array($data['virtual_bank_account_details'] ?? null)
            ? $data['virtual_bank_account_details']
            : [];
        if (is_array($details['virtual_bank_account'] ?? null)) {
            $vba = $details['virtual_bank_account'];
        } elseif (is_array($data['virtual_bank_account'] ?? null)) {
            $vba = $data['virtual_bank_account'];
        }
        $acct = preg_replace('/\D/', '', (string) ($vba['account_number'] ?? '')) ?? '';
        if ($acct !== '') {
            return hash_equals($expected, $acct);
        }

        // Some reserved-account credits omit VBA details — still accept NGN credits
        // when we have an awaiting funded pending (matched later by amount).
        $ccy = strtoupper(trim((string) ($data['currency'] ?? 'NGN')));

        return $ccy === 'NGN';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findAwaitingCreditPending(float $creditAmount, string $currency): ?array
    {
        unset($currency);
        $stmt = $this->db->query("
            SELECT id, user_phone, tx_type, amount, currency, status, human_description, created_at
            FROM pending_transactions
            WHERE status IN ('confirmed', 'pending')
              AND (
                human_description LIKE '%\"payout_rail\":\"kora\"%'
                OR human_description LIKE '%\"payout_rail\": \"kora\"%'
                OR human_description LIKE '%\"payout_rail\":\"korapay\"%'
                OR human_description LIKE '%\"funding_rail\":\"kora_wallet\"%'
              )
              AND human_description LIKE '%kora_funding_tracking_id%'
              AND human_description NOT LIKE '%\"kora_disburse_reference\":\"%'
              AND human_description NOT LIKE '%\"kora_disburse_reference\": \"%'
            ORDER BY created_at DESC
            LIMIT 25
        ");
        $rows = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        $best = null;
        $bestDelta = PHP_FLOAT_MAX;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $meta = $this->decodeMeta($row);
            if (is_array($meta['sell_ctx'] ?? null)) {
                $flat = array_merge($meta['sell_ctx'], $meta);
            } else {
                $flat = $meta;
            }
            if (!PayoutRailResolver::isKoraRail($flat) && !PayoutRailResolver::isKoraRail($meta)) {
                continue;
            }
            if (!empty($flat['kora_disburse_reference'])) {
                continue;
            }
            $tracking = trim((string) ($flat['kora_funding_tracking_id'] ?? ''));
            if ($tracking === '') {
                continue;
            }
            $fundAmt = (float) ($flat['kora_funding_amount_ngn'] ?? $flat['kora_transfer_ngn'] ?? 0);
            if ($fundAmt < 100) {
                continue;
            }
            // Prefer awaiting flag; allow amount match within 2% or ₦50.
            $awaiting = !empty($flat['awaiting_kora_credit']);
            $delta = $creditAmount > 0 ? abs($creditAmount - $fundAmt) : 0.0;
            $tol = max(50.0, $fundAmt * 0.02);
            if ($creditAmount >= 100 && $delta > $tol && !$awaiting) {
                continue;
            }
            $score = $awaiting ? ($delta - 100000.0) : $delta;
            if ($score < $bestDelta) {
                $bestDelta = $score;
                $best = $row;
            }
        }

        return $best;
    }

    private function claimConvert(string $pendingId): bool
    {
        if ($pendingId === '') {
            return false;
        }
        $stmt = $this->db->prepare(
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
        $stmt->execute([gmdate('c'), $pendingId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $koraResult
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $pending
     */
    private function sendReceipt(
        string $phone,
        array $koraResult,
        array $meta,
        array $pending,
        string $pendingId,
        PendingTransactionRepository $repo
    ): void {
        if ($phone === '' || !empty($meta['kora_receipt_sent']) || !empty($meta['sell_receipt_sent'])) {
            return;
        }
        try {
            $wa = $this->whatsappFor($phone, $meta);
            $model = SendraCentiivPayoutReceiptFactory::buildFromKoraDisburse($koraResult, $meta, $pending);
            $path = SendraPayoutReceiptImageService::renderToTempFile($model);
            if ($path === null || !is_readable($path)) {
                error_log('KORA WEBHOOK svc: receipt render failed pending=' . $pendingId);

                return;
            }
            $imgRes = $wa->sendImage($phone, $path, '✅ Sendra — payout receipt');
            @unlink($path);
            if (is_array($imgRes) && !empty($imgRes['success'])) {
                $repo->mergeMeta($pendingId, [
                    'kora_receipt_sent' => true,
                    'sell_receipt_sent' => true,
                    'kora_receipt_sent_at' => gmdate('c'),
                ]);
            }
        } catch (\Throwable $e) {
            error_log('KORA WEBHOOK svc: receipt ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeMeta(array $row): array
    {
        $decoded = json_decode((string) ($row['human_description'] ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findPendingByMetaField(string $field, string $value): ?array
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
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
}
