<?php

declare(strict_types=1);

namespace AptosV2\Steps\Sell;

use App\Services\SendraCentiivRampService;
use App\Services\WhatsAppService;

/**
 * Centiiv bank list lookup + account verification.
 */
final class BankService
{
    public function __construct(private WhatsAppService $whatsapp)
    {
    }

    /**
     * @param array<string, mixed> $ctx
     */
    public function verifyAndPopulate(
        string $from,
        array &$ctx,
        string $accountNumber,
        string $bankNameGuess,
        SendraCentiivRampService $agg
    ): bool {
        $fiat = strtoupper((string) ($ctx['fiat'] ?? 'NGN'));
        $banksRes = $agg->getBanks();
        if (!$banksRes['success']) {
            $this->whatsapp->sendMessage($from, '❌ Could not load bank list. Try again shortly.');

            return false;
        }
        $banks = SendraCentiivRampService::normalizeBankList($banksRes['data']);
        if ($banks === []) {
            error_log('Centiiv getBanks returned no parseable banks: ' . json_encode($banksRes['data']));
            $this->whatsapp->sendMessage($from, '❌ Bank list unavailable. Please try again later.');

            return false;
        }

        $bankGuessLower = strtolower($bankNameGuess);
        $isMpesa = str_contains($bankGuessLower, 'mpesa')
            || str_contains($bankGuessLower, 'm-pesa')
            || str_starts_with($accountNumber, '254')
            || (str_starts_with($accountNumber, '07') && (empty($bankNameGuess) || str_contains($bankGuessLower, 'pesa')));

        // Route MoMo from destination dial only — never from bare "MoMo"/"CFA" text.
        // (sell-bank now prefers PayoutRailResolver first; this is defense for leftover XOF state.)
        $isXofMoMo = $fiat === 'XOF'
            || \AptosV2\Support\XofCorridorCatalog::isSupportedDial($accountNumber);

        if ($isMpesa) {
            $code = 'MPESA';
            $ctx['fiat'] = 'KES';
            $fiat = 'KES';
        } elseif ($isXofMoMo) {
            $countryHint = \AptosV2\Support\XofCorridorCatalog::countryCodeFromPhone($accountNumber);
            if ($countryHint === null && $fiat === 'XOF') {
                $countryHint = strtoupper((string) ($ctx['xof_country'] ?? $ctx['dest_country'] ?? ''));
                if ($countryHint === '' || \AptosV2\Support\XofCorridorCatalog::countryMeta($countryHint) === null) {
                    $countryHint = null;
                }
            }
            if ($countryHint === null) {
                $this->whatsapp->sendMessage(
                    $from,
                    "❌ Could not tell which country that MoMo number is for.\n\n"
                    . "Use the full international number (e.g. `22890123456 MTN`) and network name.\n"
                    . 'Type *cancel* to stop.'
                );

                return false;
            }

            $ctx['fiat'] = 'XOF';
            $fiat = 'XOF';
            $ctx['xof_country'] = $countryHint;
            $ctx['dest_country'] = $countryHint;
            $resolved = \AptosV2\Support\XofCorridorCatalog::resolveNetworkCode($countryHint, $bankNameGuess);
            if ($resolved === null) {
                $netGuess = strtoupper(trim((string) ($ctx['bank_code'] ?? '')));
                if ($netGuess !== '') {
                    $resolved = \AptosV2\Support\XofCorridorCatalog::resolveNetworkCode($countryHint, $netGuess);
                }
            }
            if ($resolved === null) {
                $this->whatsapp->sendMessage(
                    $from,
                    "❌ Which MoMo network is that number on?\n\n"
                    . 'Reply with the network name (e.g. *MTN*, *Moov*, *TMoney*), or type *cancel*.'
                );

                return false;
            }
            $code = $resolved;
        } else {
            $code = SendraCentiivRampService::resolveBankCode($bankNameGuess, $banks);
        }

        if ($code === null) {
            if ($fiat === 'KES' || $isMpesa) {
                $code = 'MPESA';
                $ctx['fiat'] = 'KES';
                $fiat = 'KES';
            } else {
                $this->whatsapp->sendMessage(
                    $from,
                    SendraCentiivRampService::bankNameUnresolvedUserMessage($bankNameGuess, $fiat)
                );

                return false;
            }
        }

        $rawBankRow = SendraCentiivRampService::findRawBankRowInBanksResponse($banksRes['data'], $code);
        if ($rawBankRow !== null) {
            $ctx['centiiv_banks_raw_row'] = $rawBankRow;
        }

        $vdata = null;
        $acctName = null;

        // Centiiv bank account lookup is only supported for Nigerian (NGN) bank accounts.
        // For M-Pesa / KES or XOF MoMo payouts, bypass lookup API.
        if ($fiat === 'NGN' && $code !== 'MPESA' && !$isXofMoMo) {
            $this->whatsapp->sendMessage($from, '⏳ Checking your account…');
            $verify = $agg->verifyBankAccount($code, $accountNumber);
            if ($verify['success']) {
                $vdata = $verify['data'];
                $acctName = $this->pickAccountName(is_array($vdata) ? $vdata : []);
            }
        }

        if ($acctName === null || $acctName === '') {
            if ($code === 'MPESA' || $fiat === 'KES') {
                $acctName = 'M-Pesa User (' . $accountNumber . ')';
                $vdata = ['accountName' => $acctName, 'bankName' => $bankNameGuess !== '' ? $bankNameGuess : 'M-Pesa'];
            } elseif ($isXofMoMo || $fiat === 'XOF') {
                $netName = \AptosV2\Support\XofCorridorCatalog::networkDisplayName($code);
                $acctName = 'MoMo User (' . $accountNumber . ')';
                $vdata = ['accountName' => $acctName, 'bankName' => $netName . ' MoMo'];
            } else {
                $err = $verify['error'] ?? 'Verify failed';
                error_log('Bank verify failed for ' . $from . ': ' . $err);
                $this->whatsapp->sendMessage(
                    $from,
                    SendraCentiivRampService::bankVerifyFailureUserMessage(
                        $err,
                        $bankNameGuess,
                        $accountNumber,
                        $fiat
                    )
                );

                return false;
            }
        }

        $userResolvedCode = SendraCentiivRampService::normalizeCentiivBankCode($code);
        $resolved = SendraCentiivRampService::resolvedBankFromVerifyEnvelope(
            is_array($vdata) ? $vdata : []
        );
        if ($resolved !== null && $resolved['code'] !== '') {
            if ($resolved['code'] !== $userResolvedCode) {
                error_log(
                    'Sendra sell v2: verify bank differs from user guess; using resolved bankCode. '
                    . json_encode(['wa' => $from, 'guess' => $bankNameGuess, 'user_code' => $userResolvedCode, 'resolved' => $resolved])
                );
            }
            $code = $resolved['code'];
            $bankDisplay = !empty($resolved['name'])
                ? (string) $resolved['name']
                : $this->pickBankLabel(is_array($vdata) ? $vdata : [], $banks, $code, $bankNameGuess);
        } else {
            $bankDisplay = $this->pickBankLabel(is_array($vdata) ? $vdata : [], $banks, $code, $bankNameGuess);
        }

        $ctx['account_number'] = $accountNumber;
        $ctx['bank_code'] = $code;
        $ctx['bank_name'] = $bankDisplay;
        $ctx['account_name'] = $acctName;
        $ctx['centiiv_verify_data'] = is_array($vdata) ? $vdata : null;
        $ctx['preset_account'] = $accountNumber;
        $ctx['preset_bank_guess'] = $bankDisplay;

        return true;
    }

