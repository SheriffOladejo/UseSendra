<?php

declare(strict_types=1);

namespace AptosV2\Support;

use App\Services\SendraKoraApiClient;

/**
 * Kora bank-account catalogs (ZAR / KES / GHS).
 *
 * Ghana MoMo stays on {@see KoraCorridorCatalog} (phone dials).
 * Sourced from GET /misc/banks?countryCode={ZA|KE|GH} (cached).
 */
final class KoraBankCatalog
{
    private const CACHE_TTL_SEC = 86400;

    /** @var array<string, list<array{name: string, slug: string, code: string, aliases: list<string>, country: string, currency: string}>> */
    private static array $cached = [];

    /** @var array<string, array{currency: string, flag: string, name: string, example_prompt: string, dial?: string}> */
    private const COUNTRIES = [
        'ZA' => [
            'currency' => 'ZAR',
            'flag' => '🇿🇦',
            'name' => 'South Africa',
            'example_prompt' => 'send 500 zar to 1234567890 Absa',
            'dial' => '27',
        ],
        'KE' => [
            'currency' => 'KES',
            'flag' => '🇰🇪',
            'name' => 'Kenya',
            'example_prompt' => 'send 1000 kes to 1234567890 Equity',
            'dial' => '254',
        ],
        'GH' => [
            'currency' => 'GHS',
            'flag' => '🇬🇭',
            'name' => 'Ghana',
            'example_prompt' => 'send 50 ghs to 1234567890 Absa',
            'dial' => '233',
        ],
    ];

    /** @return list<string> */
    public static function supportedCountries(): array
    {
        return array_keys(self::COUNTRIES);
    }

    public static function countryFromCurrency(string $currency): ?string
    {
        $currency = strtoupper(trim($currency));
        foreach (self::COUNTRIES as $cc => $meta) {
            if ($meta['currency'] === $currency) {
                return $cc;
            }
        }

        return null;
    }

    public static function currencyForCountry(string $countryCode): ?string
    {
        $countryCode = strtoupper(trim($countryCode));

        return self::COUNTRIES[$countryCode]['currency'] ?? null;
    }

    /**
     * @return array{currency: string, flag: string, name: string, example_prompt: string, dial?: string}|null
     */
    public static function countryMeta(string $countryCode): ?array
    {
        $countryCode = strtoupper(trim($countryCode));

        return self::COUNTRIES[$countryCode] ?? null;
    }

    /**
     * @return list<array{name: string, slug: string, code: string, aliases: list<string>, country: string, currency: string}>
     */
    public static function banks(string $countryCode): array
    {
        $countryCode = strtoupper(trim($countryCode));
        if (!isset(self::COUNTRIES[$countryCode])) {
            return [];
        }
        if (isset(self::$cached[$countryCode])) {
            return self::$cached[$countryCode];
        }

        $file = self::cacheFile($countryCode);
        if (is_readable($file) && (time() - (int) filemtime($file)) < self::CACHE_TTL_SEC) {
            $decoded = json_decode((string) file_get_contents($file), true);
            if (is_array($decoded) && $decoded !== []) {
                self::$cached[$countryCode] = self::normalizeList($decoded, $countryCode);

                return self::$cached[$countryCode];
            }
        }

        $fetched = self::fetchFromKora($countryCode);
        if ($fetched !== []) {
            @file_put_contents($file, json_encode($fetched, JSON_UNESCAPED_UNICODE));
            self::$cached[$countryCode] = $fetched;

            return self::$cached[$countryCode];
        }

        self::$cached[$countryCode] = self::normalizeList(self::fallbackBanks($countryCode), $countryCode);

        return self::$cached[$countryCode];
    }

