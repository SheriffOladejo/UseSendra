<?php

declare(strict_types=1);

namespace App\Services;

/**
 * BoundlessPay business API client (sandbox/live) for XOF MoMo payouts.
 *
 * Auth: Authorization: Bearer {key_id}:{secret}
 * Base: https://business.boundlesspay.com/api/public/v1
 */
final class SendraBoundlessPayRampService
{
    public const BASE_URL = 'https://business.boundlesspay.com/api/public/v1';

    public static function isConfigured(): bool
    {
        return self::apiKeyId() !== '' && self::apiKeySecret() !== '';
    }

    /**
     * Whether XOF MoMo should use BoundlessPay (vs Centiiv).
     */
    public static function isXofRail(): bool
    {
        $rail = strtolower(trim((string) (getenv('SENDRA_XOF_PAYOUT_RAIL') ?: ($_ENV['SENDRA_XOF_PAYOUT_RAIL'] ?? 'boundlesspay'))));
        if ($rail === 'centiiv') {
            return false;
        }

        return self::isConfigured();
    }

    public static function environment(): string
    {
        $mode = strtolower(trim((string) (getenv('BOUNDLESSPAY_MODE') ?: ($_ENV['BOUNDLESSPAY_MODE'] ?? 'test'))));

        return $mode === 'live' ? 'live' : 'test';
    }

    public static function apiKeyId(): string
    {
        if (self::environment() === 'live') {
            return trim((string) (getenv('BOUNDLESSPAY_LIVE_API_KEY_ID') ?: ($_ENV['BOUNDLESSPAY_LIVE_API_KEY_ID'] ?? '')));
        }

        return trim((string) (getenv('BOUNDLESSPAY_TEST_API_KEY_ID') ?: ($_ENV['BOUNDLESSPAY_TEST_API_KEY_ID'] ?? '')));
    }

    public static function apiKeySecret(): string
    {
        if (self::environment() === 'live') {
            return trim((string) (getenv('BOUNDLESSPAY_LIVE_API_KEY_SECRET') ?: ($_ENV['BOUNDLESSPAY_LIVE_API_KEY_SECRET'] ?? '')));
        }

        return trim((string) (getenv('BOUNDLESSPAY_TEST_API_KEY_SECRET') ?: ($_ENV['BOUNDLESSPAY_TEST_API_KEY_SECRET'] ?? '')));
    }

    /**
     * Per-endpoint webhook HMAC secret (whsec_… from POST /webhook-endpoints).
     * Falls back to API request signing secret only if webhook-specific env is unset.
     */
    public static function webhookSigningSecret(): string
    {
        if (self::environment() === 'live') {
            $dedicated = trim((string) (getenv('BOUNDLESSPAY_LIVE_WEBHOOK_SIGNING_SECRET') ?: ($_ENV['BOUNDLESSPAY_LIVE_WEBHOOK_SIGNING_SECRET'] ?? '')));
            if ($dedicated !== '') {
                return $dedicated;
            }

            return trim((string) (getenv('BOUNDLESSPAY_LIVE_API_REQUEST_SIGNING_SECRET') ?: ($_ENV['BOUNDLESSPAY_LIVE_API_REQUEST_SIGNING_SECRET'] ?? '')));
        }

        $dedicated = trim((string) (getenv('BOUNDLESSPAY_TEST_WEBHOOK_SIGNING_SECRET') ?: ($_ENV['BOUNDLESSPAY_TEST_WEBHOOK_SIGNING_SECRET'] ?? '')));
        if ($dedicated !== '') {
            return $dedicated;
        }

        return trim((string) (getenv('BOUNDLESSPAY_TEST_API_REQUEST_SIGNING_SECRET') ?: ($_ENV['BOUNDLESSPAY_TEST_API_REQUEST_SIGNING_SECRET'] ?? '')));
    }

