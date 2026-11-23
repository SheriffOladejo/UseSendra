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
        string $transferMethod = 'MobileMoney:XOF'
    ): array {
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
        $phone = (string) ($destination['phone'] ?? '');
        if ($phone !== '' && !str_starts_with($phone, '+')) {
            $phone = '+' . ltrim($phone, '+');
        }
        $name = trim((string) ($destination['name'] ?? 'MoMo User'));
        $country = strtoupper((string) ($destination['country'] ?? ''));
        $institution = strtoupper((string) ($destination['institution'] ?? ''));
        $method = (string) ($destination['transfer_method'] ?? 'mobile_money');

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
     * Prefer {@see createBankTransferCheckout()} for one-off XOF funding (temporary VA, no KYC).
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
     * This is the BoundlessPay funding rail for XOF MoMo — no Centiiv pool.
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

        // Probe to learn rate + fee shape.
        $probeNgn = max(10000.0, $targetXof * 3.0);
        $probe = self::quoteXofTransfer('NGN', $destinationCountry, self::decimalAmount($probeNgn), $transferMethod);
        if (empty($probe['success'])) {
            return ['success' => false, 'error' => (string) ($probe['error'] ?? 'probe quote failed'), 'raw' => $probe['raw'] ?? null];
        }

        $probeAmt = (float) ($probe['amount'] ?? $probeNgn);
        $probeFee = (float) ($probe['fee'] ?? 0);
        $probeXof = (float) ($probe['destination_amount'] ?? 0);
        $rate = (float) ($probe['rate'] ?? 0);
        if ($rate <= 0 && $probeAmt > $probeFee && $probeXof > 0) {
            $rate = $probeXof / ($probeAmt - $probeFee);
        }
        if ($rate <= 0) {
            return ['success' => false, 'error' => 'Could not derive XOF rate', 'raw' => $probe['raw'] ?? null];
        }

        // feePct from probe (fee / amount); fall back to flat fee.
        $feePct = $probeAmt > 0 ? ($probeFee / $probeAmt) : 0.0;
        $estimate = ($targetXof / $rate);
        if ($feePct > 0.0001 && $feePct < 0.2) {
            $estimate = $estimate / (1.0 - $feePct);
        } else {
            $estimate = $estimate + $probeFee;
        }
        // Small buffer so we don't undershoot after rounding.
        $estimate *= 1.01;

        $best = null;
        for ($i = 0; $i < 4; $i++) {
            $q = self::quoteXofTransfer('NGN', $destinationCountry, self::decimalAmount($estimate), $transferMethod);
            if (empty($q['success'])) {
                return ['success' => false, 'error' => (string) ($q['error'] ?? 'sizing quote failed'), 'raw' => $q['raw'] ?? null];
            }
            $gotXof = (float) ($q['destination_amount'] ?? 0);
            $best = $q;
            if ($gotXof + 0.5 >= $targetXof) {
                // Close enough or overshoot — if far over, try slightly lower once.
                if ($gotXof > $targetXof * 1.08 && $i < 3) {
                    $estimate *= ($targetXof / max($gotXof, 1e-9));
                    continue;
                }
                break;
            }
            // Undershoot — scale up.
            $estimate *= ($targetXof / max($gotXof, 1e-9)) * 1.005;
        }

        if ($best === null) {
            return ['success' => false, 'error' => 'Could not size NGN for XOF target'];
        }

        return [
            'success' => true,
            'ngn_amount' => (float) ($best['amount'] ?? $estimate),
            'xof_amount' => (float) ($best['destination_amount'] ?? 0),
            'fee' => (float) ($best['fee'] ?? 0),
            'rate' => (float) ($best['rate'] ?? $rate),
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
}