    /**
     * @return array{name: string, slug: string, code: string, aliases: list<string>, country: string, currency: string}|null
     */
    public static function resolve(string $countryCode, string $guess): ?array
    {
        $guess = trim($guess);
        if ($guess === '') {
            return null;
        }

        $lower = strtolower($guess);
        $compact = preg_replace('/[^a-z0-9]+/', '', $lower) ?? $lower;

        foreach (self::banks($countryCode) as $bank) {
            $candidates = array_merge(
                [$bank['name'], $bank['slug'], $bank['code']],
                $bank['aliases']
            );
            foreach ($candidates as $cand) {
                $cLower = strtolower((string) $cand);
                $cCompact = preg_replace('/[^a-z0-9]+/', '', $cLower) ?? $cLower;
                if ($lower === $cLower || $compact === $cCompact) {
                    return $bank;
                }
            }
        }

        $sorted = self::banks($countryCode);
        usort($sorted, static fn ($a, $b) => strlen($b['name']) <=> strlen($a['name']));
        foreach ($sorted as $bank) {
            $nameCompact = preg_replace('/[^a-z0-9]+/', '', strtolower($bank['name'])) ?? '';
            $slugCompact = preg_replace('/[^a-z0-9]+/', '', strtolower($bank['slug'])) ?? '';
            if (
                ($nameCompact !== '' && (str_contains($compact, $nameCompact) || str_contains($nameCompact, $compact)))
                || ($slugCompact !== '' && (str_contains($compact, $slugCompact) || str_contains($slugCompact, $compact)))
            ) {
                return $bank;
            }
            foreach ($bank['aliases'] as $alias) {
                $aCompact = preg_replace('/[^a-z0-9]+/', '', strtolower($alias)) ?? '';
                if ($aCompact !== '' && (str_contains($compact, $aCompact) || str_contains($aCompact, $compact))) {
                    return $bank;
                }
            }
        }

        return null;
    }

    /** True when account looks like a MoMo MSISDN for that country (use MoMo rail, not bank). */
    public static function looksLikeMomoPhone(string $account, string $countryCode): bool
    {
        $digits = preg_replace('/\D/', '', $account) ?? '';
        $meta = self::countryMeta($countryCode);
        $dial = (string) ($meta['dial'] ?? '');
        if ($dial !== '' && str_starts_with($digits, $dial) && strlen($digits) >= strlen($dial) + 7) {
            return true;
        }
        // Local KE/GH mobiles often start with 07… (10–12 digits) — treat as MoMo when short.
        if (in_array(strtoupper($countryCode), ['KE', 'GH'], true)
            && preg_match('/^0[17]\d{7,10}$/', $digits) === 1
        ) {
            return true;
        }

        return false;
    }

    /** @return list<string> */
    public static function exampleBankNames(string $countryCode, int $limit = 6): array
    {
        $names = [];
        foreach (self::banks($countryCode) as $bank) {
            $names[] = $bank['name'];
            if (count($names) >= $limit) {
                break;
            }
        }

        return $names;
    }

    public static function examplePrompt(string $countryCode): string
    {
        return self::COUNTRIES[strtoupper($countryCode)]['example_prompt']
            ?? 'send 500 zar to 1234567890 Absa';
    }

    /**
     * @return list<array{name: string, slug: string, code: string, aliases: list<string>, country: string, currency: string}>
     */
    private static function fetchFromKora(string $countryCode): array
    {
        if (!SendraKoraApiClient::isConfigured()) {
            return [];
        }
        $res = SendraKoraApiClient::listBanks($countryCode);
        if (empty($res['success']) || !is_array($res['data'] ?? null)) {
            return [];
        }
        $list = $res['data']['data'] ?? $res['data'];
        if (!is_array($list)) {
            return [];
        }

        return self::normalizeList($list, $countryCode);
    }

    /**
     * @param list<mixed> $raw
     * @return list<array{name: string, slug: string, code: string, aliases: list<string>, country: string, currency: string}>
     */
    private static function normalizeList(array $raw, string $countryCode): array
    {
        $currency = self::currencyForCountry($countryCode) ?? '';
        $suffix = '-' . strtolower($countryCode);
        $out = [];
        foreach ($raw as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            $slug = trim((string) ($row['slug'] ?? ''));
            $code = trim((string) ($row['code'] ?? ''));
            if ($name === '' || $code === '') {
                continue;
            }
            $aliases = self::aliasesFor($name, $slug, $countryCode);
            if (isset($row['aliases']) && is_array($row['aliases'])) {
                foreach ($row['aliases'] as $a) {
                    if (is_string($a) && trim($a) !== '') {
                        $aliases[] = strtolower(trim($a));
                    }
                }
            }
            $out[] = [
                'name' => $name,
                'slug' => $slug !== '' ? $slug : strtolower(preg_replace('/\s+/', '-', $name) ?? $name) . $suffix,
                'code' => $code,
                'aliases' => array_values(array_unique($aliases)),
                'country' => $countryCode,
                'currency' => $currency,
            ];
        }

        return $out;
    }

