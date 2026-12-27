<?php

declare(strict_types=1);

namespace AptosV2\Steps\Sell;

use AptosV2\Support\KoraBankCatalog;
use AptosV2\Support\KoraCorridorCatalog;
use AptosV2\Support\PayoutRailResolver;
use AptosV2\Support\XofCorridorCatalog;
use App\Services\SendraKoraApiClient;

/**
 * Parses quick cashout commands for NGN, MoMo corridors, and Kora bank rails (ZAR/KES/GHS).
 */
final class FiatIntentParser
{
    /**
     * @return array{
     *   amount: float,
     *   fiat: string,
     *   account: string,
     *   bank_guess: string,
     *   funding_asset?: string,
     *   funding_amount?: float,
     *   mode?: string,
     *   payout_rail?: string,
     *   dest_country?: string,
     *   kora_payout_type?: string
     * }|null
     */
    public static function parse(string $message): ?array
    {
        $message = self::stripCopyPasteMarks(trim($message));

        // Crypto → bank: send 5 usdc to zar|kes|ghs 1234567890 Absa
        if (preg_match(
            '/^(?:send|pay)\s+([\d,\s]+(?:\.\d+)?)\s*(usdc|usdt)\s+(?:to\s+)?'
            . '(zar|rand|rands|kes|ghs|cedi|cedis)\s+(\d{7,16})(?:\s+(.+))?$/iu',
            $message,
            $cz
        )) {
            $bank = self::parseBankIntent(
                (float) str_replace([',', ' '], '', (string) $cz[1]),
                (string) $cz[3],
                (string) $cz[4],
                isset($cz[5]) ? trim((string) $cz[5]) : '',
                strtoupper((string) $cz[2]),
                (float) str_replace([',', ' '], '', (string) $cz[1])
            );
            if ($bank !== null) {
                return $bank;
            }
        }

        // Crypto → MoMo: send 5 usdc/usdt to <phone> [network]
        if (preg_match(
            '/^(?:send|pay)\s+([\d,\s]+(?:\.\d+)?)\s*(usdc|usdt)\s+(?:to\s+)?(\+?\d{7,15})(?:\s+(.+))?$/iu',
            $message,
            $cm
        )) {
            $rawAmt = str_replace([',', ' '], '', (string) $cm[1]);
            if ($rawAmt === '' || !is_numeric($rawAmt) || (float) $rawAmt <= 0) {
                return null;
            }
            $account = preg_replace('/\D/', '', (string) $cm[3]) ?? '';
            $resolved = PayoutRailResolver::resolveFromPhone($account);
            if ($resolved === null) {
                return null;
            }

            return [
                'amount' => (float) $rawAmt,
                'fiat' => $resolved['fiat'],
                'account' => $account,
                'bank_guess' => isset($cm[4]) ? trim((string) $cm[4]) : '',
                'funding_asset' => strtoupper((string) $cm[2]),
                'funding_amount' => (float) $rawAmt,
                'mode' => 'crypto_to_momo',
                'payout_rail' => $resolved['rail'],
                'dest_country' => $resolved['country'],
            ];
        }

        // Fiat → bank (explicit currency + account + bank name):
        // send 500 zar|rand|kes|ghs to 1234567890 Absa/Equity
        if (preg_match(
            '/^(?:send|pay)\s+([\d,\s]+(?:\.\d+)?)\s*(zar|rand|rands|kes|ghs|cedi|cedis)\s+(?:to\s+)?'
            . '(\+?\d{7,16})(?:\s+(.+))?$/iu',
            $message,
            $zm
        )) {
            $rawAmt = str_replace([',', ' '], '', (string) $zm[1]);
            if ($rawAmt === '' || !is_numeric($rawAmt) || (float) $rawAmt <= 0) {
                return null;
            }
            $token = strtolower(trim((string) $zm[2]));
            $fiat = self::tokenToFiat($token);
            $account = preg_replace('/\D/', '', (string) $zm[3]) ?? '';
            $bankGuess = isset($zm[4]) ? trim((string) $zm[4]) : '';
            $country = KoraBankCatalog::countryFromCurrency($fiat);

            // Phone dial + optional network → MoMo (existing Kora MoMo corridors).
            $phoneResolved = PayoutRailResolver::resolveFromPhone($account);
            if ($phoneResolved !== null && in_array($fiat, ['GHS', 'KES'], true)) {
                if ($bankGuess === '' || self::looksLikeMomoNetwork($bankGuess)) {
                    return [
                        'amount' => (float) $rawAmt,
                        'fiat' => $phoneResolved['fiat'],
                        'account' => $account,
                        'bank_guess' => $bankGuess !== '' ? $bankGuess : ($fiat === 'KES' ? 'Mpesa' : ''),
                        'mode' => 'fiat_to_momo',
                        'payout_rail' => $phoneResolved['rail'],
                        'dest_country' => $phoneResolved['country'],
                    ];
                }
            }

            // Bank account path when bank name present and not a MoMo MSISDN.
            if ($country !== null && $bankGuess !== '' && !self::looksLikeMomoNetwork($bankGuess)
                && !KoraBankCatalog::looksLikeMomoPhone($account, $country)
            ) {
                $bank = self::parseBankIntent((float) $rawAmt, $token, $account, $bankGuess, null, null);
                if ($bank !== null) {
                    return $bank;
                }
            }

            // ZAR always bank (no MoMo).
            if ($fiat === 'ZAR' && $bankGuess !== '') {
                return self::parseBankIntent((float) $rawAmt, $token, $account, $bankGuess, null, null);
            }
        }

        if (!preg_match(
            '/^(?:send|pay)\s+([\d,\s]+(?:\.\d+)?)\s*(naira|ngn|cfa|xof|ghs|cedi|cedis|kes|xaf|tzs|tsh|egp)\s+(?:to\s+)?(\+?\d{7,15})(?:\s+(.+))?$/iu',
            $message,
            $m
        )) {
            return null;
        }

        $rawAmt = str_replace([',', ' '], '', (string) $m[1]);
        if ($rawAmt === '' || !is_numeric($rawAmt)) {
            return null;
        }

        $amt = (float) $rawAmt;
        if ($amt <= 0) {
            return null;
        }

        $token = strtolower(trim((string) $m[2]));
        $fiat = self::tokenToFiat($token);
        $account = preg_replace('/\D/', '', (string) $m[3]) ?? '';
        $bankGuess = isset($m[4]) ? trim((string) $m[4]) : '';

        if ($bankGuess === '') {
            if ($fiat === 'KES' || str_starts_with($account, '254')) {
                $bankGuess = 'Mpesa';
            }
        }

        // GHS/KES + bank name + non-MoMo account → Kora bank rail.
        $bankCountry = KoraBankCatalog::countryFromCurrency($fiat);
        if ($bankCountry !== null && $bankGuess !== '' && !self::looksLikeMomoNetwork($bankGuess)
            && !KoraBankCatalog::looksLikeMomoPhone($account, $bankCountry)
            && PayoutRailResolver::resolveFromPhone($account) === null
        ) {
            $bank = self::parseBankIntent($amt, $token, $account, $bankGuess, null, null);
            if ($bank !== null) {
                return $bank;
            }
        }

        $resolved = PayoutRailResolver::resolveFromPhone($account);
        if ($resolved !== null) {
            if ($fiat === 'NGN' || ($fiat === 'XOF' && $resolved['fiat'] !== 'XOF')) {
                $fiat = $resolved['fiat'];
            }
            if ($fiat !== $resolved['fiat'] && in_array($resolved['fiat'], ['GHS', 'KES', 'XOF', 'XAF', 'TZS', 'EGP'], true)) {
                $fiat = $resolved['fiat'];
            }

            return [
                'amount' => $amt,
                'fiat' => $fiat,
                'account' => $account,
                'bank_guess' => $bankGuess,
                'mode' => 'fiat_to_momo',
                'payout_rail' => $resolved['rail'],
                'dest_country' => $resolved['country'],
            ];
        }

        if ($fiat === 'NGN' && XofCorridorCatalog::isSupportedDial($account)) {
            $fiat = 'XOF';
        }
        if ($fiat === 'NGN' && KoraCorridorCatalog::isSupportedDial($account)) {
            $kora = KoraCorridorCatalog::resolveCountryFromPhone($account);
            if ($kora !== null) {
                $fiat = (string) $kora['currency'];
            }
        }

        if ($fiat === 'NGN') {
            $ceiled = \App\Services\Agent\AgentNairaAmount::ceilNgn($rawAmt);
            if ($ceiled === null) {
                return null;
            }
            $amt = (float) $ceiled;
        }

        return [
            'amount' => $amt,
            'fiat' => $fiat,
            'account' => $account,
            'bank_guess' => $bankGuess,
            'mode' => 'fiat_to_momo',
        ];
    }

