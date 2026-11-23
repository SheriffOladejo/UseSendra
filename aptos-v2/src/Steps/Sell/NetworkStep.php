<?php

declare(strict_types=1);

namespace AptosV2\Steps\Sell;

use AptosV2\Core\AbstractStep;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Support\KoraCorridorCatalog;
use AptosV2\Support\PayoutRailResolver;
use AptosV2\Support\XofCorridorCatalog;

/**
 * MoMo network selection for Kora + BoundlessPay corridors.
 */
final class NetworkStep extends AbstractStep
{
    public function handle(StepContext $ctx): StepResult
    {
        if ($this->wantsCancel($ctx)) {
            $this->reply($ctx, "Cancelled. Type *menu* for options.");

            return StepResult::complete(['action' => 'sell_cancelled']);
        }

        $account = (string) $ctx->stateValue('preset_account', '');
        $railInfo = $account !== '' ? PayoutRailResolver::resolveFromPhone($account) : null;
        $rail = (string) ($railInfo['rail'] ?? $ctx->stateValue('payout_rail', PayoutRailResolver::RAIL_BOUNDLESSPAY));
        $country = strtoupper((string) ($railInfo['country'] ?? $ctx->stateValue('xof_country', $ctx->stateValue('dest_country', ''))));
        $fiat = strtoupper((string) ($railInfo['fiat'] ?? $ctx->stateValue('fiat', 'XOF')));

        $isKora = $rail === PayoutRailResolver::RAIL_KORA;
        if ($country === '' || ($isKora ? KoraCorridorCatalog::countryMeta($country) === null : XofCorridorCatalog::countryMeta($country) === null)) {
            $country = $isKora ? 'GH' : 'TG';
        }

        $meta = $isKora ? KoraCorridorCatalog::countryMeta($country) : XofCorridorCatalog::countryMeta($country);
        $networkMap = $isKora
            ? KoraCorridorCatalog::networkButtonMap($country)
            : XofCorridorCatalog::networkButtonMap($country);

        $matchedNetwork = null;
        $msgLower = $ctx->messageLower;
        $msgUpper = strtoupper(trim($ctx->message));

        foreach ($networkMap as $btnKey => $netCode) {
            if ($msgLower === $btnKey || $msgUpper === $netCode || $msgLower === strtolower($netCode)) {
                $matchedNetwork = $netCode;
                break;
            }
        }

        if ($matchedNetwork === null) {
            $matchedNetwork = $isKora
                ? KoraCorridorCatalog::resolveNetworkCode($country, $ctx->message)
                : XofCorridorCatalog::resolveNetworkCode($country, $ctx->message);
        }

        if ($matchedNetwork === null) {
            $countryLabel = $meta['name'] ?? $country;
            $flag = $meta['flag'] ?? '';
            $btnLabels = $isKora
                ? KoraCorridorCatalog::networkButtons($country)
                : XofCorridorCatalog::networkButtons($country);

            $this->buttons(
                $ctx,
                "{$flag} Which MoMo network is the number on? ({$countryLabel})\n\nType *cancel* to stop.",
                $btnLabels
            );

            return StepResult::stay(['action' => 'sell_network_reprompt']);
        }

        $networkDisplay = $isKora
            ? KoraCorridorCatalog::networkDisplayName($matchedNetwork)
            : XofCorridorCatalog::networkDisplayName($matchedNetwork);
        $bankDisplay = $networkDisplay . ' MoMo';
        $slug = $isKora ? (KoraCorridorCatalog::operatorSlug($country, $matchedNetwork) ?? '') : '';
        $targetNgn = (float) $ctx->stateValue('target_receive_ngn', 0);
        $cryptoAmount = (string) $ctx->stateValue('crypto_amount', '');
        $asset = (string) $ctx->stateValue('asset', '');
        $mode = (string) $ctx->stateValue('xof_mode', '');

        if ($account !== '' && (
            ($targetNgn > 0 && !str_starts_with($mode, 'crypto_to_') && $cryptoAmount === '')
            || ($cryptoAmount !== '' && $asset !== '')
        )) {
            $this->reply($ctx, ReceiverNameStep::promptCopy($account, $bankDisplay));

            return StepResult::transition('sell', 'receiver_name', [
                'fiat' => $fiat,
                'target_receive_ngn' => $targetNgn,
                'crypto_amount' => $cryptoAmount,
                'asset' => $asset,
                'preset_account' => $account,
                'account_number' => $account,
                'preset_bank_guess' => $bankDisplay,
                'bank_code' => $matchedNetwork,
                'bank_name' => $bankDisplay,
                'xof_country' => $country,
                'dest_country' => $country,
                'xof_mode' => $mode !== '' ? $mode : (($cryptoAmount !== '' && $asset !== '') ? 'crypto_to_momo' : ''),
                'payout_rail' => $rail,
                'funding_rail' => $isKora ? 'kora_wallet' : 'boundlesspay_va',
                'kora_operator_slug' => $slug !== '' ? $slug : null,
            ], ['action' => 'sell_receiver_name_prompt']);
        }

        $flag = $meta['flag'] ?? '';
        $examplePhone = $isKora
            ? KoraCorridorCatalog::examplePhone($country)
            : XofCorridorCatalog::examplePhone($country);
        $countryName = $meta['name'] ?? $country;

        $this->reply(
            $ctx,
            "{$flag} *{$networkDisplay} MoMo payout*\n\n" .
            "Enter your MoMo phone number (with country code).\n" .
            "Example: `{$examplePhone}` ({$countryName})\n\n" .
            "Type *cancel* to stop."
        );

        return StepResult::transition('sell', 'bank', [
            'fiat' => $fiat,
            'crypto_amount' => $cryptoAmount,
            'asset' => $asset,
            'bank_code' => $matchedNetwork,
            'bank_name' => $bankDisplay,
            'preset_bank_guess' => $bankDisplay,
            'xof_country' => $country,
            'dest_country' => $country,
            'payout_rail' => $rail,
            'kora_operator_slug' => $slug !== '' ? $slug : null,
        ], ['action' => 'sell_bank_prompt']);
    }
}