    /** @return list<string> */
    private static function aliasesFor(string $name, string $slug, string $countryCode): array
    {
        $cc = strtolower($countryCode);
        $aliases = [strtolower($name)];
        if ($slug !== '') {
            $aliases[] = strtolower($slug);
            $aliases[] = strtolower(str_replace('-' . $cc, '', $slug));
        }
        $base = strtolower(preg_replace('/\s+bank(\s+kenya)?$/i', '', $name) ?? $name);
        if ($base !== '' && $base !== strtolower($name)) {
            $aliases[] = $base;
        }

        $map = [
            'absa' => ['absa bank'],
            'fnb' => ['first national bank', 'first national'],
            'nedbank' => ['ned bank'],
            'capitec' => ['capitec bank'],
            'standard bank' => ['stanbic', 'standard'],
            'tymebank' => ['tyme', 'tyme bank'],
            'discovery bank' => ['discovery'],
            'investec' => ['investec bank'],
            'african bank' => ['african'],
            'access bank' => ['access'],
            'equity' => ['equity bank', 'equitybank'],
            'kcb' => ['kcb bank', 'kenya commercial bank'],
            'co-operative' => ['cooperative', 'coop bank', 'co-op', 'coop'],
            'ncba' => ['ncba bank'],
            'ecobank' => ['eco bank', 'eco-bank'],
            'gtbank' => ['gt bank', 'guaranty trust'],
            'calbank' => ['cal bank', 'cal'],
            'zenith' => ['zenith bank'],
        ];
        foreach ($map as $key => $extra) {
            if (str_contains(strtolower($name), $key) || str_contains(strtolower($slug), str_replace(' ', '-', $key))) {
                foreach ($extra as $e) {
                    $aliases[] = $e;
                }
            }
        }

        return $aliases;
    }

    /**
     * @return list<array{name: string, slug: string, code: string}>
     */
    private static function fallbackBanks(string $countryCode): array
    {
        return match (strtoupper($countryCode)) {
            'ZA' => [
                ['name' => 'ABSA', 'slug' => 'absa-za', 'code' => '632005'],
                ['name' => 'Capitec Bank', 'slug' => 'capitec-bank-za', 'code' => '470010'],
                ['name' => 'FNB', 'slug' => 'fnb-za', 'code' => '250655'],
                ['name' => 'Nedbank', 'slug' => 'nedbank-za', 'code' => '198765'],
                ['name' => 'Standard Bank', 'slug' => 'standard-bank-za', 'code' => '051001'],
                ['name' => 'TymeBank', 'slug' => 'tymeBank-za', 'code' => '678910'],
            ],
            'KE' => [
                ['name' => 'Equity Bank', 'slug' => 'equity-bank-ke', 'code' => '0068'],
                ['name' => 'KCB Bank Kenya', 'slug' => 'kcb-ke', 'code' => '0001'],
                ['name' => 'ABSA Bank Kenya', 'slug' => 'absa-ke', 'code' => '0003'],
                ['name' => 'Co-operative Bank', 'slug' => 'co-operative-bank-ke', 'code' => '0011'],
                ['name' => 'NCBA Bank', 'slug' => 'ncba-ke', 'code' => '0007'],
                ['name' => 'Stanbic Bank', 'slug' => 'stanbic-ke', 'code' => '0031'],
            ],
            'GH' => [
                ['name' => 'ABSA', 'slug' => 'absa-gh', 'code' => 'absa-gh'],
                ['name' => 'Access Bank', 'slug' => 'access-bank-gh', 'code' => 'access-bank-gh'],
                ['name' => 'Ecobank', 'slug' => 'ecobank-gh', 'code' => 'ecobank-gh'],
                ['name' => 'GTBank', 'slug' => 'gtbank-gh', 'code' => 'gtbank-gh'],
                ['name' => 'CalBank', 'slug' => 'calbank-gh', 'code' => 'calbank-gh'],
                ['name' => 'Zenith Bank', 'slug' => 'zenith-bank-gh', 'code' => 'zenith-bank-gh'],
            ],
            default => [],
        };
    }

    private static function cacheFile(string $countryCode): string
    {
        return rtrim(sys_get_temp_dir(), '/') . '/sendra_kora_' . strtolower($countryCode) . '_banks.json';
    }
}