    /**
     * @return array{
     *   amount: float,
     *   fiat: string,
     *   account: string,
     *   bank_guess: string,
     *   funding_asset?: string,
     *   funding_amount?: float,
     *   mode: string,
     *   payout_rail: string,
     *   dest_country: string,
     *   kora_payout_type: string
     * }|null
     */
    private static function parseBankIntent(
        float $amount,
        string $fiatToken,
        string $account,
        string $bankGuess,
        ?string $fundingAsset,
        ?float $fundingAmount
    ): ?array {
        if (!SendraKoraApiClient::isConfigured() || $amount <= 0 || $account === '' || $bankGuess === '') {
            return null;
        }
        $fiat = self::tokenToFiat(strtolower(trim($fiatToken)));
        $country = KoraBankCatalog::countryFromCurrency($fiat);
        if ($country === null) {
            return null;
        }

        $out = [
            'amount' => $amount,
            'fiat' => $fiat,
            'account' => $account,
            'bank_guess' => $bankGuess,
            'mode' => $fundingAsset !== null ? 'crypto_to_bank' : 'fiat_to_bank',
            'payout_rail' => PayoutRailResolver::RAIL_KORA,
            'dest_country' => $country,
            'kora_payout_type' => 'bank_account',
        ];
        if ($fundingAsset !== null) {
            $out['funding_asset'] = $fundingAsset;
            $out['funding_amount'] = $fundingAmount ?? $amount;
        }

        return $out;
    }

