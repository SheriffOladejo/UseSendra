<?php

declare(strict_types=1);

namespace App\Services\Agent;

use AptosV2\Support\StellarAddress;

/**
 * Owner allowlist domains for x402. Payments re-check the live https host.
 */
final class AgentMerchantDomain
{
    public static function looksLikeDomainInput(string $raw): bool
    {
        $raw = trim($raw);
        if ($raw === '' || StellarAddress::isValid($raw)) {
            return false;
        }
        if (preg_match('#^https://#i', $raw)) {
            return true;
        }
        if (preg_match('/^\d{7,15}$/', preg_replace('/\D+/', '', $raw) ?? '')) {
            return false;
        }

        return str_contains($raw, '.') && !str_contains($raw, ' ');
    }

    public static function isStoredDomain(string $stored): bool
    {
        $stored = strtolower(trim($stored));

        return $stored !== ''
            && !StellarAddress::isValid($stored)
            && str_contains($stored, '.')
            && (bool) preg_match('/^[a-z0-9.-]+$/', $stored);
    }

    public static function normalize(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            throw new \InvalidArgumentException('Enter a domain like stellar.org');
        }
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $raw)) {
            $raw = 'https://' . ltrim($raw, '/');
        }
        $parts = parse_url($raw);
        if (!is_array($parts)) {
            throw new \InvalidArgumentException('Enter a domain like stellar.org');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            throw new \InvalidArgumentException('Merchant domains must be https');
        }
        if (!empty($parts['user']) || !empty($parts['pass'])) {
            throw new \InvalidArgumentException('Merchant domain must not include credentials');
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $host = rtrim($host, '.');
        if ($host === '') {
            throw new \InvalidArgumentException('Enter a domain like stellar.org');
        }
        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                $host = strtolower($ascii);
            }
        }
        if (filter_var($host, FILTER_VALIDATE_IP) || !str_contains($host, '.')) {
            throw new \InvalidArgumentException('Enter a public domain like stellar.org');
        }
        if (
            $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $host)
        ) {
            throw new \InvalidArgumentException('Enter a public domain like stellar.org');
        }
        if (strlen($host) > 253) {
            throw new \InvalidArgumentException('Domain is too long');
        }

        return $host;
    }

    public static function hostFromHttpsUrl(string $url): string
    {
        return self::normalize($url);
    }

    public static function hostMatches(string $requestHost, string $approvedDomain): bool
    {
        $requestHost = strtolower(rtrim(trim($requestHost), '.'));
        $approvedDomain = strtolower(rtrim(trim($approvedDomain), '.'));
        if ($requestHost === '' || $approvedDomain === '') {
            return false;
        }

        return $requestHost === $approvedDomain
            || str_ends_with($requestHost, '.' . $approvedDomain);
    }

    public static function assertResolvablePublic(string $domain): void
    {
        (new AgentX402Client())->assertPublicHttpsUrl('https://' . $domain . '/');
    }
}
