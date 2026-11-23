<?php

declare(strict_types=1);

namespace App\Services;

use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;

/**
 * Signed receipt verification tokens + QR payloads for buy/sell receipts.
 *
 * QR encodes https://usesendra.com/verify?t=… so scanners confirm amount/status
 * without trusting a photoshopped image alone.
 */
final class SendraReceiptVerificationService
{
    private const VERSION = 1;

    public static function secret(): string
    {
        $dedicated = trim((string) ($_ENV['SENDRA_RECEIPT_VERIFY_SECRET'] ?? getenv('SENDRA_RECEIPT_VERIFY_SECRET') ?: ''));
        if ($dedicated !== '') {
            return $dedicated;
        }

        return PinConfirmTokenService::secret();
    }

    public static function publicBaseUrl(): string
    {
        $base = trim((string) ($_ENV['SENDRA_PUBLIC_BASE_URL'] ?? getenv('SENDRA_PUBLIC_BASE_URL') ?: ''));
        if ($base === '') {
            $base = 'https://usesendra.com';
        }

        return rtrim($base, '/');
    }

    public static function verifyPageUrl(?string $token = null): string
    {
        $url = self::publicBaseUrl() . '/verify';
        if ($token !== null && $token !== '') {
            $url .= '?t=' . rawurlencode($token);
        }

        return $url;
    }

    /**
     * @param array{
     *   kind: string,
     *   reference: string,
     *   amount_fiat: string,
     *   crypto_label: string,
     *   rate: string,
     *   fee: string,
     *   bank_name: string,
     *   account_name: string,
     *   account_number: string,
     *   completed_at: string,
     *   status?: string
     * } $facts
     */
    public static function issueToken(array $facts): string
    {
        $payload = [
            'v' => self::VERSION,
            'kind' => strtolower(trim((string) ($facts['kind'] ?? 'sell'))) === 'buy' ? 'buy' : 'sell',
            'ref' => self::clip((string) ($facts['reference'] ?? ''), 80),
            'amt' => self::clip((string) ($facts['amount_fiat'] ?? ''), 40),
            'crypto' => self::clip((string) ($facts['crypto_label'] ?? ''), 40),
            'rate' => self::clip((string) ($facts['rate'] ?? ''), 40),
            'fee' => self::clip((string) ($facts['fee'] ?? 'Free'), 24),
            'bank' => self::clip((string) ($facts['bank_name'] ?? ''), 48),
            'name' => self::clip((string) ($facts['account_name'] ?? ''), 48),
            'acct' => self::maskAccount((string) ($facts['account_number'] ?? '')),
            'when' => self::clip((string) ($facts['completed_at'] ?? ''), 40),
            'status' => self::clip((string) ($facts['status'] ?? 'Successful'), 24),
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('Failed to encode receipt verify token');
        }

        $body = self::base64UrlEncode($json);
        $sig = hash_hmac('sha256', $body, self::secret());

        return $body . '.' . substr($sig, 0, 32);
    }

    /**
     * @return ?array{
     *   kind: string,
     *   reference: string,
     *   amount_fiat: string,
     *   crypto_label: string,
     *   rate: string,
     *   fee: string,
     *   bank_name: string,
     *   account_name: string,
     *   account_number: string,
     *   completed_at: string,
     *   status: string
     * }
     */
    public static function verifyToken(string $token): ?array
    {
        $token = trim($token);
        if ($token === '' || !str_contains($token, '.')) {
            return null;
        }

        [$body, $sig] = explode('.', $token, 2);
        if ($body === '' || $sig === '') {
            return null;
        }

        $secret = self::secret();
        if ($secret === '') {
            return null;
        }

        $expected = substr(hash_hmac('sha256', $body, $secret), 0, 32);
        if (!hash_equals($expected, $sig)) {
            return null;
        }

        $json = self::base64UrlDecode($body);
        if ($json === null) {
            return null;
        }

        $data = json_decode($json, true);
        if (!is_array($data) || (int) ($data['v'] ?? 0) !== self::VERSION) {
            return null;
        }

        $kind = strtolower(trim((string) ($data['kind'] ?? '')));
        if ($kind !== 'buy' && $kind !== 'sell') {
            return null;
        }

        return [
            'kind' => $kind,
            'reference' => (string) ($data['ref'] ?? ''),
            'amount_fiat' => (string) ($data['amt'] ?? ''),
            'crypto_label' => (string) ($data['crypto'] ?? ''),
            'rate' => (string) ($data['rate'] ?? ''),
            'fee' => (string) ($data['fee'] ?? ''),
            'bank_name' => (string) ($data['bank'] ?? ''),
            'account_name' => (string) ($data['name'] ?? ''),
            'account_number' => (string) ($data['acct'] ?? ''),
            'completed_at' => (string) ($data['when'] ?? ''),
            'status' => (string) ($data['status'] ?? 'Successful'),
        ];
    }