    private static function tokenToFiat(string $token): string
    {
        return match ($token) {
            'cfa', 'xof' => 'XOF',
            'ghs', 'cedi', 'cedis' => 'GHS',
            'kes' => 'KES',
            'xaf' => 'XAF',
            'tzs', 'tsh' => 'TZS',
            'egp' => 'EGP',
            'zar', 'rand', 'rands' => 'ZAR',
            default => 'NGN',
        };
    }

    /**
     * WhatsApp / iOS copy-paste often prefixes MSISDNs with bidi marks (U+202A etc.).
     * Those break `to <digits>` MoMo matching and fall through to crypto chain pick.
     */
    private static function stripCopyPasteMarks(string $message): string
    {
        $clean = preg_replace(
            '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}\x{00A0}]/u',
            '',
            $message
        );

        return is_string($clean) ? trim($clean) : trim($message);
    }

    private static function looksLikeMomoNetwork(string $guess): bool
    {
        $g = strtolower(trim($guess));
        if ($g === '') {
            return false;
        }

        foreach ([
            'mtn', 'vodafone', 'telecel', 'airtel', 'tigo', 'mpesa', 'm-pesa', 'safaricom',
            'equitel', 'orange', 'moov', 'wave', 't-kash', 'tkash', 'halopesa', 'momo',
            'vodacom', 'yas', 'etisalat', 'aman',
        ] as $net) {
            if ($g === $net || str_contains($g, $net)) {
                return true;
            }
        }

        return false;
    }
}
