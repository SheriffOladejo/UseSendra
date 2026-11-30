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
        $sellCtx = isset($ctx['sell_ctx']) && is_array($ctx['sell_ctx']) ? $ctx['sell_ctx'] : [];
        $merged = $sellCtx !== [] ? array_merge($sellCtx, $ctx) : $ctx;

        $rail = strtolower(trim((string) ($merged['payout_rail'] ?? '')));
        if ($rail === self::RAIL_KORA || $rail === 'korapay') {
            return true;
        }

        $funding = strtolower(trim((string) ($merged['funding_rail'] ?? '')));
        if (in_array($funding, ['kora_wallet', 'kora', 'korapay'], true)) {
            return true;
        }

        // Fiat / dest country from Kora corridor catalog (KES, GHS, TZS, EGP, …).
        $fiat = strtoupper(trim((string) (
            $merged['kora_dest_currency']
            ?? $merged['fiat']
            ?? ''
        )));
        if ($fiat !== '' && self::isKoraFiat($fiat) && SendraKoraApiClient::isConfigured()) {
            // CI XOF may be BoundlessPay — only treat as Kora when rail/funding already said so,
            // or country is a Kora-primary corridor (not CI defaulting to BP).
            $country = strtoupper(trim((string) (
                $merged['dest_country']
                ?? $merged['xof_country']
                ?? ''
            )));
            if ($country !== '' && self::railForCountry($country) === self::RAIL_KORA) {
                return true;
            }
            if ($country === '' && $fiat !== 'XOF' && $fiat !== 'XAF') {
                return true;
            }
        }

        $phone = (string) ($merged['account_number'] ?? $merged['preset_account'] ?? '');
        $resolved = $phone !== '' ? self::resolveFromPhone($phone) : null;

        return $resolved !== null && $resolved['rail'] === self::RAIL_KORA;
    }

    /** Whether this fiat is listed on any Kora MoMo/bank corridor. */
    public static function isKoraFiat(string $fiat): bool
    {
        $fiat = strtoupper(trim($fiat));
        if ($fiat === '') {
            return false;
        }
        foreach (KoraCorridorCatalog::countries() as $meta) {
            if (strtoupper((string) ($meta['currency'] ?? '')) === $fiat) {
                return true;
            }
        }
        // Kora also quotes ZAR bank (not always in MoMo catalog).
        return $fiat === 'ZAR';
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