    /**
     * @param array<string, mixed> $vdata
     */
    private function pickAccountName(array $vdata): ?string
    {
        $d = $vdata['data'] ?? $vdata;
        if (!is_array($d)) {
            $d = $vdata;
        }
        foreach (['accountName', 'account_name', 'accountHolderName', 'name'] as $k) {
            if (!empty($d[$k]) && is_string($d[$k])) {
                return $d[$k];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $vdata
     * @param list<array{code: string, name: string}> $banks
     */
    private function pickBankLabel(array $vdata, array $banks, string $code, string $fallbackGuess): string
    {
        $d = $vdata['data'] ?? $vdata;
        if (is_array($d)) {
            foreach (['bankName', 'bank_name'] as $k) {
                if (!empty($d[$k]) && is_string($d[$k])) {
                    return $d[$k];
                }
            }
            if (isset($d['bank']) && is_string($d['bank']) && $d['bank'] !== '') {
                return $d['bank'];
            }
            if (isset($d['bank']) && is_array($d['bank'])) {
                $bk = $d['bank'];
                foreach (['bankName', 'name', 'longName', 'shortName'] as $k) {
                    if (!empty($bk[$k]) && is_string($bk[$k])) {
                        return $bk[$k];
                    }
                }
            }
        }
        foreach ($banks as $b) {
            if ($b['code'] === $code) {
                return $b['name'];
            }
        }

        return $fallbackGuess;
    }
}
