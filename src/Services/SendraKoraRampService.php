<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Kora MoMo payout helpers: NGN↔dest quotes, convert, disburse.
 */
final class SendraKoraRampService
{
    public static function isConfigured(): bool
    {
        return SendraKoraApiClient::isConfigured();
    }

    /**
     * Quote NGN → destination currency.
     *
     * @return array{success: bool, ngn_amount?: float, dest_amount?: float, rate?: float, rate_reference?: string, rate_description?: string, error?: string}
     */
    public static function quoteNgnToDest(string $destCurrency, float $ngnAmount, ?string $reference = null): array
    {
        $destCurrency = strtoupper($destCurrency);
        $ngnAmount = round(max(0.0, $ngnAmount), 2);
        if ($ngnAmount < 1) {
            return ['success' => false, 'error' => 'NGN amount too small'];
        }

        $res = SendraKoraApiClient::conversionRates('NGN', $destCurrency, $ngnAmount, $reference);
        if (empty($res['success'])) {
            return ['success' => false, 'error' => (string) ($res['error'] ?? 'Kora rate failed'), 'raw' => $res];
        }
        $data = $res['data']['data'] ?? [];

        return [
            'success' => true,
            'ngn_amount' => (float) ($data['from_amount'] ?? $ngnAmount),
            'dest_amount' => (float) ($data['to_amount'] ?? 0),
            'rate' => (float) ($data['rate'] ?? 0),
            'rate_reference' => (string) ($data['reference'] ?? ''),
            'rate_description' => (string) ($data['rate_description'] ?? ''),
            'raw' => $data,
        ];
    }

    /**
     * Reverse-size NGN required to deliver ≈ target destination amount.
     *
     * @return array{success: bool, ngn_amount?: float, dest_amount?: float, rate?: float, rate_reference?: string, error?: string}
     */
    public static function estimateNgnForDestPayout(string $destCurrency, float $targetDest): array
    {
        $destCurrency = strtoupper($destCurrency);
        $targetDest = max(0.0, $targetDest);
        if ($targetDest < 0.5) {
            return ['success' => false, 'error' => 'Amount too small'];
        }

        $probeNgn = max(5000.0, $targetDest * 50.0);
        $probe = self::quoteNgnToDest($destCurrency, $probeNgn);
        if (empty($probe['success'])) {
            return $probe;
        }

        $got = (float) ($probe['dest_amount'] ?? 0);
        $ngn = (float) ($probe['ngn_amount'] ?? $probeNgn);
        if ($got <= 0 || $ngn <= 0) {
            return ['success' => false, 'error' => 'Could not derive Kora rate'];
        }

        $destPerNgn = $got / $ngn;
        $estimate = ($targetDest / max($destPerNgn, 1e-12)) * 1.01;

        $best = null;
        for ($i = 0; $i < 4; $i++) {
            $q = self::quoteNgnToDest($destCurrency, round($estimate, 2));
            if (empty($q['success'])) {
                return $q;
            }
            $best = $q;
            $gotDest = (float) ($q['dest_amount'] ?? 0);
            if ($gotDest + 0.01 >= $targetDest) {
                if ($gotDest > $targetDest * 1.08 && $i < 3) {
                    $estimate *= ($targetDest / max($gotDest, 1e-9));
                    continue;
                }
                break;
            }
            $estimate *= ($targetDest / max($gotDest, 1e-9)) * 1.005;
        }

        if ($best === null) {
            return ['success' => false, 'error' => 'Could not size NGN for destination'];
        }

        return [
            'success' => true,
            'ngn_amount' => (float) ($best['ngn_amount'] ?? $estimate),
            'dest_amount' => (float) ($best['dest_amount'] ?? 0),
            'rate' => (float) ($best['rate'] ?? 0),
            'rate_reference' => (string) ($best['rate_reference'] ?? ''),
            'rate_description' => (string) ($best['rate_description'] ?? ''),
            'raw' => $best['raw'] ?? $best,
        ];
    }