    /**
     * @param array<string, mixed> $model Receipt display model (buy or sell)
     * @return array{token: string, url: string, qr_png: string, qr_data_uri: string}
     */
    public static function buildForReceiptModel(array $model, string $kind): array
    {
        $kind = strtolower(trim($kind)) === 'buy' ? 'buy' : 'sell';
        $asset = strtoupper(trim((string) (
            $kind === 'buy'
                ? ($model['receive_asset'] ?? 'USDC')
                : ($model['withdraw_asset'] ?? 'USDC')
        )));
        if ($asset === '') {
            $asset = 'USDC';
        }

        $cryptoAmt = $kind === 'buy' ? ($model['receive_amount'] ?? null) : ($model['withdraw_amount'] ?? null);
        $cryptoLabel = is_numeric($cryptoAmt)
            ? self::formatCrypto((float) $cryptoAmt, $asset)
            : trim((string) ($cryptoAmt ?? ('— ' . $asset)));

        $fiatCurrency = SendraCentiivPayoutReceiptFactory::receiptFiatCurrency($model);
        $amt = $model['amount_ngn'] ?? null;
        $amountFiat = is_numeric($amt)
            ? SendraCentiivPayoutReceiptFactory::formatFiatReceiptAmount((float) $amt, $fiatCurrency)
            : trim((string) ($amt ?? '—'));

        $rate = trim((string) ($model['conversion_rate'] ?? ''));
        $rate = self::rateWithAsset($rate, $asset, $amt, $cryptoAmt, $fiatCurrency);

        $fee = SendraCentiivPayoutReceiptFactory::formatTransactionFeeDisplay($model);
        if ($fee === null || $fee === '') {
            $fee = 'Free';
        }

        $ref = trim((string) ($model['display_reference'] ?? ''));
        if ($ref === '') {
            $ref = trim((string) ($model['session_id'] ?? $model['transaction_id'] ?? '—'));
        }

        $when = trim((string) ($model['completed_at'] ?? ''));
        if ($when === '') {
            $when = SendraCentiivPayoutReceiptFactory::formatReceiptNow('j M Y, g:i A T');
        }

        $facts = [
            'kind' => $kind,
            'reference' => $ref,
            'amount_fiat' => $amountFiat,
            'crypto_label' => $cryptoLabel,
            'rate' => $rate,
            'fee' => $fee,
            'bank_name' => trim((string) ($model['bank_name'] ?? '—')),
            'account_name' => trim((string) ($model['account_name'] ?? ($model['recipient'] ?? '—'))),
            'account_number' => trim((string) ($model['account_number'] ?? '—')),
            'completed_at' => $when,
            'status' => trim((string) ($model['status_label'] ?? 'Successful')) ?: 'Successful',
        ];

        $token = self::issueToken($facts);
        // Short code keeps the QR sparse enough to scan from a WhatsApp image on phones.
        $code = self::persistShortCode($facts, $token);
        $url = self::publicBaseUrl() . '/verify?c=' . rawurlencode($code);
        $qrPng = self::renderQrPng($url);
        $dataUri = 'data:image/png;base64,' . base64_encode($qrPng);

        return [
            'token' => $token,
            'code' => $code,
            'url' => $url,
            'qr_png' => $qrPng,
            'qr_data_uri' => $dataUri,
            'facts' => $facts,
        ];
    }

    /**
     * Persist verification facts under a short opaque code for QR scanning.
     *
     * @param array<string, string> $facts
     */
    public static function persistShortCode(array $facts, string $token): string
    {
        $dir = self::shortCodeDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        for ($i = 0; $i < 8; $i++) {
            $code = strtoupper(bin2hex(random_bytes(4))); // 8 hex chars
            $path = $dir . '/' . $code . '.json';
            if (is_file($path)) {
                continue;
            }
            $payload = [
                'v' => self::VERSION,
                'created_at' => gmdate('c'),
                'token' => $token,
                'facts' => $facts,
            ];
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
            if ($json !== false && file_put_contents($path, $json, LOCK_EX) !== false) {
                return $code;
            }
        }

        // Extremely unlikely fallback: use token URL (dense QR).
        return 'T' . substr(hash('sha256', $token), 0, 7);
    }

    /**
     * @return ?array{
     *   kind: string,
     *   reference: string,
     *   amount_fiat: string,
     *   crypto_label: string,
     *   rate: string,
     *   fee: string,
     *   bank_name: string,
     *   account_name: string,
     *   account_number: string,
     *   completed_at: string,
     *   status: string
     * }
     */
    public static function lookupShortCode(string $code): ?array
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        if ($code === '' || strlen($code) > 16) {
            return null;
        }
        $raw = null;
        foreach (self::shortCodeLookupDirs() as $dir) {
            $path = $dir . '/' . $code . '.json';
            if (is_readable($path)) {
                $raw = file_get_contents($path);
                if ($raw !== false) {
                    break;
                }
            }
        }
        if ($raw === null || $raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        if (isset($data['token']) && is_string($data['token'])) {
            $fromToken = self::verifyToken($data['token']);
            if ($fromToken !== null) {
                return $fromToken;
            }
        }
        $facts = $data['facts'] ?? null;
        if (!is_array($facts)) {
            return null;
        }
        $kind = strtolower(trim((string) ($facts['kind'] ?? '')));
        if ($kind !== 'buy' && $kind !== 'sell') {
            return null;
        }

        return [
            'kind' => $kind,
            'reference' => (string) ($facts['reference'] ?? ''),
            'amount_fiat' => (string) ($facts['amount_fiat'] ?? ''),
            'crypto_label' => (string) ($facts['crypto_label'] ?? ''),
            'rate' => (string) ($facts['rate'] ?? ''),
            'fee' => (string) ($facts['fee'] ?? ''),
            'bank_name' => (string) ($facts['bank_name'] ?? ''),
            'account_name' => (string) ($facts['account_name'] ?? ''),
            'account_number' => (string) ($facts['account_number'] ?? ''),
            'completed_at' => (string) ($facts['completed_at'] ?? ''),
            'status' => (string) ($facts['status'] ?? 'Successful'),
        ];
    }

