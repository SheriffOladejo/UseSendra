<?php

declare(strict_types=1);

namespace AptosV2\Support;

final class StellarBalanceService
{
    public function __construct(private StellarServiceClient $client = new StellarServiceClient())
    {
    }

    /**
     * @return array{USDC: string, USDT: string}|null
     */
    public function fetch(string $stellarAddress): ?array
    {
        $j = $this->client->balance($stellarAddress);
        if (empty($j['success']) || !isset($j['balances']) || !is_array($j['balances'])) {
            error_log('StellarBalanceService: ' . substr((string) ($j['error'] ?? $j['raw'] ?? ''), 0, 300));

            return null;
        }
        $b = $j['balances'];

        // Stellar USDC/USDT use 7 decimal places (stroops). Never round up —
        // number_format(..., 6) turned 15.2443729 into 15.244373 and broke
        // full-balance migration sweeps (HostError Contract #10).
        return [
            'USDC' => self::floorAmountString((string) ($b['USDC'] ?? '0'), 7),
            'USDT' => self::floorAmountString((string) ($b['USDT'] ?? '0'), 7),
        ];
    }

    /**
     * Truncate a decimal amount string to $decimals (floor for positive balances).
     * Avoids float/number_format rounding past the on-chain balance.
     */
    public static function floorAmountString(string $raw, int $decimals = 7): string
    {
        $raw = str_replace(',', '', trim($raw));
        if ($raw === '' || !is_numeric($raw) || !preg_match('/^-?\d+(\.\d+)?$/', $raw)) {
            return '0';
        }
        $negative = str_starts_with($raw, '-');
        if ($negative) {
            $raw = substr($raw, 1);
        }
        if (!str_contains($raw, '.')) {
            return ($negative ? '-' : '') . $raw;
        }
        [$whole, $frac] = explode('.', $raw, 2);
        $frac = substr($frac, 0, max(0, $decimals));
        $frac = rtrim($frac, '0');
        $out = $frac === '' ? $whole : ($whole . '.' . $frac);

        return ($negative ? '-' : '') . ($out === '' ? '0' : $out);
    }
}