    /**
     * Execute NGN → dest conversion using a prior rate reference.
     *
     * @return array{success: bool, data?: array<string, mixed>, error?: string}
     */
    public static function convertNgnToDest(
        string $rateReference,
        float $ngnAmount,
        string $destCurrency,
        string $customerName,
        string $customerEmail,
        string $narration = 'Sendra MoMo payout'
    ): array {
        $res = SendraKoraApiClient::request('POST', '/conversions', [
            'rate_reference' => $rateReference,
            'amount' => round($ngnAmount, 2),
            'from_currency' => 'NGN',
            'to_currency' => strtoupper($destCurrency),
            'customer_name' => $customerName !== '' ? $customerName : 'UseSendra',
            'customer_email' => $customerEmail !== '' ? $customerEmail : 'ops@usesendra.com',
            'narration' => $narration,
        ], 'secret');

        if (empty($res['success'])) {
            return ['success' => false, 'error' => (string) ($res['error'] ?? 'conversion failed'), 'raw' => $res];
        }

        return ['success' => true, 'data' => $res['data']['data'] ?? ($res['data'] ?? [])];
    }

    /**
     * Disburse to a bank account in destination currency (e.g. ZAR).
     *
     * @return array{success: bool, data?: array<string, mixed>, reference?: string, error?: string}
     */
    public static function disburseBankAccount(
        string $destCurrency,
        float $amount,
        string $bankCode,
        string $accountNumber,
        string $accountName,
        string $customerName,
        string $customerEmail,
        ?string $reference = null,
        string $narration = 'Sendra bank payout',
        ?array $remittanceData = null
    ): array {
        $reference = $reference ?? ('SENDRA-KORA-ZA-' . bin2hex(random_bytes(6)));
        $accountNumber = preg_replace('/\D/', '', $accountNumber) ?? '';
        $accountName = trim($accountName);
        $customerName = trim($customerName) !== '' ? trim($customerName) : ($accountName !== '' ? $accountName : 'Bank User');
        $payload = [
            'reference' => $reference,
            'destination' => [
                'type' => 'bank_account',
                'amount' => round($amount, 2),
                'currency' => strtoupper($destCurrency),
                'narration' => $narration,
                'bank_account' => [
                    'bank' => $bankCode,
                    'account' => $accountNumber,
                    'account_name' => $accountName !== '' ? $accountName : $customerName,
                ],
                'customer' => [
                    'name' => $customerName,
                    'email' => $customerEmail !== '' ? $customerEmail : 'ops@usesendra.com',
                ],
            ],
        ];
        if (is_array($remittanceData) && $remittanceData !== []) {
            $payload['remittance_data'] = $remittanceData;
        } else {
            $payload['remittance_data'] = [
                'sender_name' => 'UseSendra LTD',
                'sender_country_iso' => 'NG',
                'remittance_purpose' => 'Family Support',
                'sender_service_provider_name' => 'Sendra',
            ];
        }

        $res = SendraKoraApiClient::disburse($payload);
        if (empty($res['success'])) {
            return [
                'success' => false,
                'error' => (string) ($res['error'] ?? 'disburse failed'),
                'reference' => $reference,
                'raw' => $res,
            ];
        }

        $data = $res['data']['data'] ?? ($res['data'] ?? []);

        return [
            'success' => true,
            'reference' => (string) ($data['reference'] ?? $reference),
            'data' => is_array($data) ? $data : [],
        ];
    }

    /**
     * Disburse mobile money in destination currency.
     *
     * @return array{success: bool, data?: array<string, mixed>, reference?: string, error?: string}
     */
    public static function disburseMobileMoney(
        string $destCurrency,
        float $amount,
        string $operatorSlug,
        string $mobileNumber,
        string $customerName,
        string $customerEmail,
        ?string $reference = null,
        string $narration = 'Sendra MoMo'
    ): array {
        $reference = $reference ?? ('SENDRA-KORA-' . bin2hex(random_bytes(6)));
        $mobileNumber = preg_replace('/\D/', '', $mobileNumber) ?? '';
        $payload = [
            'reference' => $reference,
            'destination' => [
                'type' => 'mobile_money',
                'amount' => round($amount, 2),
                'currency' => strtoupper($destCurrency),
                'narration' => $narration,
                'mobile_money' => [
                    'operator' => $operatorSlug,
                    'mobile_number' => $mobileNumber,
                ],
                'customer' => [
                    'name' => $customerName !== '' ? $customerName : 'MoMo User',
                    'email' => $customerEmail !== '' ? $customerEmail : 'ops@usesendra.com',
                ],
            ],
        ];

        $res = SendraKoraApiClient::disburse($payload);
        if (empty($res['success'])) {
            return [
                'success' => false,
                'error' => (string) ($res['error'] ?? 'disburse failed'),
                'reference' => $reference,
                'raw' => $res,
            ];
        }

        $data = $res['data']['data'] ?? ($res['data'] ?? []);

        return [
            'success' => true,
            'reference' => (string) ($data['reference'] ?? $reference),
            'data' => is_array($data) ? $data : [],
        ];
    }

