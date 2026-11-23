<?php

declare(strict_types=1);

namespace AptosV2\Support;

/**
 * Kora (Korapay) MoMo corridors — operator slugs from GET /misc/mobile-money.
 */
final class KoraCorridorCatalog
{
    /**
     * @return array<string, array{
     *   name: string,
     *   flag: string,
     *   dial: string,
     *   currency: string,
     *   networks: list<array{code: string, label: string, slug: string, aliases: list<string>}>
     * }>
     */
    public static function countries(): array
    {
        return [
            'GH' => [
                'name' => 'Ghana',
                'flag' => '🇬🇭',
                'dial' => '233',
                'currency' => 'GHS',
                'networks' => [
                    ['code' => 'MTN', 'label' => 'MTN', 'slug' => 'mtn-gh', 'aliases' => ['mtn', 'mtn momo', 'mtn-gh']],
                    ['code' => 'VODAFONE', 'label' => 'Vodafone', 'slug' => 'vodafone-gh', 'aliases' => ['vodafone', 'telecel', 'vodafone-gh']],
                    ['code' => 'AIRTEL', 'label' => 'AirtelTigo', 'slug' => 'airtel-gh', 'aliases' => ['airtel', 'tigo', 'airteltigo', 'airtel-gh', 'tigo-gh']],
                    ['code' => 'TIGO', 'label' => 'Tigo', 'slug' => 'tigo-gh', 'aliases' => ['tigo', 'tigo-gh']],
                ],
            ],
            'KE' => [
                'name' => 'Kenya',
                'flag' => '🇰🇪',
                'dial' => '254',
                'currency' => 'KES',
                'networks' => [
                    ['code' => 'SAFARICOM', 'label' => 'M-Pesa', 'slug' => 'safaricom-ke', 'aliases' => ['mpesa', 'm-pesa', 'safaricom', 'safaricom-ke']],
                    ['code' => 'AIRTEL', 'label' => 'Airtel', 'slug' => 'airtel-ke', 'aliases' => ['airtel', 'airtel-ke']],
                    ['code' => 'EQUITEL', 'label' => 'Equitel', 'slug' => 'equitel-ke', 'aliases' => ['equitel', 'equitel-ke']],
                ],
            ],
            'CI' => [
                'name' => "Côte d'Ivoire",
                'flag' => '🇨🇮',
                'dial' => '225',
                'currency' => 'XOF',
                'networks' => [
                    ['code' => 'MTN', 'label' => 'MTN', 'slug' => 'mtn-ci', 'aliases' => ['mtn', 'mtn-ci']],
                    ['code' => 'ORANGE', 'label' => 'Orange', 'slug' => 'orange-ci', 'aliases' => ['orange', 'orange-ci']],
                    ['code' => 'MOOV', 'label' => 'Moov', 'slug' => 'moov-ci', 'aliases' => ['moov', 'moov-ci']],
                    ['code' => 'WAVE', 'label' => 'Wave', 'slug' => 'wave-ci', 'aliases' => ['wave', 'wave-ci']],
                ],
            ],
            'CM' => [
                'name' => 'Cameroon',
                'flag' => '🇨🇲',
                'dial' => '237',
                'currency' => 'XAF',
                'networks' => [
                    ['code' => 'MTN', 'label' => 'MTN', 'slug' => 'mtn-cm', 'aliases' => ['mtn', 'mtn-cm']],
                    ['code' => 'ORANGE', 'label' => 'Orange', 'slug' => 'orange-cm', 'aliases' => ['orange', 'orange-cm']],
                ],
            ],
            'TZ' => [
                'name' => 'Tanzania',
                'flag' => '🇹🇿',
                'dial' => '255',
                'currency' => 'TZS',
                'networks' => [
                    ['code' => 'VODACOM', 'label' => 'Vodacom', 'slug' => 'vodacom-tz', 'aliases' => ['vodacom', 'mpesa', 'vodacom-tz']],
                    ['code' => 'TIGO', 'label' => 'Tigo', 'slug' => 'tigo-tz', 'aliases' => ['tigo', 'yas', 'tigo-tz']],
                    ['code' => 'AIRTEL', 'label' => 'Airtel', 'slug' => 'airtel-tz', 'aliases' => ['airtel', 'airtel-tz']],
                    ['code' => 'HALOPESA', 'label' => 'Halopesa', 'slug' => 'halopesa-tz', 'aliases' => ['halopesa', 'halopesa-tz']],
                ],
            ],
            'EG' => [
                'name' => 'Egypt',
                'flag' => '🇪🇬',
                'dial' => '20',
                'currency' => 'EGP',
                'networks' => [
                    ['code' => 'VODAFONE', 'label' => 'Vodafone', 'slug' => 'vodafone-eg', 'aliases' => ['vodafone', 'vodafone-eg']],
                    ['code' => 'ORANGE', 'label' => 'Orange', 'slug' => 'orange-eg', 'aliases' => ['orange', 'orange-eg']],
                    ['code' => 'ETISALAT', 'label' => 'Etisalat', 'slug' => 'etisalat-eg', 'aliases' => ['etisalat', 'etisalat-eg']],
                    ['code' => 'AMAN', 'label' => 'Aman', 'slug' => 'aman-eg', 'aliases' => ['aman', 'aman-eg']],
                ],
            ],
        ];
    }

