<?php

declare(strict_types=1);

namespace App\Services\Agent;

/**
 * Naira payout amounts are whole naira. Any fractional kobo is rounded up
 * so 15115.43 becomes 15116 and the merchant still receives at least the quote.
 */
final class AgentNairaAmount
{
    public const MAX = '50000000';

    /**
     * @return array{requested: string, amount_ngn: string, rounded_up: bool}|null
     */
    public static function parse(mixed $raw): ?array
    {
        $requested = self::normalizeDecimal($raw);
        if ($requested === null) {
            return null;
        }

        $amount = self::ceilWhole($requested);
        if ($amount === null) {
            return null;
        }
        if (bccomp($amount, '1', 0) < 0 || bccomp($amount, self::MAX, 0) > 0) {
            return null;
        }

        return [
            'requested' => $requested,
            'amount_ngn' => $amount,
            'rounded_up' => bccomp($amount, self::wholePart($requested), 0) > 0
                || self::hasFraction($requested),
        ];
    }

    public static function ceilNgn(mixed $raw): ?string
    {
        $parsed = self::parse($raw);

        return $parsed['amount_ngn'] ?? null;
    }

    public static function display(string $amountNgn): string
    {
        $n = self::ceilNgn($amountNgn) ?? $amountNgn;

        return number_format((float) $n, 0, '.', ',');
    }

    private static function normalizeDecimal(mixed $raw): ?string
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        } elseif (is_float($raw)) {
            if (!is_finite($raw) || $raw <= 0) {
                return null;
            }
            $raw = rtrim(rtrim(sprintf('%.8F', $raw), '0'), '.');
        } elseif (!is_string($raw)) {
            return null;
        }

        $raw = trim($raw);
        $raw = str_replace(['₦', 'NGN', 'ngn', 'naira', 'Naira', ',', ' '], '', $raw);
        if ($raw === '' || !preg_match('/^\d+(\.\d+)?$/', $raw)) {
            return null;
        }

        [$whole, $frac] = array_pad(explode('.', $raw, 2), 2, '');
        $whole = ltrim($whole, '0');
        if ($whole === '') {
            $whole = '0';
        }
        $frac = rtrim($frac, '0');

        return $frac === '' ? $whole : $whole . '.' . $frac;
    }

    private static function ceilWhole(string $requested): ?string
    {
        if (!self::hasFraction($requested)) {
            return self::wholePart($requested);
        }

        return bcadd(self::wholePart($requested), '1', 0);
    }

    private static function wholePart(string $requested): string
    {
        $parts = explode('.', $requested, 2);
        $whole = ltrim($parts[0], '0');

        return $whole === '' ? '0' : $whole;
    }

    private static function hasFraction(string $requested): bool
    {
        if (!str_contains($requested, '.')) {
            return false;
        }
        $frac = explode('.', $requested, 2)[1] ?? '';

        return $frac !== '' && trim($frac, '0') !== '';
    }
}