    /**
     * After NGN is available on Kora: fresh rate → convert → MoMo or bank disburse.
     *
     * @param array<string, mixed> $ctx pending sell meta
     * @return array{success: bool, transfer_reference?: string, dest_amount?: float, error?: string}
     */
    public static function convertAndDisburseFromMeta(array $ctx): array
    {
        $destCcy = strtoupper((string) ($ctx['kora_dest_currency'] ?? $ctx['fiat'] ?? ''));
        $ngn = (float) ($ctx['kora_ngn_amount'] ?? $ctx['sendra_requested_ngn'] ?? 0);
        $targetDest = (float) ($ctx['kora_dest_amount'] ?? $ctx['target_receive_ngn'] ?? 0);
        $acct = preg_replace('/\D/', '', (string) ($ctx['account_number'] ?? $ctx['preset_account'] ?? '')) ?? '';
        $name = trim((string) ($ctx['account_name'] ?? 'Payout User'));
        $email = trim((string) ($ctx['customer_email'] ?? 'ops@usesendra.com'));

        $payoutType = strtolower(trim((string) ($ctx['kora_payout_type'] ?? '')));
        if ($payoutType === '') {
            $payoutType = !empty($ctx['kora_bank_code']) ? 'bank_account' : 'mobile_money';
        }
        $isBank = $payoutType === 'bank_account' || $payoutType === 'bank';

        $slug = (string) ($ctx['kora_operator_slug'] ?? '');
        $bankCode = trim((string) ($ctx['kora_bank_code'] ?? $ctx['bank_code'] ?? ''));

        if ($destCcy === '' || $ngn < 1 || $acct === '') {
            return ['success' => false, 'error' => 'missing Kora payout fields'];
        }
        if ($isBank && $bankCode === '') {
            return ['success' => false, 'error' => 'missing Kora bank code'];
        }
        if (!$isBank && $slug === '') {
            return ['success' => false, 'error' => 'missing Kora MoMo operator'];
        }

        $quote = self::quoteNgnToDest($destCcy, $ngn);
        if (empty($quote['success'])) {
            return ['success' => false, 'error' => (string) ($quote['error'] ?? 'rate failed')];
        }
        $rateRef = (string) ($quote['rate_reference'] ?? '');
        $destAmount = (float) ($quote['dest_amount'] ?? 0);
        if ($rateRef === '' || $destAmount <= 0) {
            return ['success' => false, 'error' => 'invalid Kora quote'];
        }
        if ($targetDest > 0 && $destAmount + 0.5 < $targetDest * 0.95) {
            // Top-up quote size slightly if undershoot.
            $resized = self::estimateNgnForDestPayout($destCcy, $targetDest);
            if (!empty($resized['success'])) {
                $ngn = (float) ($resized['ngn_amount'] ?? $ngn);
                $quote = self::quoteNgnToDest($destCcy, $ngn);
                $rateRef = (string) ($quote['rate_reference'] ?? $rateRef);
                $destAmount = (float) ($quote['dest_amount'] ?? $destAmount);
            }
        }

        $narrationPrefix = $isBank ? 'Sendra bank ' : 'Sendra MoMo ';
        $conv = self::convertNgnToDest($rateRef, $ngn, $destCcy, $name, $email, $narrationPrefix . $destCcy);
        if (empty($conv['success'])) {
            return ['success' => false, 'error' => 'convert: ' . (string) ($conv['error'] ?? 'failed'), 'raw' => $conv];
        }

        $disbAmount = (float) (($conv['data']['converted_amount'] ?? null) ?: $destAmount);
        if ($isBank) {
            $disb = self::disburseBankAccount(
                $destCcy,
                $disbAmount,
                $bankCode,
                $acct,
                $name,
                $name,
                $email,
                'SENDRA-ZA-' . substr(bin2hex(random_bytes(8)), 0, 12),
                'Sendra ZAR payout'
            );
        } else {
            $disb = self::disburseMobileMoney(
                $destCcy,
                $disbAmount,
                $slug,
                $acct,
                $name,
                $email,
                'SENDRA-KORA-' . substr(bin2hex(random_bytes(8)), 0, 12),
                'Sendra MoMo'
            );
        }
        if (empty($disb['success'])) {
            return ['success' => false, 'error' => 'disburse: ' . (string) ($disb['error'] ?? 'failed'), 'raw' => $disb];
        }

        return [
            'success' => true,
            'transfer_reference' => (string) ($disb['reference'] ?? ''),
            'dest_amount' => $disbAmount,
            'ngn_amount' => $ngn,
            'payout_type' => $isBank ? 'bank_account' : 'mobile_money',
            'conversion' => $conv['data'] ?? [],
            'disburse' => $disb['data'] ?? [],
        ];
    }

