<?php

declare(strict_types=1);

namespace App\Services\Agent;

use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarPasskeyUrls;

/**
 * HTTP x402 client: fetch a 402 quote, retry with PAYMENT-SIGNATURE.
 * Server-side fetches are https-only and refuse private/internal hosts.
 */
final class AgentX402Client
{
    public const MAX_BODY_BYTES = 65536;
    public const MAX_STORED_BODY = 24000;

    /**
     * @return array<string, mixed>
     */
    public function fetchQuote(string $url): array
    {
        $url = $this->assertPublicHttpsUrl($url);
        $res = $this->request('GET', $url);
        if ($res['status'] === 200) {
            return [
                'kind' => 'already_unlocked',
                'http_status' => 200,
                'resource' => $url,
                'body' => $this->clipBody($res['body']),
                'content_type' => $res['content_type'],
            ];
        }
        if ($res['status'] !== 402) {
            throw new \InvalidArgumentException(
                'Resource did not return HTTP 402 (got ' . $res['status'] . ')'
            );
        }

        $decoded = $this->decodePaymentRequired($res);
        if ($decoded === null) {
            throw new \InvalidArgumentException('402 response is missing a payment quote');
        }

        return $this->presentQuote($url, $decoded);
    }

    /**
     * @param array<string, mixed> $quote
     * @return array<string, mixed>
     */
    public function settle(string $url, array $quote, string $signedTransaction, ?string $payer = null): array
    {
        $url = $this->assertPublicHttpsUrl($url);
        $signedTransaction = trim($signedTransaction);
        if ($signedTransaction === '' || !preg_match('#^[A-Za-z0-9+/=]+$#', $signedTransaction)) {
            throw new \InvalidArgumentException('signed transaction XDR is required');
        }

        $accepted = is_array($quote['accepted'] ?? null) ? $quote['accepted'] : [];
        $resourceObj = is_array($quote['resource_obj'] ?? null) ? $quote['resource_obj'] : [];
        $resourceObj['url'] = $url;
        $payload = [
            'x402Version' => 2,
            'resource' => $resourceObj,
            'accepted' => $accepted,
            'payload' => [
                'transaction' => $signedTransaction,
            ],
        ];
        if ($payer !== null && $payer !== '') {
            $payload['payload']['payer'] = $payer;
        }

        $header = base64_encode(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $res = $this->request('GET', $url, [
            'PAYMENT-SIGNATURE: ' . $header,
            'Accept: application/json, text/plain, */*',
        ]);

        $settlement = $this->decodePaymentResponse($res['headers']);
        $ok = $res['status'] >= 200 && $res['status'] < 300;
        if (!$ok) {
            $err = $settlement['errorReason'] ?? $settlement['error'] ?? null;
            $snippet = mb_substr(trim($res['body']), 0, 400);

            throw new \RuntimeException(
                'x402 settle failed HTTP ' . $res['status']
                . ($err ? ': ' . $err : '')
                . ($snippet !== '' ? ' — ' . $snippet : '')
            );
        }

        $txHash = (string) ($settlement['transaction'] ?? $settlement['txHash'] ?? '');

        return [
            'success' => true,
            'http_status' => $res['status'],
            'tx_hash' => $txHash,
            'payer' => $settlement['payer'] ?? $payer,
            'network' => $settlement['network'] ?? ($quote['network'] ?? null),
            'settlement' => $settlement,
            'body' => $this->clipBody($res['body']),
            'content_type' => $res['content_type'],
            'explorer_url' => $txHash !== ''
                ? 'https://stellar.expert/explorer/public/tx/' . $txHash
                : null,
        ];
    }

    public function assertPublicHttpsUrl(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            throw new \InvalidArgumentException('x402 resource URL must be https');
        }
        if (!empty($parts['user']) || !empty($parts['pass'])) {
            throw new \InvalidArgumentException('x402 resource URL must not include credentials');
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
            throw new \InvalidArgumentException('x402 resource host is not allowed');
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $this->assertPublicIp($host);
        } else {
            $records = @dns_get_record($host, DNS_A + DNS_AAAA) ?: [];
            $ips = [];
            foreach ($records as $rec) {
                if (!empty($rec['ip'])) {
                    $ips[] = (string) $rec['ip'];
                }
                if (!empty($rec['ipv6'])) {
                    $ips[] = (string) $rec['ipv6'];
                }
            }
            if ($ips === []) {
                $fallback = gethostbynamel($host) ?: [];
                $ips = $fallback;
            }
            if ($ips === []) {
                throw new \InvalidArgumentException('Could not resolve x402 resource host');
            }
            foreach ($ips as $ip) {
                $this->assertPublicIp($ip);
            }
        }

        return $url;
    }