    /**
     * Verify BoundlessPay-Signature header: t=<unix>,v1=<hex HMAC-SHA256 of `${t}.${body}`>
     */
    public static function verifyWebhookSignature(string $header, string $rawBody, ?int $maxSkewSeconds = 300): bool
    {
        $secret = self::webhookSigningSecret();
        if ($secret === '' || $header === '') {
            return false;
        }

        $parts = [];
        foreach (explode(',', $header) as $piece) {
            $piece = trim($piece);
            if (str_contains($piece, '=')) {
                [$k, $v] = explode('=', $piece, 2);
                $parts[trim($k)] = trim($v);
            }
        }
        $t = $parts['t'] ?? '';
        $v1 = $parts['v1'] ?? '';
        if ($t === '' || $v1 === '' || !ctype_digit($t)) {
            return false;
        }
        if ($maxSkewSeconds !== null && abs(time() - (int) $t) > $maxSkewSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $t . '.' . $rawBody, $secret);

        return hash_equals($expected, $v1);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $extraHeaders
     * @return array{success: bool, http_status: int, data?: array<string, mixed>, error?: string, request_id?: string}
     */
    public static function request(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
    {
        if (!self::isConfigured()) {
            return ['success' => false, 'http_status' => 0, 'error' => 'BoundlessPay API keys not configured'];
        }

        $url = self::BASE_URL . (str_starts_with($path, '/') ? $path : '/' . $path);
        $headers = [
            'Authorization: Bearer ' . self::apiKeyId() . ':' . self::apiKeySecret(),
            'Accept: application/json',
            'Content-Type: application/json',
        ];
        foreach ($extraHeaders as $k => $v) {
            $headers[] = $k . ': ' . $v;
        }
        if ($body !== null && !isset($extraHeaders['Idempotency-Key']) && in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'], true)) {
            $headers[] = 'Idempotency-Key: sendra-' . bin2hex(random_bytes(12));
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_CONNECTTIMEOUT => 15,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
        }

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            return ['success' => false, 'http_status' => $status, 'error' => 'curl: ' . $err];
        }

        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return ['success' => false, 'http_status' => $status, 'error' => 'Invalid JSON response', 'data' => ['raw' => is_string($raw) ? substr($raw, 0, 500) : null]];
        }

        $requestId = isset($decoded['request_id']) ? (string) $decoded['request_id'] : null;
        if ($status >= 200 && $status < 300) {
            return ['success' => true, 'http_status' => $status, 'data' => $decoded, 'request_id' => $requestId];
        }

        $detail = (string) ($decoded['detail'] ?? $decoded['title'] ?? 'BoundlessPay error');
        $code = (string) ($decoded['code'] ?? '');

        return [
            'success' => false,
            'http_status' => $status,
            'error' => $code !== '' ? "{$code}: {$detail}" : $detail,
            'data' => $decoded,
            'request_id' => $requestId,
        ];
    }

