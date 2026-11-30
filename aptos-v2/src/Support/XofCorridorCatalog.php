<?php

declare(strict_types=1);

namespace AptosV2\Support;

/**
 * BoundlessPay-supported XOF MoMo corridors and institution options.
 *
 * BoundlessPay does not publish an institutions API — these codes are the
 * sandbox-proven / market-standard values we send as `institution`.
 */
final class XofCorridorCatalog
{
    /**
     * @return array<string, array{
     *   name: string,
     *   flag: string,
     *   dial: string,
     *   currency: string,
     *   transfer_method: string,
     *   networks: list<array{code: string, label: string, aliases: list<string>}>
     * }>
     */
    public static function countries(): array
    {
        return [
            'BJ' => [
                'name' => 'Benin',
                'flag' => '🇧🇯',
                'dial' => '229',
                'currency' => 'XOF',
                'transfer_method' => 'mobile_money:XOF',
                'networks' => [
                    // Do not alias bare "momo" → MTN (generic MoMo guess must still ask network).
                    ['code' => 'MTN', 'label' => 'MTN', 'aliases' => ['mtn', 'mtn momo']],
                    ['code' => 'MOOV', 'label' => 'Moov', 'aliases' => ['moov', 'flooz', 'moov momo']],
                ],
            ],
            'TG' => [
                'name' => 'Togo',
                'flag' => '🇹🇬',
                'dial' => '228',
                'currency' => 'XOF',
                'transfer_method' => 'mobile_money:XOF',
                'networks' => [
                    ['code' => 'TMONEY', 'label' => 'TMoney', 'aliases' => ['tmoney', 't-money', 'togocom', 'tmoney momo']],
                    ['code' => 'MOOV', 'label' => 'Moov', 'aliases' => ['moov', 'flooz', 'moov momo']],
                    ['code' => 'MIXX', 'label' => 'Mixx by Yas', 'aliases' => ['mixx', 'miix', 'yas', 'mixx by yas', 'mixx momo', 'yas momo']],
                ],
            ],
            'CI' => [
                'name' => "Côte d'Ivoire",
                'flag' => '🇨🇮',
                'dial' => '225',
                'currency' => 'XOF',
                'transfer_method' => 'mobile_money:XOF',
                'networks' => [
                    ['code' => 'MTN', 'label' => 'MTN', 'aliases' => ['mtn', 'mtn momo']],
                    ['code' => 'ORANGE', 'label' => 'Orange', 'aliases' => ['orange', 'orange momo', 'orange money']],
                    ['code' => 'MOOV', 'label' => 'Moov', 'aliases' => ['moov', 'flooz', 'moov momo']],
                    ['code' => 'WAVE', 'label' => 'Wave', 'aliases' => ['wave', 'wave momo']],
                ],
            ],
            'SN' => [
                'name' => 'Senegal',
                'flag' => '🇸🇳',
                'dial' => '221',
                'currency' => 'XOF',
                'transfer_method' => 'mobile_money:XOF',
                'networks' => [
                    ['code' => 'ORANGE', 'label' => 'Orange', 'aliases' => ['orange', 'orange momo', 'orange money']],
                    ['code' => 'WAVE', 'label' => 'Wave', 'aliases' => ['wave', 'wave momo']],
                    ['code' => 'FREE', 'label' => 'Free Money', 'aliases' => ['free', 'freemoney', 'free money']],
                    ['code' => 'MTN', 'label' => 'MTN', 'aliases' => ['mtn', 'mtn momo']],
                ],
            ],
            'ML' => [
                'name' => 'Mali',
                'flag' => '🇲🇱',
                'dial' => '223',
                'currency' => 'XOF',
                'transfer_method' => 'mobile_money:XOF',
                'networks' => [
                    ['code' => 'ORANGE', 'label' => 'Orange', 'aliases' => ['orange', 'orange momo', 'orange money']],
                    ['code' => 'MOOV', 'label' => 'Moov', 'aliases' => ['moov', 'flooz', 'moov momo']],
                    ['code' => 'WAVE', 'label' => 'Wave', 'aliases' => ['wave', 'wave momo']],
                ],
            ],
        ];
    }

    /**
     * Dial-code prefixes currently supported for BoundlessPay XOF MoMo.
     *
     * @return list<string>
     */
    public static function dialCodes(): array
    {
        $out = [];
        foreach (self::countries() as $meta) {
            $out[] = $meta['dial'];
        }

        return $out;
    }