    /**
     * @param array<string, mixed> $decoded
     * @return array<string, mixed>
     */
    private function presentQuote(string $url, array $decoded): array
    {
        $version = (int) ($decoded['x402Version'] ?? $decoded['x402_version'] ?? 0);
        $accepts = is_array($decoded['accepts'] ?? null) ? $decoded['accepts'] : [];
        $resourceObj = is_array($decoded['resource'] ?? null) ? $decoded['resource'] : ['url' => $url];
        // Keep the URL the client actually requested. Some sellers advertise a
        // canonical resource.url that drops the query string required to unlock.
        $resourceObj['url'] = $url;

        $stellar = $this->pickStellarAccept($accepts);
        if ($version >= 2 && $stellar !== null) {
            $stroops = (string) ($stellar['amount'] ?? '');
            $amount = AgentAmount::fromStroops($stroops);
            if ($amount === null) {
                throw new \InvalidArgumentException('Stellar x402 amount is invalid');
            }
            $payTo = StellarAddress::normalize((string) ($stellar['payTo'] ?? $stellar['pay_to'] ?? ''));
            if ($payTo === '' || !StellarAddress::isValid($payTo)) {
                throw new \InvalidArgumentException('Stellar x402 payTo is invalid');
            }
            $asset = trim((string) ($stellar['asset'] ?? ''));
            $usdc = (string) (StellarPasskeyUrls::clientConfig()['usdcSac'] ?? '');
            if ($usdc !== '' && strtoupper($asset) !== strtoupper($usdc)) {
                throw new \InvalidArgumentException('Sendra x402 currently pays Stellar USDC only');
            }
            $network = (string) ($stellar['network'] ?? '');
            $want = $this->expectedNetwork();
            if ($network !== '' && $network !== $want) {
                throw new \InvalidArgumentException('x402 network ' . $network . ' does not match ' . $want);
            }

            return [
                'kind' => 'stellar_v2',
                'http_status' => 402,
                'x402Version' => 2,
                'resource' => $url,
                'host' => AgentMerchantDomain::hostFromHttpsUrl($url),
                'resource_obj' => $resourceObj,
                'amount' => $amount,
                'amount_stroops' => $stroops,
                'pay_to' => $payTo,
                'asset' => $asset !== '' ? $asset : $usdc,
                'network' => $network !== '' ? $network : $want,
                'scheme' => (string) ($stellar['scheme'] ?? 'exact'),
                'maxTimeoutSeconds' => (int) ($stellar['maxTimeoutSeconds'] ?? 60),
                'accepted' => $stellar,
                'raw' => $decoded,
            ];
        }

        $first = is_array($accepts[0] ?? null) ? $accepts[0] : [];
        $payTo = trim((string) ($first['payTo'] ?? $first['pay_to'] ?? $decoded['payTo'] ?? ''));
        $amountRaw = $first['maxAmountRequired'] ?? $first['amount'] ?? $decoded['amount'] ?? null;
        $amount = AgentAmount::normalize(is_numeric($amountRaw) || is_string($amountRaw) ? (string) $amountRaw : null);

        return [
            'kind' => $version === 1 ? 'sendra_v1' : 'legacy',
            'http_status' => 402,
            'x402Version' => $version > 0 ? $version : 1,
            'resource' => $url,
            'host' => AgentMerchantDomain::hostFromHttpsUrl($url),
            'resource_obj' => $resourceObj,
            'amount' => $amount,
            'pay_to' => $payTo,
            'asset' => (string) ($first['asset'] ?? 'USDC'),
            'network' => (string) ($first['network'] ?? 'stellar'),
            'accepted' => $first,
            'raw' => $decoded,
        ];
    }