    private static function shortCodeDir(): string
    {
        $override = trim((string) ($_ENV['SENDRA_RECEIPT_VERIFY_DIR'] ?? getenv('SENDRA_RECEIPT_VERIFY_DIR') ?: ''));
        if ($override !== '') {
            return rtrim($override, '/');
        }

        // Wallet hosts /verify in production; keep codes where that process can read them.
        foreach ([
            '/var/www/sendra/wallet/var/receipt_verify',
            dirname(__DIR__, 2) . '/var/receipt_verify',
        ] as $candidate) {
            if (is_dir($candidate) || @mkdir($candidate, 0755, true)) {
                return $candidate;
            }
        }

        return sys_get_temp_dir() . '/sendra_receipt_verify';
    }

    /**
     * @return list<string>
     */
    private static function shortCodeLookupDirs(): array
    {
        $dirs = [self::shortCodeDir()];
        foreach ([
            '/var/www/sendra/wallet/var/receipt_verify',
            '/var/www/sendra/app/var/receipt_verify',
            dirname(__DIR__, 2) . '/var/receipt_verify',
        ] as $d) {
            if (!in_array($d, $dirs, true)) {
                $dirs[] = $d;
            }
        }

        return $dirs;
    }

    public static function renderQrPng(string $data, int $size = 320): string
    {
        $qrCode = new QrCode(
            data: $data,
            errorCorrectionLevel: ErrorCorrectionLevel::High,
            size: $size,
            margin: 12,
        );
        $writer = new PngWriter();

        return $writer->write($qrCode)->getString();
    }

    /**
     * Write QR PNG to a temp file; caller should unlink.
     */
    public static function renderQrToTempFile(string $data, int $size = 320): ?string
    {
        $png = self::renderQrPng($data, $size);
        $path = sys_get_temp_dir() . '/sendra_receipt_qr_' . bin2hex(random_bytes(6)) . '.png';
        if (file_put_contents($path, $png) === false) {
            return null;
        }

        return $path;
    }

    public static function rateWithAsset(
        string $rate,
        string $asset,
        mixed $fiatAmt = null,
        mixed $cryptoAmt = null,
        string $fiatCurrency = 'NGN'
    ): string {
        $rate = trim($rate);
        $asset = strtoupper(trim($asset)) ?: 'USDC';

        if ($rate === '' && is_numeric($fiatAmt) && is_numeric($cryptoAmt) && (float) $cryptoAmt > 0) {
            $symbol = SendraCentiivPayoutReceiptFactory::fiatCurrencySymbol($fiatCurrency);
            $decimals = in_array(strtoupper($fiatCurrency), ['XOF', 'XAF', 'UGX', 'RWF', 'TZS', 'ETB'], true) ? 0 : 2;
            $rate = $symbol . number_format((float) $fiatAmt / (float) $cryptoAmt, $decimals, '.', ',');
        }

        if ($rate === '') {
            return '—';
        }

        if (preg_match('#/\s*[A-Za-z0-9]+$#', $rate)) {
            return $rate;
        }

        return rtrim($rate) . ' / ' . $asset;
    }

    private static function formatCrypto(float $amount, string $asset): string
    {
        $s = rtrim(rtrim(number_format($amount, 6, '.', ''), '0'), '.');

        return ($s !== '' ? $s : '0') . ' ' . $asset;
    }

    private static function maskAccount(string $account): string
    {
        $digits = preg_replace('/\D+/', '', $account) ?? '';
        if (strlen($digits) <= 4) {
            return $digits !== '' ? $digits : '—';
        }

        return str_repeat('•', max(0, strlen($digits) - 4)) . substr($digits, -4);
    }

    private static function clip(string $s, int $max): string
    {
        $s = trim($s);
        if ($s === '') {
            return '—';
        }
        if (function_exists('mb_strlen') && mb_strlen($s) > $max) {
            return mb_substr($s, 0, $max - 1) . '…';
        }
        if (strlen($s) > $max) {
            return substr($s, 0, $max - 1) . '…';
        }

        return $s;
    }

    private static function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        $pad = strlen($value) % 4;
        if ($pad > 0) {
            $value .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode(strtr($value, '-_', '+/'), true);

        return $raw === false ? null : $raw;
    }
}