    /**
     * Price an XOF MoMo payout from NGN.
     *
     * @return array{success: bool, quote_id?: string, fee?: string, rate?: string, destination_amount?: string, destination_currency?: string, expires_at?: string, raw?: array<string, mixed>, error?: string}
     */
    public static function quoteXofTransfer(
        string $sourceCurrency,
        string $destinationCountry,
        string $amount,
        string $transferMethod = 'mobile_money:XOF'
    ): array {
        if ($transferMethod === 'mobile_money' || strcasecmp($transferMethod, 'MobileMoney:XOF') === 0) {
            $transferMethod = 'mobile_money:XOF';
        }
        $res = self::request('POST', '/transfers/quote', [
            'source_currency' => strtoupper($sourceCurrency),
            'destination_country' => strtoupper($destinationCountry),
            'transfer_method' => $transferMethod,
            'amount' => self::decimalAmount($amount),
        ]);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['error'] ?? 'quote failed', 'raw' => $res['data'] ?? null];
        }
        $d = $res['data'] ?? [];

        return [
            'success' => true,
            'quote_id' => isset($d['id']) ? (string) $d['id'] : null,
            'fee' => isset($d['fee']) ? (string) $d['fee'] : null,
            'rate' => isset($d['rate']) ? (string) $d['rate'] : null,
            'destination_amount' => isset($d['destination_amount']) ? (string) $d['destination_amount'] : null,
            'destination_currency' => isset($d['destination_currency']) ? (string) $d['destination_currency'] : 'XOF',
            'source_currency' => isset($d['source_currency']) ? (string) $d['source_currency'] : strtoupper($sourceCurrency),
            'amount' => isset($d['amount']) ? (string) $d['amount'] : self::decimalAmount($amount),
            'expires_at' => isset($d['expires_at']) ? (string) $d['expires_at'] : null,
            'required_fields' => $d['required_fields'] ?? [],
            'raw' => $d,
            'request_id' => $res['request_id'] ?? null,
        ];
    }

    /**
     * Execute MoMo transfer. Pass quote_id when the corridor requires it (XOF does).
     *
     * @param array{country: string, phone: string, name: string, institution: string, transfer_method?: string} $destination
     * @return array{success: bool, transfer_id?: string, status?: string, reference?: string, destination_amount?: string, destination_currency?: string, raw?: array<string, mixed>, error?: string}
     */
    public static function createXofTransfer(
        string $sourceCurrency,
        string $amount,
        array $destination,
        ?string $quoteId = null,
        ?string $idempotencyKey = null
    ): array {
        $phone = (string) ($destination['phone'] ?? $destination['phoneNumber'] ?? '');
        if ($phone !== '' && !str_starts_with($phone, '+')) {
            $phone = '+' . ltrim($phone, '+');
        }
        $name = trim((string) ($destination['name'] ?? $destination['accountName'] ?? 'MoMo User'));
        $country = strtoupper((string) ($destination['country'] ?? ''));
        $institution = strtoupper((string) ($destination['institution'] ?? ''));
        // Live corridors return `mobile_money:XOF` (not MobileMoney:XOF / bare mobile_money).
        $method = (string) ($destination['transfer_method'] ?? 'mobile_money:XOF');
        if ($method === 'mobile_money' || strcasecmp($method, 'MobileMoney:XOF') === 0) {
            $method = 'mobile_money:XOF';
        }

        $body = [
            'source_currency' => strtoupper($sourceCurrency),
            'amount' => self::decimalAmount($amount),
            'destination' => [
                'country' => $country,
                'transfer_method' => $method,
                'name' => $name,
                'accountName' => $name,
                'phone' => $phone,
                'phoneNumber' => $phone,
                'institution' => $institution,
                // Some live providers reject MoMo unless a bank label is also present.
                'bank_name' => $institution !== '' ? $institution : 'MTN',
                'bankName' => $institution !== '' ? $institution : 'MTN',
            ],
        ];
        if ($quoteId !== null && $quoteId !== '') {
            $body['quote_id'] = $quoteId;
        }

        $headers = [];
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        $res = self::request('POST', '/transfers', $body, $headers);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['error'] ?? 'transfer failed', 'raw' => $res['data'] ?? null];
        }
        $d = $res['data'] ?? [];

        return [
            'success' => true,
            'transfer_id' => isset($d['id']) ? (string) $d['id'] : null,
            'status' => isset($d['status']) ? (string) $d['status'] : null,
            'reference' => isset($d['reference']) ? (string) $d['reference'] : null,
            'destination_amount' => isset($d['destination_amount']) ? (string) $d['destination_amount'] : null,
            'destination_currency' => isset($d['destination_currency']) ? (string) $d['destination_currency'] : 'XOF',
            'fee' => isset($d['fee']) ? (string) $d['fee'] : null,
            'rate' => isset($d['rate']) ? (string) $d['rate'] : null,
            'raw' => $d,
            'request_id' => $res['request_id'] ?? null,
        ];
    }

    /**
     * @return array{success: bool, data?: array<string, mixed>, error?: string}
     */
    public static function getTransfer(string $transferId): array
    {
        $res = self::request('GET', '/transfers/' . rawurlencode($transferId));
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['error'] ?? 'get transfer failed'];
        }

        return ['success' => true, 'data' => $res['data'] ?? []];
    }

    /**
     * Create a BoundlessPay customer (required before issuing a dedicated VA).
     *
     * @param array<string, mixed> $payload
     */
    public static function createCustomer(array $payload): array
    {
        return self::request('POST', '/customers', $payload);
    }

    /**
     * Issue NGN virtual account for an active, KYC-verified customer (dedicated).
     * Fiat-first XOF funding prefers Centiiv VA → {@see fundBoundlessPayWalletFromCentiiv()}.
     */
    public static function createVirtualAccount(string $customerId, string $accountType = 'dedicated', ?string $accountName = null): array
    {
        $body = [
            'customer_id' => $customerId,
            'currency' => 'NGN',
            'account_type' => $accountType,
        ];
        if ($accountName !== null && trim($accountName) !== '') {
            $body['account_name'] = trim($accountName);
        }

        return self::request('POST', '/virtual-accounts', $body);
    }

    /**
     * Temporary NGN virtual account bound to an exact amount (checkout bank_transfer).
     * Legacy direct-funding path — preferred rail is Centiiv VA → BoundlessPay NGN wallet.
     *
     * @param array<string, mixed> $metadata
     * @param array{name?: string, email?: string, phone?: string}|null $customer
     * @return array{
     *   success: bool,
     *   checkout_id?: string,
     *   status?: string,
     *   amount?: string,
     *   account_number?: string,
     *   account_name?: string,
     *   bank_name?: string,
     *   expires_at?: string,
     *   checkout_url?: string,
     *   raw?: array<string, mixed>,
     *   error?: string
     * }
     */
    public static function createBankTransferCheckout(
        string|float|int $amountNgn,
        ?string $reference = null,
        ?array $metadata = null,
        ?array $customer = null,
        int $expiresInMinutes = 60
    ): array {
        $body = [
            'method' => 'bank_transfer',
            'amount' => self::decimalAmount($amountNgn),
            'currency' => 'NGN',
            'expires_in_minutes' => max(15, min(180, $expiresInMinutes)),
        ];
        if ($reference !== null && trim($reference) !== '') {
            $body['reference'] = trim($reference);
        }
        if ($metadata !== null && $metadata !== []) {
            $body['metadata'] = $metadata;
        }
        if ($customer !== null && $customer !== []) {
            $body['customer'] = $customer;
        }

        $res = self::request('POST', '/checkout-sessions', $body);
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['error'] ?? 'checkout failed', 'raw' => $res['data'] ?? null];
        }
        $d = $res['data'] ?? [];
        $ins = is_array($d['instructions'] ?? null) ? $d['instructions'] : [];

        return [
            'success' => true,
            'checkout_id' => isset($d['id']) ? (string) $d['id'] : null,
            'status' => isset($d['status']) ? (string) $d['status'] : null,
            'amount' => isset($d['amount']) ? (string) $d['amount'] : self::decimalAmount($amountNgn),
            'account_number' => isset($ins['account_number']) ? (string) $ins['account_number'] : null,
            'account_name' => isset($ins['account_name']) ? (string) $ins['account_name'] : null,
            'bank_name' => isset($ins['bank_name']) ? (string) $ins['bank_name'] : null,
            'expires_at' => isset($ins['expires_at']) ? (string) $ins['expires_at'] : (isset($d['expires_at']) ? (string) $d['expires_at'] : null),
            'checkout_url' => isset($d['checkout_url']) ? (string) $d['checkout_url'] : null,
            'raw' => $d,
            'request_id' => $res['request_id'] ?? null,
        ];
    }

    /**
     * @return array{success: bool, data?: array<string, mixed>, error?: string}
     */
    public static function getCheckoutSession(string $checkoutId): array
    {
        $res = self::request('GET', '/checkout-sessions/' . rawurlencode($checkoutId));
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['error'] ?? 'get checkout failed'];
        }

        return ['success' => true, 'data' => $res['data'] ?? []];
    }

    /**
     * Indicative USDC/USDT → NGN using BoundlessPay USD/CNGN rate (CNGN ≈ NGN for sizing).
     */
    public static function indicativeUsdcToNgn(float $usdcAmount): ?float
    {
        if ($usdcAmount <= 0) {
            return null;
        }
        $rates = self::request('GET', '/rates');
        if (!$rates['success']) {
            return null;
        }
        $rows = $rates['data']['data'] ?? $rates['data'] ?? [];
        if (!is_array($rows)) {
            return null;
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $pair = strtoupper((string) ($row['pair'] ?? ''));
            $base = strtoupper((string) ($row['base_currency'] ?? ''));
            $quote = strtoupper((string) ($row['quote_currency'] ?? ''));
            $rate = isset($row['rate']) && is_numeric($row['rate']) ? (float) $row['rate'] : 0.0;
            if ($rate <= 0) {
                continue;
            }
            if ($pair === 'USD/CNGN' || $pair === 'USD/NGN' || ($base === 'USD' && in_array($quote, ['CNGN', 'NGN'], true))) {
                return round($usdcAmount * $rate, 2);
            }
        }

        return null;
    }

    public static function listBalances(): array
    {
        return self::request('GET', '/balances');
    }

    public static function decimalAmount(string|float|int $amount): string
    {
        if (is_string($amount)) {
            $amount = str_replace([',', ' '], '', $amount);
        }
        $f = (float) $amount;

        return number_format($f, 2, '.', '');
    }

    /**
     * User-facing caveat for direct NGN VA funding (cross-border / BoundlessPay).
     */
    public static function kycNameMatchCaveatMessage(): string
    {
        return "⚠️ *Important — bank name must match KYC*\n\n"
            . "For cross-border XOF payouts, fund the Nigerian virtual account only from a bank account "
            . "in the *same legal name* as your KYC document.\n\n"
            . "If the sender name does not match, BoundlessPay may place the deposit on *lien / PND* and the payout will not proceed.\n\n"
            . "If you cannot pay from a matching bank account, buy USDC on Sendra first, then send from your Sendra wallet.";
    }

    /**
     * Reverse-quote: how much NGN source is needed so BoundlessPay pays ≈ target XOF.
     *
     * BoundlessPay prices from source NGN. Empirically: destination ≈ (amount - fee) * rate.
     *
     * @return array{
     *   success: bool,
     *   ngn_amount?: float,
     *   xof_amount?: float,
     *   fee?: float,
     *   rate?: float,
     *   quote_id?: string,
     *   raw?: array<string, mixed>,
     *   error?: string
     * }
     */
    public static function estimateNgnForXofPayout(
        string $destinationCountry,
        float $targetXof,
        string $transferMethod = 'MobileMoney:XOF'
    ): array {
        $destinationCountry = strtoupper($destinationCountry);
        $targetXof = max(0.0, $targetXof);
        if ($targetXof < 1) {
            return ['success' => false, 'error' => 'XOF amount too small'];
        }

        // Probe with a known-good live floor (~₦4.5k+); live `rate` is often USD/XOF-shaped
        // (~594), not NGN→XOF — always size from empirical destination_amount / amount.
        $probeNgn = max(10000.0, $targetXof * 3.0);
        $probe = self::quoteXofTransfer('NGN', $destinationCountry, self::decimalAmount($probeNgn), $transferMethod);
        if (empty($probe['success'])) {
            // Retry once at a safer live minimum if the probe amount was rejected.
            $probe = self::quoteXofTransfer('NGN', $destinationCountry, '5000.00', $transferMethod);
        }
        if (empty($probe['success'])) {
            return ['success' => false, 'error' => (string) ($probe['error'] ?? 'probe quote failed'), 'raw' => $probe['raw'] ?? null];
        }

        $probeAmt = (float) ($probe['amount'] ?? $probeNgn);
        $probeFee = (float) ($probe['fee'] ?? 0);
        $probeXof = (float) ($probe['destination_amount'] ?? 0);
        if ($probeAmt <= 0 || $probeXof <= 0) {
            return ['success' => false, 'error' => 'Could not derive XOF rate', 'raw' => $probe['raw'] ?? null];
        }

        // Empirical NGN per XOF from the probe (ignores misleading API rate field).
        $ngnPerXof = $probeAmt / $probeXof;
        $estimate = $targetXof * $ngnPerXof * 1.01;
        // Live corridor soft floor — quotes below ~₦4.45k often 503.
        $estimate = max(4500.0, $estimate);

        $best = null;
        for ($i = 0; $i < 5; $i++) {
            $q = self::quoteXofTransfer('NGN', $destinationCountry, self::decimalAmount($estimate), $transferMethod);
            if (empty($q['success'])) {
                // Bump toward a working live band and retry.
                if ($i < 4) {
                    $estimate = max($estimate * 1.15, 5000.0);
                    continue;
                }

                return ['success' => false, 'error' => (string) ($q['error'] ?? 'sizing quote failed'), 'raw' => $q['raw'] ?? null];
            }
            $gotXof = (float) ($q['destination_amount'] ?? 0);
            $best = $q;
            if ($gotXof + 0.5 >= $targetXof) {
                // Close enough or overshoot — if far over, try slightly lower once.
                if ($gotXof > $targetXof * 1.08 && $i < 4) {
                    $estimate *= ($targetXof / max($gotXof, 1e-9));
                    $estimate = max(4500.0, $estimate);
                    continue;
                }
                break;
            }
            // Undershoot — scale up.
            $estimate *= ($targetXof / max($gotXof, 1e-9)) * 1.005;
            $estimate = max(4500.0, $estimate);
        }

        if ($best === null) {
            return ['success' => false, 'error' => 'Could not size NGN for XOF target'];
        }

        return [
            'success' => true,
            'ngn_amount' => (float) ($best['amount'] ?? $estimate),
            'xof_amount' => (float) ($best['destination_amount'] ?? 0),
            'fee' => (float) ($best['fee'] ?? 0),
            'rate' => (float) ($best['rate'] ?? 0),
            'quote_id' => (string) ($best['quote_id'] ?? ''),
            'raw' => $best['raw'] ?? $best,
        ];
    }

    /**
     * Register / update a webhook endpoint for transfer + deposit events.
     *
     * @param list<string>|null $events
     * @return array{success: bool, data?: array<string, mixed>, error?: string, signing_secret?: string}
     */
    public static function ensureWebhookEndpoint(string $url, ?array $events = null, string $description = 'Sendra XOF payouts'): array
    {
        $events = $events ?? [
            'transfer.created',
            'transfer.processing',
            'transfer.completed',
            'transfer.failed',
            'transfer.cancelled',
            'transfer.reversed',
            'deposit.detected',
            'deposit.completed',
            'deposit.failed',
            'deposit.reversed',
            'checkout_session.paid',
            'checkout_session.expired',
            'checkout_session.cancelled',
            'checkout_session.failed',
        ];

        $list = self::request('GET', '/webhook-endpoints');
        if ($list['success']) {
            $rows = $list['data']['data'] ?? [];
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    if (($row['url'] ?? '') === $url) {
                        $id = (string) ($row['id'] ?? '');
                        if ($id !== '') {
                            $patched = self::request('PATCH', '/webhook-endpoints/' . rawurlencode($id), [
                                'enabled_events' => $events,
                                'status' => 'active',
                                'description' => $description,
                            ]);
                            if ($patched['success']) {
                                return ['success' => true, 'data' => $patched['data'] ?? $row, 'existing' => true];
                            }
                        }

                        return ['success' => true, 'data' => $row, 'existing' => true];
                    }
                }
            }
        }

        $created = self::request('POST', '/webhook-endpoints', [
            'url' => $url,
            'description' => $description,
            'enabled_events' => $events,
        ]);
        if (!$created['success']) {
            return ['success' => false, 'error' => $created['error'] ?? 'create webhook failed', 'data' => $created['data'] ?? null];
        }

        $data = $created['data'] ?? [];
        $secret = isset($data['signing_secret']) ? (string) $data['signing_secret'] : (
            isset($data['secret']) ? (string) $data['secret'] : ''
        );

        return [
            'success' => true,
            'data' => $data,
            'signing_secret' => $secret !== '' ? $secret : null,
            'existing' => false,
        ];
    }

    /**
     * Sendra platform markup (bps) on BoundlessPay NGN funding (Centiiv VA → BP wallet).
     * Default 200 = 2%.
     */
    public static function sendraFeeBps(): int
    {
        $raw = $_ENV['SENDRA_BOUNDLESSPAY_PLATFORM_FEE_BPS'] ?? getenv('SENDRA_BOUNDLESSPAY_PLATFORM_FEE_BPS');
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
     * Optional BoundlessPay NGN wallet deposit fee (bps). Default 0 until BP documents one.
     */
    public static function depositFeeBps(): int
    {
        $raw = trim((string) (
            $_ENV['SENDRA_BOUNDLESSPAY_DEPOSIT_FEE_BPS']
            ?? getenv('SENDRA_BOUNDLESSPAY_DEPOSIT_FEE_BPS')
            ?: '0'
        ));

        return max(0, min(1000, is_numeric($raw) ? (int) $raw : 0));
    }

    /**
     * BoundlessPay transfer / MoMo fee cushion (bps of NGN that must land on BP).
     * Live quotes already include BP's returned fee in NGN sizing; this is an extra
     * provision until BP publishes a stable fee schedule. Default 0.
     */
    public static function transferFeeBps(): int
    {
        $raw = trim((string) (
            $_ENV['SENDRA_BOUNDLESSPAY_TRANSFER_FEE_BPS']
            ?? getenv('SENDRA_BOUNDLESSPAY_TRANSFER_FEE_BPS')
            ?: '0'
        ));

        return max(0, min(1000, is_numeric($raw) ? (int) $raw : 0));
    }

    /**
     * BoundlessPay NGN wallet top-up account (users never see this — funded from Centiiv pool).
     *
     * @return array{account_number: string, bank_code: string, account_name: string, bank_name: string}
     */
    public static function boundlessPayFundingAccount(): array
    {
        $acct = trim((string) (
            $_ENV['SENDRA_BOUNDLESSPAY_FUNDING_ACCOUNT']
            ?? getenv('SENDRA_BOUNDLESSPAY_FUNDING_ACCOUNT')
            ?: '1021129475'
        ));
        $code = trim((string) (
            $_ENV['SENDRA_BOUNDLESSPAY_FUNDING_BANK_CODE']
            ?? getenv('SENDRA_BOUNDLESSPAY_FUNDING_BANK_CODE')
            ?: '090645'
        ));
        $name = trim((string) (
            $_ENV['SENDRA_BOUNDLESSPAY_FUNDING_ACCOUNT_NAME']
            ?? getenv('SENDRA_BOUNDLESSPAY_FUNDING_ACCOUNT_NAME')
            ?: 'BOUNDLESS/UseSendra LTD'
        ));
        $bank = trim((string) (
            $_ENV['SENDRA_BOUNDLESSPAY_FUNDING_BANK_NAME']
            ?? getenv('SENDRA_BOUNDLESSPAY_FUNDING_BANK_NAME')
            ?: 'Nombank MFB'
        ));

        return [
            'account_number' => $acct,
            'bank_code' => SendraCentiivRampService::normalizeCentiivBankCode($code),
            'account_name' => $name !== '' ? $name : 'BOUNDLESS/UseSendra LTD',
            'bank_name' => $bank !== '' ? $bank : 'Nombank MFB',
        ];
    }

    /**
     * Size user NGN pay-in for NGN already required on BoundlessPay (quote/payout amount).
     * Stack: BP transfer fee cushion (bps) → deposit fee (bps) → Centiiv flat disburse → Sendra platform bps.
     *
     * @return array{
     *   success: bool,
     *   ngn_on_boundlesspay?: float,
     *   ngn_after_bp_transfer_fee?: float,
     *   transfer_to_boundlesspay_ngn?: float,
     *   bp_transfer_fee_ngn?: float,
     *   centiiv_disburse_fee_ngn?: float,
     *   deposit_fee_ngn?: float,
     *   sendra_fee_ngn?: float,
     *   user_pay_ngn?: float,
     *   transfer_fee_bps?: int,
     *   deposit_fee_bps?: int,
     *   sendra_fee_bps?: int,
     *   error?: string
     * }
     */
    public static function buildCentiivVaUserPayQuote(float $ngnOnBoundlessPay): array
    {
        $ngnOnBoundlessPay = round(max(0.0, $ngnOnBoundlessPay), 2);
        if ($ngnOnBoundlessPay < 100) {
            return ['success' => false, 'error' => 'NGN amount too small'];
        }

        $transferBps = self::transferFeeBps();
        $depositBps = self::depositFeeBps();
        $sendraBps = self::sendraFeeBps();

        // Provision for BP transfer fee % (0 until documented): gross so net on BP = quote NGN.
        $denTransfer = max(1, 10000 - $transferBps);
        $ngnAfterBpTransferFee = round($ngnOnBoundlessPay * 10000 / $denTransfer, 2);
        $bpTransferFeeNgn = round($ngnAfterBpTransferFee - $ngnOnBoundlessPay, 2);

        $denDeposit = max(1, 10000 - $depositBps);
        $transferToBp = round($ngnAfterBpTransferFee * 10000 / $denDeposit, 2);
        $depositFeeNgn = round($transferToBp - $ngnAfterBpTransferFee, 2);
        $centiivFee = SendraCentiivRampService::intermediaryBankDisburseFeeNgn($transferToBp);
        $preSendra = $transferToBp + $centiivFee;
        $userPay = round($preSendra * (10000 + $sendraBps) / 10000, 2);
        $sendraFeeNgn = round($userPay - $preSendra, 2);

        return [
            'success' => true,
            'ngn_on_boundlesspay' => $ngnOnBoundlessPay,
            'ngn_after_bp_transfer_fee' => $ngnAfterBpTransferFee,
            'transfer_to_boundlesspay_ngn' => $transferToBp,
            'bp_transfer_fee_ngn' => $bpTransferFeeNgn,
            'centiiv_disburse_fee_ngn' => $centiivFee,
            'deposit_fee_ngn' => $depositFeeNgn,
            'sendra_fee_ngn' => $sendraFeeNgn,
            'user_pay_ngn' => $userPay,
            'transfer_fee_bps' => $transferBps,
            'deposit_fee_bps' => $depositBps,
            'sendra_fee_bps' => $sendraBps,
            'centiiv_collection_fee_ngn' => 0.0,
        ];
    }

    /**
     * Sendra Centiiv NGN pool → BoundlessPay NGN wallet (Nombank).
     *
     * @return array{success: bool, tracking_id?: string, amount_ngn?: float, account_number?: string, error?: string, raw?: mixed}
     */
    public static function fundBoundlessPayWalletFromCentiiv(
        float $ngnAmount,
        string $trackingId,
        string $narration = 'Sendra BoundlessPay float'
    ): array {
        $ngnAmount = round(max(0.0, $ngnAmount), 2);
        if ($ngnAmount < 100) {
            return ['success' => false, 'error' => 'BoundlessPay funding amount too small'];
        }
        $trackingId = trim($trackingId);
        // Centiiv disbursements require a UUID trackingId.
        if ($trackingId === '' || !preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $trackingId
        )) {
            $trackingId = sprintf(
                '%08x-%04x-%04x-%04x-%012x',
                random_int(0, 0xffffffff),
                random_int(0, 0xffff),
                random_int(0, 0x0fff) | 0x4000,
                random_int(0, 0x3fff) | 0x8000,
                random_int(0, 0xffffffffffff)
            );
        }

        $dest = self::boundlessPayFundingAccount();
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
                'error' => (string) ($res['error'] ?? 'Centiiv→BoundlessPay disburse failed'),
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
     * Open Centiiv NGN virtual account for BoundlessPay corridor funding (all BP rails).
     * After payment, webhook forwards NGN from Sendra Centiiv pool → BoundlessPay NGN wallet.
     *
     * @param array<string, mixed> $meta
     * @return array{success: bool, centiiv_order_id?: ?string, bank?: ?array<string, mixed>, meta?: array<string, mixed>, error?: string, raw?: mixed}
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
            'description' => 'Sendra WhatsApp BoundlessPay funding ' . $waPhone,
            'sender' => [
                'externalId' => SendraCentiivRampService::beneficiaryExternalIdFromWaPhone($waPhone),
                'fullName' => trim((string) ($meta['account_name'] ?? '')) !== ''
                    ? (string) $meta['account_name']
                    : ('Sendra ' . $waPhone),
            ],
            'metadata' => array_merge([
                'source' => 'sendra_whatsapp',
                'user_phone' => $waPhone,
                'sendra_ramp_kind' => 'boundlesspay_funding',
                'payout_rail' => 'boundlesspay',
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
                'kind' => 'boundlesspay_centiiv_va_funding',
                'pay_ngn' => $payNgn,
                'pay_ngn_display' => number_format($payNgn, 2, '.', ','),
            ]),
        ];
    }
}