    public static function isSupportedDial(string $digits): bool
    {
        $digits = preg_replace('/\D/', '', $digits) ?? '';
        foreach (self::dialCodes() as $dial) {
            if (str_starts_with($digits, $dial)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{code: string, name: string, flag: string, dial: string, currency: string, transfer_method: string, networks: list<array{code: string, label: string, aliases: list<string>}>}|null
     */
    public static function resolveCountryFromPhone(string $phone): ?array
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        // Prefer longer dial matches if ever needed; current set is unique 3-digit.
        foreach (self::countries() as $code => $meta) {
            if (str_starts_with($digits, $meta['dial'])) {
                return ['code' => $code] + $meta;
            }
        }

        return null;
    }

    public static function countryCodeFromPhone(string $phone): ?string
    {
        $resolved = self::resolveCountryFromPhone($phone);

        return $resolved['code'] ?? null;
    }

    /**
     * @return list<array{code: string, label: string, aliases: list<string>}>
     */
    public static function networksForCountry(string $countryCode): array
    {
        $countryCode = strtoupper($countryCode);
        $countries = self::countries();

        return $countries[$countryCode]['networks'] ?? [];
    }

    /**
     * WhatsApp button id => label for a country.
     *
     * @return array<string, string>
     */
    public static function networkButtons(string $countryCode): array
    {
        $buttons = [];
        foreach (self::networksForCountry($countryCode) as $net) {
            $id = 'sell_xof_net_' . strtolower($net['code']);
            $buttons[$id] = $net['label'];
        }

        return $buttons;
    }

    /**
     * WhatsApp button id => institution code.
     *
     * @return array<string, string>
     */
    public static function networkButtonMap(string $countryCode): array
    {
        $map = [];
        foreach (self::networksForCountry($countryCode) as $net) {
            $id = 'sell_xof_net_' . strtolower($net['code']);
            $map[$id] = $net['code'];
        }

        return $map;
    }

    public static function resolveNetworkCode(string $countryCode, string $raw): ?string
    {
        $rawLower = strtolower(trim($raw));
        $rawUpper = strtoupper(trim($raw));
        if ($rawLower === '' ) {
            return null;
        }

        foreach (self::networksForCountry($countryCode) as $net) {
            $btnId = 'sell_xof_net_' . strtolower($net['code']);
            if ($rawUpper === $net['code'] || $rawLower === $btnId) {
                return $net['code'];
            }
            foreach ($net['aliases'] as $alias) {
                if ($rawLower === $alias) {
                    return $net['code'];
                }
            }
            // "MTN MoMo" style
            if (str_starts_with($rawLower, strtolower($net['code']) . ' ')) {
                return $net['code'];
            }
            if (str_contains($rawLower, strtolower($net['label']))) {
                return $net['code'];
            }
        }

        // Cross-country aliases still useful when user types a known brand.
        $global = [
            'tmoney' => 'TMONEY', 't-money' => 'TMONEY', 'togocom' => 'TMONEY',
            'mixx' => 'MIXX', 'miix' => 'MIXX', 'yas' => 'MIXX',
            'moov' => 'MOOV', 'flooz' => 'MOOV',
            'mtn' => 'MTN', 'momo' => 'MTN',
            'orange' => 'ORANGE',
            'wave' => 'WAVE',
            'free' => 'FREE', 'freemoney' => 'FREE',
        ];
        if (isset($global[$rawLower])) {
            $candidate = $global[$rawLower];
            foreach (self::networksForCountry($countryCode) as $net) {
                if ($net['code'] === $candidate) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    public static function networkDisplayName(string $code): string
    {
        $code = strtoupper($code);
        foreach (self::countries() as $meta) {
            foreach ($meta['networks'] as $net) {
                if ($net['code'] === $code) {
                    return $net['label'];
                }
            }
        }

        return match ($code) {
            'TMONEY' => 'TMoney',
            'MIXX', 'YAS' => 'Mixx by Yas',
            'MOOV' => 'Moov',
            'MTN' => 'MTN',
            'ORANGE' => 'Orange',
            'WAVE' => 'Wave',
            'FREE' => 'Free Money',
            default => $code,
        };
    }

    public static function countryMeta(string $countryCode): ?array
    {
        $countryCode = strtoupper($countryCode);
        $countries = self::countries();
        if (!isset($countries[$countryCode])) {
            return null;
        }

        return ['code' => $countryCode] + $countries[$countryCode];
    }

    public static function examplePhone(string $countryCode): string
    {
        $meta = self::countryMeta($countryCode);
        if ($meta === null) {
            return '22890123456';
        }

        return $meta['dial'] . '90123456';
    }
}