    public static function isSupportedDial(string $digits): bool
    {
        return self::countryCodeFromPhone($digits) !== null;
    }

    public static function countryCodeFromPhone(string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        // Longer dials first so EG "20" does not steal others.
        $sorted = self::countries();
        uasort($sorted, static fn ($a, $b) => strlen($b['dial']) <=> strlen($a['dial']));
        foreach ($sorted as $code => $meta) {
            if (str_starts_with($digits, $meta['dial'])) {
                return $code;
            }
        }

        return null;
    }

    /**
     * @return array{code: string, name: string, flag: string, dial: string, currency: string, networks: list<array{code: string, label: string, slug: string, aliases: list<string>}>}|null
     */
    public static function resolveCountryFromPhone(string $phone): ?array
    {
        $code = self::countryCodeFromPhone($phone);
        if ($code === null) {
            return null;
        }

        return self::countryMeta($code);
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

    /**
     * @return list<array{code: string, label: string, slug: string, aliases: list<string>}>
     */
    public static function networksForCountry(string $countryCode): array
    {
        return self::countries()[strtoupper($countryCode)]['networks'] ?? [];
    }

    /** @return array<string, string> buttonId => label */
    public static function networkButtons(string $countryCode): array
    {
        $buttons = [];
        foreach (self::networksForCountry($countryCode) as $net) {
            $buttons['sell_kora_net_' . strtolower($net['code'])] = $net['label'];
        }

        return $buttons;
    }

    /** @return array<string, string> buttonId => network code */
    public static function networkButtonMap(string $countryCode): array
    {
        $map = [];
        foreach (self::networksForCountry($countryCode) as $net) {
            $map['sell_kora_net_' . strtolower($net['code'])] = $net['code'];
        }

        return $map;
    }

    public static function resolveNetworkCode(string $countryCode, string $raw): ?string
    {
        $rawLower = strtolower(trim($raw));
        $rawUpper = strtoupper(trim($raw));
        if ($rawLower === '') {
            return null;
        }

        foreach (self::networksForCountry($countryCode) as $net) {
            $btnId = 'sell_kora_net_' . strtolower($net['code']);
            if ($rawUpper === $net['code'] || $rawLower === $btnId || $rawLower === $net['slug']) {
                return $net['code'];
            }
            foreach ($net['aliases'] as $alias) {
                if ($rawLower === $alias) {
                    return $net['code'];
                }
            }
            if (str_contains($rawLower, strtolower($net['label']))) {
                return $net['code'];
            }
        }

        return null;
    }

    public static function operatorSlug(string $countryCode, string $networkCode): ?string
    {
        $networkCode = strtoupper($networkCode);
        foreach (self::networksForCountry($countryCode) as $net) {
            if ($net['code'] === $networkCode) {
                return $net['slug'];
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

        return $code;
    }

    public static function examplePhone(string $countryCode): string
    {
        $meta = self::countryMeta($countryCode);

        return $meta !== null ? ($meta['dial'] . '90123456') : '233241234567';
    }

    public static function currencySymbol(string $currency): string
    {
        return match (strtoupper($currency)) {
            'GHS' => 'GH₵',
            'KES' => 'KSh ',
            'XOF', 'XAF' => 'CFA ',
            'TZS' => 'TSh ',
            'EGP' => 'E£',
            'ZAR' => 'R',
            default => strtoupper($currency) . ' ',
        };
    }
}
