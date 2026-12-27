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

    /** Opaque merchant payout reference (no Sendra/Kora branding — safe on receipts). */
    public static function newPayoutReference(): string
    {
        return bin2hex(random_bytes(8));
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
        $reference = $reference ?? self::newPayoutReference();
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
        $reference = $reference ?? self::newPayoutReference();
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
        $slug = trim((string) ($ctx['kora_operator_slug'] ?? ''));
        $bankCode = trim((string) ($ctx['kora_bank_code'] ?? $ctx['bank_code'] ?? ''));
        // MoMo network is often stored as bank_code (VODACOM/MTN/…) — only treat as bank
        // when payout_type is explicit bank, or bank_code looks like a Kora bank without an operator slug.
        if ($payoutType === '') {
            if ($slug !== '') {
                $payoutType = 'mobile_money';
            } elseif ($bankCode !== '' && !preg_match('/^(VODACOM|TIGO|AIRTEL|HALOPESA|MTN|VODAFONE|MPESA|SAFARICOM)$/i', $bankCode)) {
                $payoutType = 'bank_account';
            } else {
                $payoutType = 'mobile_money';
            }
        }
        $isBank = $payoutType === 'bank_account' || $payoutType === 'bank';
        if (!$isBank && $slug === '' && $bankCode !== '') {
            $country = strtoupper((string) ($ctx['dest_country'] ?? $ctx['xof_country'] ?? ''));
            if ($country !== '') {
                $slug = (string) (\AptosV2\Support\KoraCorridorCatalog::operatorSlug($country, strtoupper($bankCode)) ?? '');
            }
        }

        if ($destCcy === '' || $ngn < 1 || $acct === '') {
            return ['success' => false, 'error' => 'missing Kora payout fields'];
        }
        if ($isBank && $bankCode === '') {
            return ['success' => false, 'error' => 'missing Kora bank code'];
        }
        if (!$isBank && $slug === '') {
            return ['success' => false, 'error' => 'missing Kora MoMo operator'];
        }

        $typeNorm = $isBank ? 'bank_account' : 'mobile_money';
        $storedFee = (float) ($ctx['kora_payout_fee_dest'] ?? 0);
        $storedGross = (float) ($ctx['kora_dest_gross'] ?? 0);
        $payoutFee = $storedFee > 0
            ? $storedFee
            : ($targetDest >= 0.5 ? self::payoutFeeDest($destCcy, $typeNorm, $targetDest) : 0.0);
        $destGrossNeeded = $storedGross >= 0.5
            ? $storedGross
            : ($targetDest >= 0.5 ? round($targetDest + $payoutFee, 2) : 0.0);

        $quote = self::quoteNgnToDest($destCcy, $ngn);
        if (empty($quote['success'])) {
            return ['success' => false, 'error' => (string) ($quote['error'] ?? 'rate failed')];
        }
        $rateRef = (string) ($quote['rate_reference'] ?? '');
        $destAmount = (float) ($quote['dest_amount'] ?? 0);
        if ($rateRef === '' || $destAmount <= 0) {
            return ['success' => false, 'error' => 'invalid Kora quote'];
        }

        // Size convert for dest_gross (target + Kora fee), not bare target.
        $needDest = $destGrossNeeded >= 0.5 ? $destGrossNeeded : $targetDest;
        if ($needDest >= 0.5 && $destAmount + 0.5 < $needDest) {
            $resized = self::estimateNgnForDestPayout($destCcy, $needDest);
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

        $converted = (float) (($conv['data']['converted_amount'] ?? null) ?: $destAmount);

        // Recipient-exact: disburse target only; leave Kora fee on wallet.
        if ($targetDest >= 0.5) {
            if ($payoutFee <= 0) {
                $payoutFee = self::payoutFeeDest($destCcy, $typeNorm, $targetDest);
            }
            $need = round($targetDest + $payoutFee, 2);
            if ($converted + 0.5 < $need) {
                return [
                    'success' => false,
                    'error' => sprintf(
                        'converted %.2f %s < target+fee %.2f (target %.2f + fee %.2f)',
                        $converted,
                        $destCcy,
                        $need,
                        $targetDest,
                        $payoutFee
                    ),
                    'raw' => ['converted' => $converted, 'need' => $need, 'conversion' => $conv['data'] ?? []],
                ];
            }
            $disbAmount = round($targetDest, 2);
        } else {
            // Legacy / crypto-first without stored target: treat convert as gross, pay out net of fee.
            $payoutFee = self::payoutFeeDest($destCcy, $typeNorm, max(0.0, $converted));
            $disbAmount = round(max(0.0, $converted - $payoutFee), 2);
            // Percent rails: fee was sized on gross; refine once on net.
            $refinedFee = self::payoutFeeDest($destCcy, $typeNorm, $disbAmount);
            if (abs($refinedFee - $payoutFee) >= 0.01) {
                $disbAmount = round(max(0.0, $converted - $refinedFee), 2);
                $payoutFee = $refinedFee;
            }
            if ($disbAmount < 0.5) {
                return [
                    'success' => false,
                    'error' => sprintf('net disburse too small after fee %.2f on converted %.2f', $payoutFee, $converted),
                ];
            }
            $targetDest = $disbAmount;
        }

        if ($isBank) {
            $disb = self::disburseBankAccount(
                $destCcy,
                $disbAmount,
                $bankCode,
                $acct,
                $name,
                $name,
                $email,
                self::newPayoutReference(),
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
                self::newPayoutReference(),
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
            'dest_gross' => round($disbAmount + $payoutFee, 2),
            'kora_payout_fee_dest' => $payoutFee,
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

    /** MoMo payout fee cushion (bps of dest amount). Observed ~1.16% on GH. Fallback for unknown MoMo rails. */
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
        $raw = $_ENV['SENDRA_KORA_PLATFORM_FEE_BPS'] ?? getenv('SENDRA_KORA_PLATFORM_FEE_BPS');
        if ($raw === false || $raw === null || (is_string($raw) && trim($raw) === '')) {
            $raw = $_ENV['SENDRA_PLATFORM_FEE_BPS'] ?? getenv('SENDRA_PLATFORM_FEE_BPS');
        }
        if ($raw === false || $raw === null || (is_string($raw) && trim($raw) === '')) {
            $raw = '200';
        }
        $raw = trim((string) $raw);
        // Allow explicit 0 (PHP '0' is falsy — do not use ?: default).

        return max(0, min(1000, is_numeric($raw) ? (int) $raw : 200));
    }

    /**
     * Absolute Kora payout fee in destination currency (recipient-net model).
     * Kora has no fee-quote API — schedule from live probes + pricing doc (+ VAT where observed).
     *
     * @param 'mobile_money'|'bank_account'|string $payoutType
     */
    public static function payoutFeeDest(string $destCurrency, string $payoutType, float $amount): float
    {
        $ccy = strtoupper(trim($destCurrency));
        $isBank = strtolower(trim($payoutType)) === 'bank_account' || strtolower(trim($payoutType)) === 'bank';
        $amount = max(0.0, $amount);

        // Tanzania: live fee ≈ doc tier × 1.18 VAT (2000→2360, 4000→4720, 8000→9440).
        if ($ccy === 'TZS') {
            $flatOverride = trim((string) ($_ENV['SENDRA_KORA_TZS_MOMO_FEE_FLAT'] ?? getenv('SENDRA_KORA_TZS_MOMO_FEE_FLAT') ?: ''));
            if ($flatOverride !== '' && is_numeric($flatOverride)) {
                return round(max(0.0, (float) $flatOverride), 2);
            }
            if ($amount < 100000) {
                return 2360.0;
            }
            if ($amount < 1000000) {
                return 4720.0;
            }

            return 9440.0;
        }

        if ($ccy === 'KES') {
            // Live MoMo fee observed ~92.8 on KSh 2,000 (dashboard −2,092.80). Bank stays flat 100.
            $momoOverride = trim((string) ($_ENV['SENDRA_KORA_KES_MOMO_FEE_FLAT'] ?? getenv('SENDRA_KORA_KES_MOMO_FEE_FLAT') ?: ''));
            if (!$isBank && $momoOverride !== '' && is_numeric($momoOverride)) {
                return round(max(0.0, (float) $momoOverride), 2);
            }

            return $isBank ? 100.0 : 93.0;
        }

        if ($ccy === 'ZAR') {
            return 80.0;
        }

        if ($ccy === 'GHS') {
            // Doc lists flat 20 GHS; live MoMo charges ~1.16% — use observed BPS.
            $bps = $isBank ? self::bankFeeBps() : self::momoFeeBps();

            return round($amount * $bps / 10000, 2);
        }

        if ($ccy === 'XOF') {
            // Doc CI MoMo ~2.5%.
            return round($amount * 250 / 10000, 2);
        }

        if ($ccy === 'XAF') {
            // Doc CM MoMo ~2%.
            return round($amount * 200 / 10000, 2);
        }

        if ($ccy === 'EGP') {
            return round($amount * 300 / 10000, 2);
        }

        $bps = $isBank ? self::bankFeeBps() : self::momoFeeBps();

        return round($amount * $bps / 10000, 2);
    }

    /** dest_gross required on Kora wallet so recipient can receive exactly $targetDest. */
    public static function destGrossForTarget(string $destCurrency, float $targetDest, string $payoutType = 'mobile_money'): float
    {
        $targetDest = max(0.0, $targetDest);
        $fee = self::payoutFeeDest($destCurrency, $payoutType, $targetDest);

        return round($targetDest + $fee, 2);
    }

    /**
     * Size user NGN pay-in for an exact destination payout amount (recipient gets target_dest).
     * Stack: Kora payout fee → Kora FX(dest_gross) → deposit → Centiiv disburse → Sendra markup.
     *
     * @param 'mobile_money'|'bank_account' $payoutType
     * @return array{
     *   success: bool,
     *   target_dest?: float,
     *   dest_gross?: float,
     *   kora_payout_fee_dest?: float,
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

        $depositBps = self::depositFeeBps();
        $sendraBps = self::sendraFeeBps();
        $fallbackBps = $payoutType === 'bank_account' ? self::bankFeeBps() : self::momoFeeBps();

        $payoutFeeDest = self::payoutFeeDest($destCurrency, $payoutType, $targetDest);
        $destGross = round($targetDest + $payoutFeeDest, 2);
        $sized = self::estimateNgnForDestPayout($destCurrency, $destGross);
        if (empty($sized['success'])) {
            return $sized;
        }

        $ngnOnKoraBase = round((float) ($sized['ngn_amount'] ?? 0), 2);
        if ($ngnOnKoraBase < 100) {
            return ['success' => false, 'error' => 'NGN amount too small'];
        }

        // Pad NGN-on-Kora so Daya/Centiiv under-settlement still covers exact dest.
        $settleBufferBps = self::internationalSettleBufferBps();
        $ngnOnKora = self::applyInternationalPad($ngnOnKoraBase);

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
            'kora_payout_fee_dest' => $payoutFeeDest,
            'dest_currency' => $destCurrency,
            'ngn_on_kora' => $ngnOnKora,
            'ngn_on_kora_base' => $ngnOnKoraBase,
            'transfer_to_kora_ngn' => $transferToKora,
            'centiiv_disburse_fee_ngn' => $centiivFee,
            'deposit_fee_ngn' => $depositFeeNgn,
            'sendra_fee_ngn' => $sendraFeeNgn,
            'user_pay_ngn' => $userPay,
            'rate' => (float) ($sized['rate'] ?? 0),
            'rate_reference' => (string) ($sized['rate_reference'] ?? ''),
            'payout_type' => $payoutType,
            'momo_fee_bps' => $fallbackBps,
            'deposit_fee_bps' => $depositBps,
            'sendra_fee_bps' => $sendraBps,
            'international_settle_buffer_bps' => $settleBufferBps,
            // Centiiv NGN VA collection: API quotes fees=0; any cost is FX spread on NGN→USDC.
            'centiiv_collection_fee_ngn' => 0.0,
        ];
    }

    /**
     * @return array{account_number: string, bank_code: string, account_name: string, bank_name: string}
     */
    public static function koraReservedFundingAccount(): array
    {
        $acct = \sendra_env_required('SENDRA_KORA_FUNDING_ACCOUNT');
        $code = \sendra_env_required('SENDRA_KORA_FUNDING_BANK_CODE');
        $name = \sendra_env_required('SENDRA_KORA_FUNDING_ACCOUNT_NAME');
        $bank = \sendra_env_required('SENDRA_KORA_FUNDING_BANK_NAME');

        return [
            'account_number' => $acct,
            'bank_code' => SendraCentiivRampService::normalizeCentiivBankCode($code),
            'account_name' => $name,
            'bank_name' => $bank,
        ];
    }

    /**
     * Read Centiiv OFFRAMP fulfillment NGN (what actually landed in the pool).
     *
     * @param array<string, mixed> $orderData GET /requests/{id} data (or webhook data)
     */
    public static function fulfillmentNgnFromCentiivOrder(array $orderData): ?float
    {
        $best = null;
        foreach ($orderData['fulfillments'] ?? [] as $f) {
            if (!is_array($f)) {
                continue;
            }
            $amt = $f['amount'] ?? $f['payoutAmount'] ?? $f['payout_amount'] ?? null;
            if ($amt === null || !is_numeric($amt)) {
                continue;
            }
            $v = (float) $amt;
            // Ignore tiny placeholder amounts Centiiv sometimes emits before real NGN fulfilment.
            if ($v >= 100.0 && ($best === null || $v > $best)) {
                $best = $v;
            }
        }
        if ($best !== null) {
            return round($best, 2);
        }
        foreach ($orderData['fulfillments'] ?? [] as $f) {
            if (!is_array($f)) {
                continue;
            }
            $amt = $f['amount'] ?? null;
            if ($amt !== null && is_numeric($amt) && (float) $amt > 0) {
                return round((float) $amt, 2);
            }
        }

        return null;
    }

    /**
     * Extra BPS withheld when estimating what Centiiv actually credits onto Kora.
     * Flat disburse fee alone under-predicts (observed ~₦350 short on ~₦22k sends).
     */
    public static function centiivToKoraExtraShortfallBps(): int
    {
        $raw = trim((string) (
            $_ENV['SENDRA_CENTIIV_TO_KORA_EXTRA_SHORTFALL_BPS']
            ?? getenv('SENDRA_CENTIIV_TO_KORA_EXTRA_SHORTFALL_BPS')
            ?: '120'
        ));

        return max(0, min(500, is_numeric($raw) ? (int) $raw : 120));
    }

    /**
     * International settle buffer (BPS) for exact GHS/KES/… MoMo/bank.
     *
     * Covers Daya/Centiiv USDC→NGN under-settle plus Centiiv→Kora wire cut.
     * Live exact-GHS (GH₵202) had ~₦2.5k leftover at 6.5%; 5% (500 bps) is enough
     * for observed 3.5% GHS / 4.7% NGN misses without oversizing as aggressively.
     */
    public static function internationalSettleBufferBps(): int
    {
        $raw = trim((string) (
            $_ENV['SENDRA_KORA_INTERNATIONAL_SETTLE_BUFFER_BPS']
            ?? getenv('SENDRA_KORA_INTERNATIONAL_SETTLE_BUFFER_BPS')
            ?: '500'
        ));

        return max(0, min(1500, is_numeric($raw) ? (int) $raw : 500));
    }

    /** Apply settle buffer as a haircut (crypto-first promises). */
    public static function applyInternationalHaircut(float $amount): float
    {
        $bps = self::internationalSettleBufferBps();
        if ($amount <= 0 || $bps <= 0) {
            return round(max(0.0, $amount), 2);
        }

        return round($amount * (10000 - $bps) / 10000, 2);
    }

    /** Apply settle buffer as a pad (fiat-first funding). */
    public static function applyInternationalPad(float $amount): float
    {
        $bps = self::internationalSettleBufferBps();
        if ($amount <= 0 || $bps <= 0) {
            return round(max(0.0, $amount), 2);
        }

        return round($amount * (10000 + $bps) / 10000, 2);
    }

    /**
     * Expected NGN that lands on Kora after Centiiv→bank wire fees (before convert).
     * Centiiv deducts fees from the send amount — Kora must not be assumed to receive 100%.
     */
    public static function expectedKoraCreditFromCentiivSend(float $sendNgn): float
    {
        $sendNgn = round(max(0.0, $sendNgn), 2);
        if ($sendNgn < 1) {
            return 0.0;
        }
        $flat = SendraCentiivRampService::intermediaryBankDisburseFeeNgn($sendNgn);
        $extra = round($sendNgn * self::centiivToKoraExtraShortfallBps() / 10000, 2);

        return round(max(0.0, $sendNgn - $flat - $extra), 2);
    }

    /**
     * Size Centiiv→Kora fund from actual pool credit (not quote-time gross-up).
     *
     * Sends the full fulfillment NGN to Kora, but sizes convert need from the *expected*
     * post-wire credit (Centiiv fee + shortfall buffer), then Kora deposit BPS.
     * Remembers exact dest target for balance-poll restore when funds cover it.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed> meta patch
     */
    public static function sizeFromActualCentiivCredit(array $meta, float $fulfillmentNgn): array
    {
        if (is_array($meta['sell_ctx'] ?? null)) {
            $meta = array_merge($meta['sell_ctx'], $meta);
        }

        $fulfillmentNgn = round(max(0.0, $fulfillmentNgn), 2);
        $transferNgn = $fulfillmentNgn;
        $expectedCredit = self::expectedKoraCreditFromCentiivSend($transferNgn);
        $den = max(1, 10000 - self::depositFeeBps());
        // Convertible NGN after reserved-VA deposit fee on what we expect to land.
        $netNgn = round($expectedCredit * $den / 10000, 2);

        $exactDest = (float) ($meta['kora_dest_amount'] ?? $meta['target_receive_ngn'] ?? 0);
        if ($exactDest < 0.5 && isset($meta['kora_exact_dest_target']) && is_numeric($meta['kora_exact_dest_target'])) {
            $exactDest = (float) $meta['kora_exact_dest_target'];
        }

        $patch = [
            'centiiv_fulfillment_ngn' => $fulfillmentNgn,
            'kora_transfer_ngn' => $transferNgn,
            'kora_funding_amount_ngn' => $transferNgn,
            'kora_expected_credit_ngn' => $expectedCredit,
            'kora_wire_fee_estimate_ngn' => round(max(0.0, $transferNgn - $expectedCredit), 2),
            'kora_ngn_amount' => $netNgn,
            'sendra_requested_ngn' => (string) $netNgn,
            'kora_deposit_fee_ngn' => round(max(0.0, $expectedCredit - $netNgn), 2),
            // Remember exact GHS/… target; active dest cleared until balance poll confirms cover.
            'kora_exact_dest_target' => $exactDest >= 0.5 ? $exactDest : null,
            'kora_dest_amount' => 0,
            'kora_dest_gross' => 0,
            'kora_payout_fee_dest' => 0,
            'target_receive_ngn' => 0,
            'sendra_quoted_receive_ngn' => 0,
            'receive_ngn_display' => null,
            'kora_sized_from_fulfillment_at' => gmdate('c'),
        ];

        return $patch;
    }

    /**
     * Re-size convert meta from live Kora NGN balance (and optional charge credit).
     * Restores exact dest when balance covers target+fee; otherwise crypto-first net payout.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed> meta patch to merge before convertAndDisburseFromMeta
     */
    public static function sizeConvertMetaForAvailableBalance(
        array $meta,
        float $availNgn,
        ?float $creditAmount = null
    ): array {
        if (is_array($meta['sell_ctx'] ?? null)) {
            $sellCtx = $meta['sell_ctx'];
            $meta = array_merge($sellCtx, $meta);
        } else {
            $sellCtx = [];
        }

        $availNgn = round(max(0.0, $availNgn), 2);
        $usable = $availNgn;
        if ($creditAmount !== null && $creditAmount >= 100.0) {
            // Don't spend unrelated leftover beyond this credit (+ small slack).
            $usable = min($availNgn, round($creditAmount + 25.0, 2));
        }
        if ($usable < 100.0) {
            return [
                'kora_ngn_amount' => $usable,
                'kora_balance_used_ngn' => $usable,
                'kora_sized_from_balance_at' => gmdate('c'),
            ];
        }

        $destCcy = strtoupper(trim((string) ($meta['kora_dest_currency'] ?? $meta['fiat'] ?? '')));
        $exactDest = (float) ($meta['kora_exact_dest_target'] ?? 0);
        if ($exactDest < 0.5) {
            $exactDest = (float) ($sellCtx['kora_dest_amount'] ?? $sellCtx['target_receive_ngn'] ?? 0);
        }
        $payoutType = strtolower(trim((string) ($meta['kora_payout_type'] ?? '')));
        if ($payoutType === '') {
            $payoutType = trim((string) ($meta['kora_operator_slug'] ?? '')) !== '' ? 'mobile_money' : 'mobile_money';
        }
        $typeNorm = ($payoutType === 'bank_account' || $payoutType === 'bank') ? 'bank_account' : 'mobile_money';

        if ($exactDest >= 0.5 && $destCcy !== '') {
            $gross = self::destGrossForTarget($destCcy, $exactDest, $typeNorm);
            $est = self::estimateNgnForDestPayout($destCcy, $gross);
            $need = round((float) ($est['ngn_amount'] ?? 0), 2);
            if ($need >= 100.0 && $usable + 0.5 >= $need) {
                $fee = self::payoutFeeDest($destCcy, $typeNorm, $exactDest);

                return [
                    'kora_ngn_amount' => $need,
                    'sendra_requested_ngn' => (string) $need,
                    'kora_dest_amount' => $exactDest,
                    'kora_dest_gross' => $gross,
                    'kora_payout_fee_dest' => $fee,
                    'target_receive_ngn' => $exactDest,
                    'kora_exact_dest_target' => $exactDest,
                    'kora_rate' => (float) ($est['rate'] ?? $meta['kora_rate'] ?? 0),
                    'kora_rate_reference' => (string) ($est['rate_reference'] ?? $meta['kora_rate_reference'] ?? ''),
                    'kora_balance_used_ngn' => $usable,
                    'kora_sized_from_balance_at' => gmdate('c'),
                    'kora_exact_dest_restored' => true,
                ];
            }
        }

        // Proportional: convert usable NGN, pay recipient net of Kora payout fee.
        return [
            'kora_ngn_amount' => $usable,
            'sendra_requested_ngn' => (string) $usable,
            'kora_dest_amount' => 0,
            'kora_dest_gross' => 0,
            'kora_payout_fee_dest' => 0,
            'target_receive_ngn' => 0,
            'sendra_quoted_receive_ngn' => 0,
            'receive_ngn_display' => null,
            'kora_balance_used_ngn' => $usable,
            'kora_sized_from_balance_at' => gmdate('c'),
            'kora_exact_dest_restored' => false,
        ];
    }

    /**
     * After NGN lands in Sendra's Centiiv pool (Daya/Centiiv), fund Kora + convert/disburse MoMo/bank.
     *
     * @param array<string, mixed> $meta pending sell meta (kora_* fields)
     * @return array{
     *   success: bool,
     *   transfer_reference?: string,
     *   dest_amount?: float,
     *   ngn_amount?: float,
     *   funding_tracking_id?: string,
     *   funding_amount_ngn?: float,
     *   meta_patch?: array<string, mixed>,
     *   error?: string,
     *   raw?: mixed
     * }
     */
    public static function completePoolToMomoPayout(array $meta, float $poolNgnAvailable = 0.0, string $orderLabel = ''): array
    {
        if (is_array($meta['sell_ctx'] ?? null)) {
            $meta = array_merge($meta['sell_ctx'], $meta);
        }

        $transferNgn = (float) ($meta['kora_transfer_ngn'] ?? 0);
        $netNgn = (float) ($meta['kora_ngn_amount'] ?? $meta['sendra_requested_ngn'] ?? 0);
        $patch = [];
        if ($poolNgnAvailable >= 100) {
            // Always fund what Centiiv/Daya actually credited — never the quote-time gross-up.
            $patch = self::sizeFromActualCentiivCredit($meta, $poolNgnAvailable);
            $meta = array_merge($meta, $patch);
            $transferNgn = (float) $patch['kora_transfer_ngn'];
            $netNgn = (float) $patch['kora_ngn_amount'];
        } elseif ($transferNgn < 100 && $netNgn >= 100) {
            $den = max(1, 10000 - self::depositFeeBps());
            $transferNgn = round($netNgn * 10000 / $den, 2);
        }
        if ($transferNgn < 100 || $netNgn < 100) {
            return ['success' => false, 'error' => 'Kora funding amount too small'];
        }

        $orderLabel = trim($orderLabel);
        if ($orderLabel === '') {
            $orderLabel = (string) ($meta['daya_funding_account_id'] ?? $meta['centiiv_order_id'] ?? 'kora');
        }
        // Centiiv disburse trackingId must be a UUID.
        $tracking = sprintf(
            '%08x-%04x-%04x-%04x-%012x',
            random_int(0, 0xffffffff),
            random_int(0, 0xffff),
            random_int(0, 0x0fff) | 0x4000,
            random_int(0, 0x3fff) | 0x8000,
            random_int(0, 0xffffffffffff)
        );

        $fund = self::fundKoraReservedFromCentiiv(
            $transferNgn,
            $tracking,
            'Sendra Kora MoMo ' . (string) ($meta['account_number'] ?? '')
        );
        if (empty($fund['success'])) {
            return [
                'success' => false,
                'error' => (string) ($fund['error'] ?? 'Centiiv→Kora funding failed'),
                'raw' => $fund,
                'meta_patch' => $patch,
            ];
        }

        // Do not convert here — wait for Kora charge.success webhook (or cron balance poll).
        return [
            'success' => true,
            'awaiting_kora_credit' => true,
            'funding_tracking_id' => (string) ($fund['tracking_id'] ?? $tracking),
            'funding_amount_ngn' => $transferNgn,
            'ngn_amount' => $netNgn,
            'meta_patch' => $patch,
        ];
    }

    /**
     * Balance-poll fallback when Kora charge.success webhooks are missing/late.
     * Resizes convert need from live Kora NGN (exact dest restored when covered).
     *
     * @return array{scanned: int, converted: int, deferred: int, errors: int}
     */
    public static function progressAwaitingKoraCredits(\PDO $db): array
    {
        $stats = ['scanned' => 0, 'converted' => 0, 'deferred' => 0, 'errors' => 0];
        if (!self::isConfigured()) {
            return $stats;
        }

        try {
            $stmt = $db->query(
                "SELECT id, user_phone, human_description, created_at
                 FROM pending_transactions
                 WHERE status IN ('confirmed', 'pending')
                   AND created_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)
                   AND human_description LIKE '%kora_funding_tracking_id%'
                   AND (
                        human_description LIKE '%\"awaiting_kora_credit\":true%'
                     OR human_description LIKE '%\"awaiting_kora_credit\": true%'
                     OR human_description LIKE '%kora_awaiting_credit%'
                   )
                   AND human_description NOT LIKE '%\"kora_disburse_reference\":\"%'
                   AND human_description NOT LIKE '%\"kora_disburse_reference\": \"%'
                 ORDER BY created_at ASC
                 LIMIT 20"
            );
            $rows = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            error_log('Kora credit poll query failed: ' . $e->getMessage());

            return $stats;
        }

        if ($rows === []) {
            return $stats;
        }

        $avail = SendraKoraApiClient::availableBalance('NGN');
        $repo = new \AptosV2\Persistence\PendingTransactionRepository($db);

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $stats['scanned']++;
            $pendingId = (string) ($row['id'] ?? '');
            if ($pendingId === '') {
                continue;
            }

            $rawMeta = json_decode((string) ($row['human_description'] ?? ''), true);
            if (!is_array($rawMeta)) {
                continue;
            }
            $meta = is_array($rawMeta['sell_ctx'] ?? null)
                ? array_merge($rawMeta['sell_ctx'], $rawMeta)
                : $rawMeta;

            if (!empty($meta['kora_disburse_reference'])) {
                continue;
            }
            if (trim((string) ($meta['kora_funding_tracking_id'] ?? '')) === '') {
                continue;
            }
            if (empty($meta['awaiting_kora_credit']) && ($meta['status_hint'] ?? '') !== 'kora_awaiting_credit') {
                continue;
            }

            $fundedAt = strtotime((string) ($meta['kora_funding_at'] ?? '')) ?: 0;
            // Give Centiiv→Moniepoint a moment before treating balance as authoritative.
            if ($fundedAt > 0 && (time() - $fundedAt) < 45) {
                $stats['deferred']++;
                continue;
            }

            $expectedCredit = (float) ($meta['kora_expected_credit_ngn'] ?? 0);
            if ($expectedCredit < 100.0) {
                $send = (float) ($meta['kora_funding_amount_ngn'] ?? $meta['kora_transfer_ngn'] ?? 0);
                $expectedCredit = self::expectedKoraCreditFromCentiivSend($send);
            }
            $creditHint = $expectedCredit >= 100.0 ? $expectedCredit : null;
            $sizePatch = self::sizeConvertMetaForAvailableBalance($meta, $avail, $creditHint);
            $need = round((float) ($sizePatch['kora_ngn_amount'] ?? 0), 2);
            if ($need < 100.0 || $avail + 0.5 < $need) {
                $repo->mergeMeta($pendingId, array_merge($sizePatch, [
                    'awaiting_kora_credit' => true,
                    'kora_balance_poll_ngn' => $avail,
                    'kora_balance_poll_at' => gmdate('c'),
                    'kora_convert_deferred' => 'insufficient_balance',
                ]));
                $stats['deferred']++;
                error_log(
                    'Kora credit poll: deferred pending=' . $pendingId
                    . ' avail=' . $avail . ' need=' . $need
                );
                continue;
            }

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
                $stats['deferred']++;
                continue;
            }

            $repo->mergeMeta($pendingId, $sizePatch);
            $meta = array_merge($meta, $sizePatch);
            $result = self::convertAndDisburseFromMeta($meta);
            if (empty($result['success'])) {
                $err = (string) ($result['error'] ?? 'Kora convert/disburse failed');
                error_log('Kora credit poll: convert failed pending=' . $pendingId . ' err=' . $err);
                $repo->mergeMeta($pendingId, [
                    'kora_disburse_error' => $err,
                    'kora_disburse_failed_at' => gmdate('c'),
                    'kora_disburse_started' => false,
                    'awaiting_kora_credit' => true,
                ]);
                $stats['errors']++;
                continue;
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
                'kora_convert_deferred' => null,
            ]);
            $stats['converted']++;
            // After a successful convert, refresh avail for subsequent rows in this tick.
            $avail = max(0.0, $avail - $need);
            error_log(
                'Kora credit poll: convert+disburse submitted pending=' . $pendingId
                . ' ref=' . $xferRef . ' dest=' . $destAmt
            );
        }

        return $stats;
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
