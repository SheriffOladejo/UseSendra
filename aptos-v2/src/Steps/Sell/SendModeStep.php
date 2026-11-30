<?php

declare(strict_types=1);

namespace AptosV2\Steps\Sell;

use AptosV2\Core\AbstractStep;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Support\KoraCorridorCatalog;
use AptosV2\Support\PayoutRailResolver;
use AptosV2\Support\WalletChoice;
use AptosV2\Support\XofCorridorCatalog;

/**
 * When user says `send 5 usdc to <momo phone>`, ask: stablecoin P2P vs MoMo cash-out.
 */
final class SendModeStep extends AbstractStep
{
    public function handle(StepContext $ctx): StepResult
    {
        if ($this->wantsCancel($ctx)) {
            $this->reply($ctx, "Cancelled. Type *menu* for options.");

            return StepResult::complete(['action' => 'sell_cancelled']);
        }

        $amount = (string) $ctx->stateValue('crypto_amount', '');
        $asset = strtoupper((string) $ctx->stateValue('asset', 'USDC'));
        $account = (string) $ctx->stateValue('preset_account', '');
        $railInfo = $account !== '' ? PayoutRailResolver::resolveFromPhone($account) : null;
        $rail = (string) ($railInfo['rail'] ?? $ctx->stateValue('payout_rail', PayoutRailResolver::RAIL_BOUNDLESSPAY));
        $country = (string) ($railInfo['country'] ?? $ctx->stateValue('xof_country', $ctx->stateValue('dest_country', '')));
        $fiat = strtoupper((string) ($railInfo['fiat'] ?? $ctx->stateValue('fiat', 'XOF')));
        $isKora = $rail === PayoutRailResolver::RAIL_KORA;

        $meta = $isKora
            ? ($country !== '' ? KoraCorridorCatalog::countryMeta($country) : null)
            : ($country !== '' ? XofCorridorCatalog::countryMeta($country) : null);
        $countryLabel = $meta['name'] ?? ($railInfo['name'] ?? 'that country');
        $flag = $meta['flag'] ?? ($railInfo['flag'] ?? '');

        $choice = $this->parseChoice($ctx->messageLower);
        if ($choice === null) {
            $this->buttons(
                $ctx,
                "{$flag} Send *{$amount} {$asset}* to `{$account}` — how should it arrive?\n\n"
                . "• *Cash* — MoMo payout in {$countryLabel} ({$fiat})\n"
                . "• *Crypto* — send {$asset} to their Sendra/wallet phone\n\n"
                . "Type *cancel* to stop.",
                [
                    'sell_send_mode_cash' => 'Cash (MoMo)',
                    'sell_send_mode_crypto' => 'Crypto',
                ]
            );

            return StepResult::stay(['action' => 'sell_send_mode_reprompt']);
        }

        if ($choice === 'crypto') {
            WalletChoice::prompt(
                $ctx,
                "Send *{$amount} {$asset}* (crypto) from which wallet?\n\nRecipient: `{$account}`",
                [],
                false
            );

            return StepResult::transition('send', 'wallet', [
                'amount' => $amount,
                'currency' => $asset,
                'recipient' => $account,
            ], ['action' => 'send_mode_crypto_wallet']);
        }

        $bankCode = strtoupper((string) $ctx->stateValue('bank_code', ''));
        $bankName = (string) $ctx->stateValue('bank_name', '');
        if ($bankCode !== '') {
            $bankDisplay = $bankName !== '' ? $bankName : ($bankCode . ' MoMo');
            $slug = $isKora ? (KoraCorridorCatalog::operatorSlug($country, $bankCode) ?? '') : '';
            $this->reply($ctx, ReceiverNameStep::promptCopy($account, $bankDisplay));

            return StepResult::transition('sell', 'receiver_name', [
                'fiat' => $fiat,
                'crypto_amount' => $amount,
                'asset' => $asset,
                'preset_account' => $account,
                'account_number' => $account,
                'preset_bank_guess' => (string) $ctx->stateValue('preset_bank_guess', $bankDisplay),
                'bank_code' => $bankCode,
                'bank_name' => $bankDisplay,
                'xof_country' => $country,
                'dest_country' => $country,
                'xof_mode' => 'crypto_to_momo',
                'payout_rail' => $rail,
                'funding_rail' => $isKora ? 'kora_wallet' : 'centiiv_va',
                'kora_operator_slug' => $slug !== '' ? $slug : null,
            ], ['action' => 'sell_receiver_name_prompt']);
        }

        $btnLabels = $isKora
            ? KoraCorridorCatalog::networkButtons($country !== '' ? $country : 'GH')
            : XofCorridorCatalog::networkButtons($country !== '' ? $country : 'TG');
        $this->buttons(
            $ctx,
            "{$flag} *{$fiat} MoMo cash-out* — {$countryLabel}\n\n"
            . "Which MoMo network is *{$account}* on?\n\nType *cancel* to stop.",
            $btnLabels
        );

        return StepResult::transition('sell', 'network', [
            'fiat' => $fiat,
            'crypto_amount' => $amount,
            'asset' => $asset,
            'preset_account' => $account,
            'xof_country' => $country,
            'dest_country' => $country,
            'xof_mode' => 'crypto_to_momo',
            'payout_rail' => $rail,
        ], ['action' => 'sell_send_mode_cash_network']);
    }

    private function parseChoice(string $messageLower): ?string
    {
        if (in_array($messageLower, ['sell_send_mode_cash', 'cash', 'momo', 'xof', 'cfa', 'ghs', 'kes', 'tzs', 'egp', 'cash (momo)'], true)) {
            return 'cash';
        }
        if (in_array($messageLower, ['sell_send_mode_crypto', 'crypto', 'stablecoin', 'usdc', 'usdt', 'coin'], true)) {
            if (in_array($messageLower, ['usdc', 'usdt'], true)) {
                return null;
            }

            return 'crypto';
        }
        if (str_contains($messageLower, 'cash') || str_contains($messageLower, 'momo')) {
            return 'cash';
        }
        if (str_contains($messageLower, 'crypto') || str_contains($messageLower, 'stable')) {
            return 'crypto';
        }

        return null;
    }
}
