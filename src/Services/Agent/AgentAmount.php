<?php

declare(strict_types=1);

namespace App\Services\Agent;

/**
 * Stellar USDC/USDT amounts: up to 7 decimal places (1 stroop).
 * Display keeps at least 2 decimals, and more when the quote needs them.
 */
final class AgentAmount
{
    public const DECIMALS = 7;
    public const MAX = '1000000';

    public static function normalize(mixed $raw): ?string
    {
        $parsed = self::parse($raw, false);

        return $parsed;
    }

    public static function display(mixed $raw): string
    {
        return self::parse($raw, true) ?? '0.00';
    }

    public static function add(string $left, string $right): string
    {
        $sum = bcadd(self::display($left), self::display($right), self::DECIMALS);

        return self::display($sum);
    }

    public static function cmp(string $left, string $right): int
    {
        return bccomp(self::display($left), self::display($right), self::DECIMALS);
    }

    public static function equals(mixed $left, mixed $right): bool
    {
        $a = self::parse($left, true);
        $b = self::parse($right, true);

        return $a !== null && $b !== null && bccomp($a, $b, self::DECIMALS) === 0;
    }

    private static function parse(mixed $raw, bool $allowZero): ?string
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        } elseif (is_float($raw)) {
            if (!is_finite($raw)) {
                return null;
            }
            $raw = sprintf('%.7F', $raw);
        } elseif (!is_string($raw)) {
            return null;
        }

        $raw = trim(str_replace([',', ' '], '', $raw));
        if ($raw === '' || !preg_match('/^\d+(\.\d+)?$/', $raw)) {
            return null;
        }

        [$whole, $frac] = array_pad(explode('.', $raw, 2), 2, '');
        if (strlen($frac) > self::DECIMALS) {
            if (rtrim(substr($frac, self::DECIMALS), '0') !== '') {
                return null;
            }
            $frac = substr($frac, 0, self::DECIMALS);
        }

        $whole = ltrim($whole, '0');
        if ($whole === '') {
            $whole = '0';
        }
        $frac = rtrim($frac, '0');
        if (strlen($frac) < 2) {
            $frac = str_pad($frac, 2, '0');
        }

        $out = $whole . '.' . $frac;
        if (!$allowZero && bccomp($out, '0', self::DECIMALS) <= 0) {
            return null;
        }
        if (bccomp($out, self::MAX, self::DECIMALS) > 0) {
            return null;
        }

        return $out;
    }

    public static function fromStroops(mixed $stroops): ?string
    {
        $raw = is_int($stroops) ? (string) $stroops : trim((string) $stroops);
        if ($raw === '' || !preg_match('/^\d+$/', $raw)) {
            return null;
        }

        return self::normalize(bcdiv($raw, '10000000', self::DECIMALS));
    }

    public static function toStroops(string $amount): string
    {
        return bcmul(self::display($amount), '10000000', 0);
    }
}