    public static function verifyWebhookSignature(string $header, string $rawBody): bool
    {
        $secret = SendraKoraApiClient::secretKey();
        if ($secret === '' || $header === '') {
            return false;
        }
        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || !isset($payload['data'])) {
            return false;
        }
        // Kora signs ONLY the data object; preserve float precision like their PHP sample.
        $prev = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        $dataJson = json_encode($payload['data'], JSON_UNESCAPED_SLASHES);
        if ($prev !== false) {
            ini_set('serialize_precision', (string) $prev);
        }
        if (!is_string($dataJson)) {
            return false;
        }
        $expected = hash_hmac('sha256', $dataJson, $secret);

        return hash_equals($expected, $header);
    }

    /** MoMo payout fee cushion (bps of dest amount). Observed ~1.16% on GH. */
    public static function momoFeeBps(): int
    {
        $raw = trim((string) ($_ENV['SENDRA_KORA_MOMO_FEE_BPS'] ?? getenv('SENDRA_KORA_MOMO_FEE_BPS') ?: '116'));

        return max(0, min(500, is_numeric($raw) ? (int) $raw : 116));
    }

    /** Bank payout fee cushion (bps of dest amount). Default 0 — bank rails are sized tighter than MoMo. */
    public static function bankFeeBps(): int
    {
        $raw = trim((string) ($_ENV['SENDRA_KORA_BANK_FEE_BPS'] ?? getenv('SENDRA_KORA_BANK_FEE_BPS') ?: '0'));

        return max(0, min(500, is_numeric($raw) ? (int) $raw : 0));
    }

    /** Kora NGN deposit / reserved-VA fee (bps). */
    public static function depositFeeBps(): int
    {
        $raw = trim((string) ($_ENV['SENDRA_KORA_DEPOSIT_FEE_BPS'] ?? getenv('SENDRA_KORA_DEPOSIT_FEE_BPS') ?: '191'));

        return max(0, min(1000, is_numeric($raw) ? (int) $raw : 191));
    }

    /** Sendra platform markup (bps) on Kora MoMo NGN funding. */
    public static function sendraFeeBps(): int
    {
        $raw = trim((string) (
            $_ENV['SENDRA_KORA_PLATFORM_FEE_BPS']
            ?? getenv('SENDRA_KORA_PLATFORM_FEE_BPS')
            ?: ($_ENV['SENDRA_PLATFORM_FEE_BPS'] ?? getenv('SENDRA_PLATFORM_FEE_BPS') ?: '200')
        ));

        return max(0, min(1000, is_numeric($raw) ? (int) $raw : 200));
    }

    /**
     * Size user NGN pay-in for an exact destination MoMo amount.
     * Stack: MoMo cushion → Kora FX → deposit 1.91% → Centiiv flat disburse → Sendra 2%.
     *
     * @return array{
     *   success: bool,
     *   target_dest?: float,
     *   dest_gross?: float,
     *   ngn_on_kora?: float,
     *   transfer_to_kora_ngn?: float,
     *   centiiv_disburse_fee_ngn?: float,
     *   deposit_fee_ngn?: float,
     *   sendra_fee_ngn?: float,
     *   user_pay_ngn?: float,
     *   rate?: float,
     *   rate_reference?: string,
     *   dest_currency?: string,
     *   error?: string
     * }
     */
    /**
     * @param 'mobile_money'|'bank_account' $payoutType
     */
    public static function buildUserPayQuote(
        string $destCurrency,
        float $targetDest,
        string $payoutType = 'mobile_money'
    ): array {
        $destCurrency = strtoupper($destCurrency);
        $payoutType = strtolower(trim($payoutType)) === 'bank_account' ? 'bank_account' : 'mobile_money';
        $targetDest = max(0.0, $targetDest);
        if ($targetDest < 0.5) {
            return ['success' => false, 'error' => 'Amount too small'];
        }

        $momoBps = $payoutType === 'bank_account' ? self::bankFeeBps() : self::momoFeeBps();
        $depositBps = self::depositFeeBps();
        $sendraBps = self::sendraFeeBps();

        $destGross = round($targetDest * (10000 + $momoBps) / 10000, 2);
        $sized = self::estimateNgnForDestPayout($destCurrency, $destGross);
        if (empty($sized['success'])) {
            return $sized;
        }

        $ngnOnKora = round((float) ($sized['ngn_amount'] ?? 0), 2);
        if ($ngnOnKora < 100) {
            return ['success' => false, 'error' => 'NGN amount too small'];
        }

        $denDeposit = max(1, 10000 - $depositBps);
        $transferToKora = round($ngnOnKora * 10000 / $denDeposit, 2);
        $depositFeeNgn = round($transferToKora - $ngnOnKora, 2);
        $centiivFee = SendraCentiivRampService::intermediaryBankDisburseFeeNgn($transferToKora);
        $preSendra = $transferToKora + $centiivFee;
        $userPay = round($preSendra * (10000 + $sendraBps) / 10000, 2);
        $sendraFeeNgn = round($userPay - $preSendra, 2);

        return [
            'success' => true,
            'target_dest' => $targetDest,
            'dest_gross' => $destGross,
            'dest_currency' => $destCurrency,
            'ngn_on_kora' => $ngnOnKora,
            'transfer_to_kora_ngn' => $transferToKora,
            'centiiv_disburse_fee_ngn' => $centiivFee,
            'deposit_fee_ngn' => $depositFeeNgn,
            'sendra_fee_ngn' => $sendraFeeNgn,
            'user_pay_ngn' => $userPay,
            'rate' => (float) ($sized['rate'] ?? 0),
            'rate_reference' => (string) ($sized['rate_reference'] ?? ''),
            'payout_type' => $payoutType,
            'momo_fee_bps' => $momoBps,
            'deposit_fee_bps' => $depositBps,
            'sendra_fee_bps' => $sendraBps,
            // Centiiv NGN VA collection: API quotes fees=0; any cost is FX spread on NGN→USDC.
            'centiiv_collection_fee_ngn' => 0.0,
        ];
    }

    /**
     * @return array{account_number: string, bank_code: string, account_name: string, bank_name: string}
     */
    public static function koraReservedFundingAccount(): array
    {
        $acct = trim((string) ($_ENV['SENDRA_KORA_FUNDING_ACCOUNT'] ?? getenv('SENDRA_KORA_FUNDING_ACCOUNT') ?: '1065164118'));
        $code = trim((string) ($_ENV['SENDRA_KORA_FUNDING_BANK_CODE'] ?? getenv('SENDRA_KORA_FUNDING_BANK_CODE') ?: '090405'));
        $name = trim((string) ($_ENV['SENDRA_KORA_FUNDING_ACCOUNT_NAME'] ?? getenv('SENDRA_KORA_FUNDING_ACCOUNT_NAME') ?: 'USE-RSRVD'));
        $bank = trim((string) ($_ENV['SENDRA_KORA_FUNDING_BANK_NAME'] ?? getenv('SENDRA_KORA_FUNDING_BANK_NAME') ?: 'Moniepoint MFB'));

        return [
            'account_number' => $acct,
            'bank_code' => SendraCentiivRampService::normalizeCentiivBankCode($code),
            'account_name' => $name !== '' ? $name : 'USE-RSRVD',
            'bank_name' => $bank !== '' ? $bank : 'Moniepoint MFB',
        ];
    }

    /**
     * Sendra Centiiv NGN pool → Kora reserved Moniepoint account.
     *
     * @return array{success: bool, tracking_id?: string, error?: string, raw?: mixed}
     */
    public static function fundKoraReservedFromCentiiv(float $ngnAmount, string $trackingId, string $narration = 'Sendra Kora float'): array
    {
        $ngnAmount = round(max(0.0, $ngnAmount), 2);
        if ($ngnAmount < 100) {
            return ['success' => false, 'error' => 'Kora funding amount too small'];
        }
        $trackingId = trim($trackingId);
        if ($trackingId === '') {
            $trackingId = sprintf(
                '%08x-%04x-%04x-%04x-%012x',
                random_int(0, 0xffffffff),
                random_int(0, 0xffff),
                random_int(0, 0x0fff) | 0x4000,
                random_int(0, 0x3fff) | 0x8000,
                random_int(0, 0xffffffffffff)
            );
        }

        $dest = self::koraReservedFundingAccount();
        $agg = new SendraCentiivRampService();
        $res = $agg->disburseNgnToBank(
            $dest['account_number'],
            $dest['bank_code'],
            $ngnAmount,
            $trackingId,
            $narration
        );
        if (empty($res['success'])) {
            return [
                'success' => false,
                'tracking_id' => $trackingId,
                'error' => (string) ($res['error'] ?? 'Centiiv→Kora disburse failed'),
                'raw' => $res,
            ];
        }

        return [
            'success' => true,
            'tracking_id' => $trackingId,
            'amount_ngn' => $ngnAmount,
            'account_number' => $dest['account_number'],
            'raw' => $res['data'] ?? $res,
        ];
    }

    /**
     * Open Centiiv NGN virtual account (onramp to Sendra treasury USDC) for Kora MoMo funding.
     * Centiiv has no NGN→NGN rail; VA is NGN→USDC with fees=0 on quote (spread in rate).
     * After payment, webhook forwards NGN from Sendra Centiiv pool → Kora reserved account.
     *
     * @param array<string, mixed> $meta
     * @return array{success: bool, centiiv_order_id?: ?string, bank?: ?array<string, mixed>, meta?: array<string, mixed>, error?: string}
     */
    public static function createCentiivVaFundingOrder(string $waPhone, float $payNgn, array $meta = []): array
    {
        $payNgn = round(max(0.0, $payNgn), 2);
        if ($payNgn < 100) {
            return ['success' => false, 'error' => 'Pay amount too small'];
        }

        $treasury = trim((string) (
            $_ENV['SENDRA_CENTIIV_STELLAR_USDC_DEPOSIT']
            ?? getenv('SENDRA_CENTIIV_STELLAR_USDC_DEPOSIT')
            ?: ''
        ));
        if ($treasury === '') {
            return ['success' => false, 'error' => 'Sendra treasury USDC deposit address not configured'];
        }

        $waPhone = preg_replace('/\D+/', '', $waPhone) ?? '';
        $body = [
            'fromAsset' => 'NGN',
            'toAsset' => 'USDC',
            'amount' => $payNgn,
            'network' => 'STELLAR',
            'destinationAddress' => $treasury,
            'description' => 'Sendra WhatsApp Kora MoMo funding ' . $waPhone,
            'sender' => [
                'externalId' => SendraCentiivRampService::beneficiaryExternalIdFromWaPhone($waPhone),
                'fullName' => trim((string) ($meta['account_name'] ?? '')) !== ''
                    ? (string) $meta['account_name']
                    : ('Sendra ' . $waPhone),
            ],
            'metadata' => array_merge([
                'source' => 'sendra_whatsapp',
                'user_phone' => $waPhone,
                'sendra_ramp_kind' => 'kora_funding',
                'payout_rail' => 'kora',
                'funding_rail' => 'centiiv_va',
                'pay_ngn' => $payNgn,
            ], $meta),
        ];

        $agg = new SendraCentiivRampService();
        $created = $agg->createOnrampRequest($body);
        if (empty($created['success'])) {
            return [
                'success' => false,
                'error' => (string) ($created['error'] ?? 'Centiiv VA create failed'),
                'raw' => $created,
            ];
        }

        $data = is_array($created['data'] ?? null) ? $created['data'] : [];
        $orderId = SendraCentiivRampService::extractOrderId($data);
        $bank = SendraCentiivRampService::extractVirtualBankAccount($data);
        if ($bank === null && $orderId !== null && $orderId !== '') {
            $fetched = $agg->getRequest($orderId);
            if (!empty($fetched['success']) && is_array($fetched['data'] ?? null)) {
                $full = $fetched['data'];
                if (isset($full['data']) && is_array($full['data'])) {
                    $full = $full['data'];
                }
                $bank = SendraCentiivRampService::extractVirtualBankAccount($full);
                if ($orderId === null || $orderId === '') {
                    $orderId = SendraCentiivRampService::extractOrderId($full);
                }
            }
        }

        return [
            'success' => true,
            'centiiv_order_id' => $orderId,
            'bank' => $bank,
            'meta' => array_merge($body['metadata'], [
                'centiiv_order_id' => $orderId,
                'virtual_bank' => $bank,
                'kind' => 'kora_centiiv_va_funding',
                'pay_ngn' => $payNgn,
                'pay_ngn_display' => number_format($payNgn, 2, '.', ','),
            ]),
        ];
    }
}
