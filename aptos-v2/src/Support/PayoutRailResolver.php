<?php

declare(strict_types=1);

namespace AptosV2\Support;

use App\Services\SendraBoundlessPayRampService;
use App\Services\SendraKoraApiClient;

/**
 * Dial/country → payout rail (Kora vs BoundlessPay).
 *
 * Côte d'Ivoire overlaps: SENDRA_CI_PAYOUT_RAIL=kora|boundlesspay (default boundlesspay
 * until fee comparison is done).
 */
final class PayoutRailResolver
{
    public const RAIL_KORA = 'kora';
    public const RAIL_BOUNDLESSPAY = 'boundlesspay';

    /**
     * @return array{
     *   rail: string,
     *   country: string,
     *   fiat: string,
     *   name: string,
     *   flag: string,
     *   dial: string
     * }|null
     */
    public static function resolveFromPhone(string $phone): ?array
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        if ($digits === '') {
            return null;
        }

        $kora = KoraCorridorCatalog::resolveCountryFromPhone($digits);
        $bp = XofCorridorCatalog::resolveCountryFromPhone($digits);

        if ($kora !== null) {
            $country = (string) $kora['code'];
            $rail = self::railForCountry($country);
            if ($rail === self::RAIL_KORA && SendraKoraApiClient::isConfigured()) {
                return self::pack(self::RAIL_KORA, $kora);
            }
            // CI (or Kora country) falling back to BoundlessPay when toggle/config says so.
            if ($bp !== null && SendraBoundlessPayRampService::isXofRail()) {
                return self::pack(self::RAIL_BOUNDLESSPAY, $bp);
            }
            if ($rail === self::RAIL_KORA && !SendraKoraApiClient::isConfigured()) {
                return null;
            }
            if ($rail === self::RAIL_BOUNDLESSPAY && $bp !== null) {
                return self::pack(self::RAIL_BOUNDLESSPAY, $bp);
            }
            // Kora-only country without keys — unsupported.
            if ($bp === null) {
                return SendraKoraApiClient::isConfigured()
                    ? self::pack(self::RAIL_KORA, $kora)
                    : null;
            }
        }

        if ($bp !== null && SendraBoundlessPayRampService::isXofRail()) {
            return self::pack(self::RAIL_BOUNDLESSPAY, $bp);
        }

        return null;
    }

    public static function railForCountry(string $countryCode): string
    {
        $countryCode = strtoupper($countryCode);
        if ($countryCode === 'CI') {
            $pref = strtolower(trim((string) (
                getenv('SENDRA_CI_PAYOUT_RAIL')
                ?: ($_ENV['SENDRA_CI_PAYOUT_RAIL'] ?? 'boundlesspay')
            )));

            return $pref === self::RAIL_KORA ? self::RAIL_KORA : self::RAIL_BOUNDLESSPAY;
        }

        if (KoraCorridorCatalog::countryMeta($countryCode) !== null) {
            return self::RAIL_KORA;
        }
        if (XofCorridorCatalog::countryMeta($countryCode) !== null) {
            return self::RAIL_BOUNDLESSPAY;
        }

        return self::RAIL_BOUNDLESSPAY;
    }

    public static function isKoraRail(array $ctx): bool
    {
        $rail = strtolower(trim((string) ($ctx['payout_rail'] ?? '')));
        if ($rail === self::RAIL_KORA || $rail === 'korapay') {
            return true;
        }
        $phone = (string) ($ctx['account_number'] ?? $ctx['preset_account'] ?? '');
        $resolved = $phone !== '' ? self::resolveFromPhone($phone) : null;

        return $resolved !== null && $resolved['rail'] === self::RAIL_KORA;
    }

    /**
     * @param array{code?: string, name: string, flag: string, dial: string, currency: string} $meta
     * @return array{rail: string, country: string, fiat: string, name: string, flag: string, dial: string}
     */
    private static function pack(string $rail, array $meta): array
    {
        return [
            'rail' => $rail,
            'country' => (string) ($meta['code'] ?? ''),
            'fiat' => (string) ($meta['currency'] ?? ''),
            'name' => (string) ($meta['name'] ?? ''),
            'flag' => (string) ($meta['flag'] ?? ''),
            'dial' => (string) ($meta['dial'] ?? ''),
        ];
    }
}