    /**
     * @param list<mixed> $accepts
     * @return array<string, mixed>|null
     */
    private function pickStellarAccept(array $accepts): ?array
    {
        $want = $this->expectedNetwork();
        foreach ($accepts as $row) {
            if (!is_array($row)) {
                continue;
            }
            $scheme = strtolower((string) ($row['scheme'] ?? ''));
            $network = (string) ($row['network'] ?? '');
            if ($scheme !== '' && $scheme !== 'exact') {
                continue;
            }
            if ($network === $want || str_starts_with($network, 'stellar:')) {
                return $row;
            }
        }

        return null;
    }

    private function expectedNetwork(): string
    {
        $cfg = StellarPasskeyUrls::clientConfig();

        return (($cfg['network'] ?? 'PUBLIC') === 'PUBLIC') ? 'stellar:pubnet' : 'stellar:testnet';
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string, content_type: string} $res
     * @return array<string, mixed>|null
     */
    private function decodePaymentRequired(array $res): ?array
    {
        $header = $res['headers']['payment-required']
            ?? $res['headers']['x-payment-required']
            ?? '';
        if ($header !== '') {
            $json = base64_decode($header, true);
            $decoded = is_string($json) ? json_decode($json, true) : null;
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        $body = json_decode($res['body'], true);

        return is_array($body) ? $body : null;
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function decodePaymentResponse(array $headers): array
    {
        $raw = $headers['payment-response'] ?? $headers['x-payment-response'] ?? '';
        if ($raw === '') {
            return [];
        }
        $json = base64_decode($raw, true);
        if (!is_string($json) || $json === '') {
            $json = $raw;
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param list<string> $extraHeaders
     * @return array{status: int, headers: array<string, string>, body: string, content_type: string}
     */
    private function request(string $method, string $url, array $extraHeaders = []): array
    {
        $url = $this->assertPublicHttpsUrl($url);
        $headersOut = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array_merge([
                'Accept: application/json, text/plain, */*',
                'User-Agent: Sendra-x402-client/1.0',
            ], $extraHeaders),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headersOut): int {
                $len = strlen($line);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headersOut[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return $len;
            },
        ]);
        $body = curl_exec($ch);
        $errno = (int) curl_errno($ch);
        $err = $errno ? curl_error($ch) : '';
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        if ($errno !== 0 || !is_string($body)) {
            throw new \RuntimeException('x402 fetch failed: ' . ($err !== '' ? $err : 'empty response'));
        }
        if (strlen($body) > self::MAX_BODY_BYTES) {
            $body = substr($body, 0, self::MAX_BODY_BYTES);
        }

        if (in_array($status, [301, 302, 303, 307, 308], true)) {
            $location = $headersOut['location'] ?? '';
            throw new \InvalidArgumentException(
                'x402 resource redirected; retry with the final https URL'
                . ($location !== '' ? ' (' . $location . ')' : '')
            );
        }

        return [
            'status' => $status,
            'headers' => $headersOut,
            'body' => $body,
            'content_type' => $contentType,
        ];
    }

    private function clipBody(string $body): string
    {
        if (strlen($body) <= self::MAX_STORED_BODY) {
            return $body;
        }

        return substr($body, 0, self::MAX_STORED_BODY);
    }

    private function assertPublicIp(string $ip): void
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new \InvalidArgumentException('x402 resource resolved to an invalid address');
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new \InvalidArgumentException('x402 resource host is not a public address');
        }
    }
}
