<?php

declare(strict_types=1);

namespace AptosV2\Steps\Sell;

use AptosV2\Core\AbstractStep;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Steps\Kyc\Gate as KycGate;
use AptosV2\Support\KoraBankCatalog;
use AptosV2\Support\KoraCorridorCatalog;
use AptosV2\Support\PayoutRailResolver;
use AptosV2\Support\XofCorridorCatalog;
use App\Services\SendraKoraApiClient;

/**
 * Entry for fixed-fiat / crypto→MoMo cash-outs (Kora + BoundlessPay rails).
 */
final class NairaEntryStep extends AbstractStep
{
    public function handle(StepContext $ctx): StepResult
    {
        if ($block = Guard::entryBlock($ctx, $ctx->whatsapp())) {
            return $block;
        }

        $parsed = NairaIntentParser::parse($ctx->message);
        if ($parsed === null) {
                $this->reply(
                $ctx,
                "Cash-out needs a form like:\n"
                . "`send 1000 naira to 0123456789 GTBank`\n"
                . "`send 50 ghs to 233241234567` (Ghana MoMo)\n"
                . "`send 50 ghs to 1234567890 Absa` (Ghana bank)\n"
                . "`send 1000 kes to 254712345678` (M-Pesa)\n"
                . "`send 1000 kes to 1234567890 Equity` (Kenya bank)\n"
                . "`send 10000 tzs to 255712345678` (Tanzania MoMo)\n"
                . "`send 500 zar to 1234567890 Absa`\n"
                . "`send 5 usdc to ghs 1234567890 Absa`\n"
                . "`send 5 usdc to kes 1234567890 Equity`\n"
                . "`send 5 usdc to 255712345678` (Tanzania MoMo)\n"
                . "`send 5 usdc to zar 1234567890 Capitec`"
            );

            return StepResult::complete(['action' => 'sell_naira_format_error']);
        }

        $mode = (string) ($parsed['mode'] ?? 'fiat_to_momo');
        // Normalize legacy mode name.
        if ($mode === 'crypto_to_xof') {
            $mode = 'crypto_to_momo';
        }

        if (!Guard::oneclickCentiivRampConfigured() && !\App\Services\SendraAptosRamp::usesDayaForAptos()) {
            $missing = Guard::completeIfOneclickMissing($ctx, $ctx->whatsapp());

            return $missing ?? StepResult::complete(['action' => 'sell_oneclick_not_configured']);
        }

        $fiat = strtoupper((string) ($parsed['fiat'] ?? 'NGN'));
        $account = (string) $parsed['account'];

        // Kora bank rails (ZA / KE / GH) — not MoMo.
        if (($parsed['kora_payout_type'] ?? '') === 'bank_account'
            || in_array($fiat, ['ZAR'], true)
            || ($mode === 'fiat_to_bank' || $mode === 'crypto_to_bank')
        ) {
            return $this->beginKoraBankPayout($ctx, $parsed, $mode);
        }

        $railInfo = PayoutRailResolver::resolveFromPhone($account);

        if ($railInfo !== null) {
            $fiat = $railInfo['fiat'];
            $country = $railInfo['country'];
            $rail = $railInfo['rail'];
            $flag = $railInfo['flag'];
            $countryLabel = $railInfo['name'];

            $matchedNet = $rail === PayoutRailResolver::RAIL_KORA
                ? KoraCorridorCatalog::resolveNetworkCode($country, (string) ($parsed['bank_guess'] ?? ''))
                : XofCorridorCatalog::resolveNetworkCode($country, (string) ($parsed['bank_guess'] ?? ''));

            if ($mode === 'crypto_to_momo') {
                $asset = (string) ($parsed['funding_asset'] ?? 'USDC');
                $amountStr = (string) ($parsed['funding_amount'] ?? $parsed['amount_ngn']);
                $this->buttons(
                    $ctx,
                    "{$flag} Send *{$amountStr} {$asset}* to `{$account}` — how should it arrive?\n\n"
                    . "• *Cash* — MoMo payout in {$countryLabel} ({$fiat})\n"
                    . "• *Crypto* — send {$asset} to their Sendra/wallet phone\n\n"
                    . "Type *cancel* to stop.",
                    [
                        'sell_send_mode_cash' => 'Cash (MoMo)',
                        'sell_send_mode_crypto' => 'Crypto',
                    ]
                );

                return StepResult::transition('sell', 'send_mode', [
                    'fiat' => $fiat,
                    'crypto_amount' => $amountStr,
                    'asset' => $asset,
                    'preset_account' => $account,
                    'xof_country' => $country,
                    'dest_country' => $country,
                    'xof_mode' => 'crypto_to_momo',
                    'payout_rail' => $rail,
                ], ['action' => 'sell_send_mode_prompt']);
            }

            if ($matchedNet === null) {
                $btnLabels = $rail === PayoutRailResolver::RAIL_KORA
                    ? KoraCorridorCatalog::networkButtons($country)
                    : XofCorridorCatalog::networkButtons($country);
                $this->buttons(
                    $ctx,
                    "{$flag} *{$fiat} MoMo payout* — {$countryLabel}\n\n"
                    . "Which MoMo network is *{$account}* on?\n\nType *cancel* to stop.",
                    $btnLabels
                );

                return StepResult::transition('sell', 'network', [
                    'fiat' => $fiat,
                    'preset_account' => $account,
                    'xof_country' => $country,
                    'dest_country' => $country,
                    'payout_rail' => $rail,
                    'xof_mode' => $mode,
                    'target_receive_ngn' => $parsed['amount_ngn'],
                ], ['action' => 'sell_momo_network_prompt']);
            }

            $netLabel = $rail === PayoutRailResolver::RAIL_KORA
                ? KoraCorridorCatalog::networkDisplayName($matchedNet)
                : XofCorridorCatalog::networkDisplayName($matchedNet);
            $bankDisplay = $netLabel . ' MoMo';
            $slug = $rail === PayoutRailResolver::RAIL_KORA
                ? (KoraCorridorCatalog::operatorSlug($country, $matchedNet) ?? '')
                : '';

            $this->reply($ctx, ReceiverNameStep::promptCopy($account, $bankDisplay));

            return StepResult::transition('sell', 'receiver_name', [
                'fiat' => $fiat,
                'target_receive_ngn' => $parsed['amount_ngn'],
                'preset_account' => $account,
                'account_number' => $account,
                'preset_bank_guess' => $bankDisplay,
                'bank_code' => $matchedNet,
                'bank_name' => $bankDisplay,
                'xof_country' => $country,
                'dest_country' => $country,
                'payout_rail' => $rail,
                'funding_rail' => $rail === PayoutRailResolver::RAIL_KORA ? 'kora_wallet' : 'centiiv_va',
                'kora_operator_slug' => $slug !== '' ? $slug : null,
            ], ['action' => 'sell_receiver_name_prompt']);
        }

        // Nigerian NGN bank path (unchanged).
        $kycAmount = (float) $parsed['amount_ngn'];
        if ($kycBlock = KycGate::blockIfNeeded($ctx, $kycAmount, [
            'flow' => 'sell',
            'step' => 'asset',
            'fiat' => $fiat,
            'target_receive_ngn' => $parsed['amount_ngn'],
            'preset_account' => $parsed['account'],
            'preset_bank_guess' => $parsed['bank_guess'],
            'bank_code' => $parsed['bank_code'] ?? null,
        ])) {
            return $kycBlock;
        }

        $sym = match ($fiat) {
            'XOF', 'XAF' => 'CFA ',
            'KES' => 'KSh ',
            'GHS' => 'GH₵',
            'TZS' => 'TSh ',
            'EGP' => 'E£',
            default => '₦',
        };

        $n = number_format((float) $parsed['amount_ngn'], 0, '.', ',');
        $this->buttons(
            $ctx,
            "Send *≈ {$sym}{$n}* to `{$parsed['account']}` (*{$parsed['bank_guess']}*).\n\nWhich balance should we use?",
            [
                'sell_pick_usdt' => 'USDT',
                'sell_pick_usdc' => 'USDC',
            ]
        );

        return StepResult::transition('sell', 'asset', [
            'fiat' => $fiat,
            'target_receive_ngn' => $parsed['amount_ngn'],
            'preset_account' => $parsed['account'],
            'preset_bank_guess' => $parsed['bank_guess'],
            'bank_code' => $parsed['bank_code'] ?? null,
            'bank_name' => $parsed['bank_guess'] ?? null,
        ], ['action' => 'sell_send_naira_pick']);
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private function beginKoraBankPayout(StepContext $ctx, array $parsed, string $mode): StepResult
    {
        if (!SendraKoraApiClient::isConfigured()) {
            $this->reply($ctx, "❌ Bank payouts are temporarily unavailable. Try again later.");

            return StepResult::complete(['action' => 'sell_kora_bank_unconfigured']);
        }

        $fiat = strtoupper((string) ($parsed['fiat'] ?? 'ZAR'));
        $country = strtoupper((string) ($parsed['dest_country'] ?? KoraBankCatalog::countryFromCurrency($fiat) ?? ''));
        if ($country === '' || KoraBankCatalog::countryMeta($country) === null) {
            $this->reply($ctx, "❌ Unsupported bank corridor. Try ZAR, KES, or GHS bank payouts.");

            return StepResult::complete(['action' => 'sell_kora_bank_country_unsupported']);
        }
        $meta = KoraBankCatalog::countryMeta($country);
        $fiat = (string) ($meta['currency'] ?? $fiat);
        $flag = (string) ($meta['flag'] ?? '');
        $countryName = (string) ($meta['name'] ?? $country);

        $account = (string) ($parsed['account'] ?? '');
        $bankGuess = trim((string) ($parsed['bank_guess'] ?? ''));
        if ($account === '' || $bankGuess === '') {
            $examples = implode(', ', KoraBankCatalog::exampleBankNames($country, 5));
            $this->reply(
                $ctx,
                "{$flag} {$fiat} bank payout needs account + bank name.\n\n"
                . "Example: `" . KoraBankCatalog::examplePrompt($country) . "`\n"
                . "Banks include: {$examples}…"
            );

            return StepResult::complete(['action' => 'sell_kora_bank_format_error']);
        }

        $bank = KoraBankCatalog::resolve($country, $bankGuess);
        if ($bank === null) {
            $examples = implode(', ', KoraBankCatalog::exampleBankNames($country, 6));
            $this->reply(
                $ctx,
                "❌ Couldn't match bank *{$bankGuess}* for {$countryName}.\n\n"
                . "Try one of: {$examples}\n\n"
                . "Example: `" . KoraBankCatalog::examplePrompt($country) . "`"
            );

            return StepResult::complete(['action' => 'sell_kora_bank_unresolved']);
        }

        $bankDisplay = $bank['name'];
        $amount = (float) ($parsed['amount_ngn'] ?? $parsed['amount'] ?? 0);
        $isCrypto = $mode === 'crypto_to_bank' || !empty($parsed['funding_asset']);

        $baseState = [
            'fiat' => $fiat,
            'preset_account' => $account,
            'account_number' => $account,
            'preset_bank_guess' => $bankDisplay,
            'bank_code' => $bank['code'],
            'bank_name' => $bankDisplay,
            'kora_bank_code' => $bank['code'],
            'kora_bank_slug' => $bank['slug'],
            'dest_country' => $country,
            'xof_country' => $country,
            'payout_rail' => PayoutRailResolver::RAIL_KORA,
            'kora_dest_currency' => $fiat,
            'kora_payout_type' => 'bank_account',
        ];

        $this->reply($ctx, ReceiverNameStep::promptCopyBank($account, $bankDisplay, $fiat, $flag));

        if ($isCrypto) {
            $asset = strtoupper((string) ($parsed['funding_asset'] ?? 'USDC'));
            $amountStr = (string) ($parsed['funding_amount'] ?? $amount);

            return StepResult::transition('sell', 'receiver_name', array_merge($baseState, [
                'crypto_amount' => $amountStr,
                'asset' => $asset,
                'funding_rail' => 'kora_wallet',
                'xof_mode' => 'crypto_to_bank',
            ]), ['action' => 'sell_kora_bank_receiver_name_prompt']);
        }

        return StepResult::transition('sell', 'receiver_name', array_merge($baseState, [
            'target_receive_ngn' => $amount,
            'funding_rail' => 'centiiv_va',
            'xof_mode' => 'fiat_to_bank',
        ]), ['action' => 'sell_kora_bank_receiver_name_prompt']);
    }
}
