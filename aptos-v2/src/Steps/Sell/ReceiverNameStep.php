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
 * Collect MoMo/bank recipient name, then route to wallet-funded BoundlessPay or Kora sell.
 */
final class ReceiverNameStep extends AbstractStep
{
    public function handle(StepContext $ctx): StepResult
    {
        if ($this->wantsCancel($ctx)) {
            $this->reply($ctx, "Cancelled. Type *menu* for options.");

            return StepResult::complete(['action' => 'sell_cancelled']);
        }

        $name = self::parseReceiverName($ctx->message);
        $account = (string) $ctx->stateValue('preset_account', $ctx->stateValue('account_number', ''));
        $bankDisplay = (string) $ctx->stateValue('bank_name', $ctx->stateValue('preset_bank_guess', 'MoMo'));
        $payoutType = strtolower(trim((string) $ctx->stateValue('kora_payout_type', '')));
        $fiatHint = strtoupper((string) $ctx->stateValue('fiat', ''));
        $isKoraBank = $payoutType === 'bank_account'
            || in_array($fiatHint, ['ZAR'], true);

        if ($name === null) {
            $flag = '';
            if ($isKoraBank) {
                $cc = (string) $ctx->stateValue('dest_country', '');
                $meta = $cc !== '' ? \AptosV2\Support\KoraBankCatalog::countryMeta($cc) : null;
                $flag = is_array($meta) ? (string) ($meta['flag'] ?? '') : '';
                $this->reply($ctx, self::promptCopyBank($account, $bankDisplay, $fiatHint !== '' ? $fiatHint : 'ZAR', $flag));
            } else {
                $this->reply(
                    $ctx,
                    "Who should receive the MoMo payout on `{$account}`"
                    . ($bankDisplay !== '' ? " (*{$bankDisplay}*)" : '') . "?\n\n"
                    . "Type the *receiver's full name* (as on their MoMo).\n\n"
                    . "Type *cancel* to stop."
                );
            }

            return StepResult::stay(['action' => 'sell_receiver_name_prompt']);
        }

        $railInfo = $account !== '' ? PayoutRailResolver::resolveFromPhone($account) : null;
        $rail = (string) ($railInfo['rail'] ?? $ctx->stateValue('payout_rail', PayoutRailResolver::RAIL_BOUNDLESSPAY));
        $country = (string) ($railInfo['country'] ?? $ctx->stateValue('xof_country', $ctx->stateValue('dest_country', '')));
        $fiat = strtoupper((string) ($railInfo['fiat'] ?? $ctx->stateValue('fiat', 'XOF')));
        $bankCode = (string) $ctx->stateValue('bank_code', '');
        $koraBankCode = trim((string) $ctx->stateValue('kora_bank_code', $bankCode));
        $slug = (string) $ctx->stateValue('kora_operator_slug', '');
        if ($slug === '' && $rail === PayoutRailResolver::RAIL_KORA && !$isKoraBank && $bankCode !== '') {
            $slug = (string) (KoraCorridorCatalog::operatorSlug($country, strtoupper($bankCode)) ?? '');
        }

        $cryptoAmount = trim((string) $ctx->stateValue('crypto_amount', ''));
        $asset = strtoupper(trim((string) $ctx->stateValue('asset', '')));

        /** @var ExecutionService $executor */
        $executor = $ctx->services->get('sell_execution');

        if ($rail === PayoutRailResolver::RAIL_KORA || $isKoraBank) {
            if ($isKoraBank) {
                $destCountry = strtoupper((string) $ctx->stateValue('dest_country', $country));
                $destFiat = strtoupper((string) $ctx->stateValue('kora_dest_currency', $fiatHint !== '' ? $fiatHint : $fiat));
                if ($destCountry === '') {
                    $destCountry = (string) (\AptosV2\Support\KoraBankCatalog::countryFromCurrency($destFiat) ?? 'ZA');
                }
                if ($destFiat === '' || $destFiat === 'XOF' || $destFiat === 'NGN') {
                    $destFiat = (string) (\AptosV2\Support\KoraBankCatalog::currencyForCountry($destCountry) ?? 'ZAR');
                }
                $sellCtx = array_filter([
                    'fiat' => $destFiat,
                    'target_receive_ngn' => (float) $ctx->stateValue('target_receive_ngn', 0) ?: null,
                    'crypto_amount' => $cryptoAmount !== '' ? $cryptoAmount : null,
                    'asset' => $asset !== '' ? $asset : null,
                    'preset_account' => $account,
                    'account_number' => $account,
                    'account_name' => $name,
                    'preset_bank_guess' => $bankDisplay,
                    'bank_code' => $koraBankCode !== '' ? $koraBankCode : $bankCode,
                    'bank_name' => $bankDisplay,
                    'kora_bank_code' => $koraBankCode !== '' ? $koraBankCode : $bankCode,
                    'kora_bank_slug' => (string) $ctx->stateValue('kora_bank_slug', '') ?: null,
                    'xof_country' => $destCountry,
                    'dest_country' => $destCountry,
                    'payout_rail' => PayoutRailResolver::RAIL_KORA,
                    'kora_dest_currency' => $destFiat,
                    'kora_payout_type' => 'bank_account',
                    'wallet_chain' => (string) $ctx->stateValue('wallet_chain', '') ?: null,
                ], static fn ($v) => $v !== null && $v !== '');

                // Fiat-first: fund from Sendra USDT/USDC (same as BoundlessPay XOF).
                if ($cryptoAmount === '' || $asset === '') {
                    $sellCtx['funding_rail'] = 'kora_wallet';
                    $this->buttons(
                        $ctx,
                        "Tap *USDT* or *USDC* to fund this payout from your Sendra wallet.\n*cancel* stops.",
                        [
                            'sell_pick_usdt' => 'USDT',
                            'sell_pick_usdc' => 'USDC',
                        ]
                    );

                    return StepResult::transition('sell', 'asset', $sellCtx, ['action' => 'sell_kora_bank_need_asset']);
                }

                $sellCtx['funding_rail'] = 'kora_wallet';

                return $executor->finalizeKoraMomoPayout($ctx, $sellCtx);
            }

            $sellCtx = array_filter([
                'fiat' => $fiat,
                'target_receive_ngn' => (float) $ctx->stateValue('target_receive_ngn', 0) ?: null,
                'crypto_amount' => $cryptoAmount !== '' ? $cryptoAmount : null,
                'asset' => $asset !== '' ? $asset : null,
                'preset_account' => $account,
                'account_number' => $account,
                'account_name' => $name,
                'preset_bank_guess' => $bankDisplay,
                'bank_code' => strtoupper($bankCode),
                'bank_name' => $bankDisplay,
                'xof_country' => $country,
                'dest_country' => $country,
                'payout_rail' => PayoutRailResolver::RAIL_KORA,
                'kora_operator_slug' => $slug !== '' ? $slug : null,
                'kora_dest_currency' => $fiat,
                'wallet_chain' => (string) $ctx->stateValue('wallet_chain', '') ?: null,
            ], static fn ($v) => $v !== null && $v !== '');

            // Fiat-first (no crypto yet): pick USDT/USDC wallet — not Centiiv NGN VA.
            if ($cryptoAmount === '' || $asset === '') {
                $sellCtx['funding_rail'] = 'kora_wallet';
                $this->buttons(
                    $ctx,
                    "Tap *USDT* or *USDC* to fund this MoMo payout from your Sendra wallet.\n*cancel* stops.",
                    [
                        'sell_pick_usdt' => 'USDT',
                        'sell_pick_usdc' => 'USDC',
                    ]
                );

                return StepResult::transition('sell', 'asset', $sellCtx, ['action' => 'sell_kora_need_asset']);
            }

            $sellCtx['funding_rail'] = 'kora_wallet';

            return $executor->finalizeKoraMomoPayout($ctx, $sellCtx);
        }

        // BoundlessPay XOF: prefer wallet USDC/USDT (like Kora crypto MoMo); VA remains fallback.
        $sellCtx = array_filter([
            'fiat' => 'XOF',
            'target_receive_ngn' => (float) $ctx->stateValue('target_receive_ngn', 0),
            'crypto_amount' => $cryptoAmount !== '' ? $cryptoAmount : null,
            'asset' => $asset !== '' ? $asset : null,
            'preset_account' => $account,
            'account_number' => $account,
            'preset_bank_guess' => (string) $ctx->stateValue('preset_bank_guess', $bankDisplay),
            'bank_code' => $bankCode,
            'bank_name' => $bankDisplay,
            'account_name' => $name,
            'xof_country' => $country,
            'dest_country' => $country,
            'xof_mode' => (string) $ctx->stateValue('xof_mode', ''),
            'payout_rail' => 'boundlesspay',
            'funding_rail' => 'boundlesspay_wallet',
            'wallet_chain' => (string) $ctx->stateValue('wallet_chain', '') ?: null,
            'boundlesspay_ngn_amount' => (float) $ctx->stateValue('boundlesspay_ngn_amount', 0) ?: null,
            'boundlesspay_transfer_ngn' => (float) $ctx->stateValue('boundlesspay_transfer_ngn', 0) ?: null,
            'boundlesspay_xof_amount' => (float) $ctx->stateValue('boundlesspay_xof_amount', 0) ?: null,
            'boundlesspay_rate' => (float) $ctx->stateValue('boundlesspay_rate', 0) ?: null,
            'boundlesspay_fee_ngn' => (float) $ctx->stateValue('boundlesspay_fee_ngn', 0) ?: null,
            'boundlesspay_quote_id' => (string) $ctx->stateValue('boundlesspay_quote_id', '') ?: null,
            'receive_ngn_display' => (string) $ctx->stateValue('receive_ngn_display', '') ?: null,
            'sendra_quoted_receive_ngn' => (float) $ctx->stateValue('sendra_quoted_receive_ngn', 0) ?: null,
            'rate_display' => (string) $ctx->stateValue('rate_display', '') ?: null,
        ], static fn ($v) => $v !== null && $v !== '');

        if ($cryptoAmount === '' || $asset === '') {
            $this->buttons(
                $ctx,
                "Tap *USDT* or *USDC* to fund this MoMo payout from your Sendra wallet.\n*cancel* stops.",
                [
                    'sell_pick_usdt' => 'USDT',
                    'sell_pick_usdc' => 'USDC',
                ]
            );

            return StepResult::transition('sell', 'asset', $sellCtx, ['action' => 'sell_bp_need_asset']);
        }

        return $executor->finalizeBoundlessPayWalletPayout($ctx, $sellCtx);
    }

    public static function parseReceiverName(string $raw): ?string
    {
        $name = trim(preg_replace('/\s+/', ' ', $raw) ?? '');
        if ($name === '') {
            return null;
        }
        $lower = strtolower($name);
        if (str_starts_with($lower, 'sell_') || in_array($lower, ['cancel', 'menu', 'help', 'usdt', 'usdc'], true)) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $name) ?? '';
        if ($digits !== '' && strlen($digits) >= 8 && strlen($digits) >= (int) (strlen($name) * 0.6)) {
            return null;
        }
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            return null;
        }
        if (preg_match("/^[\\p{L} .'\\-]+$/u", $name) !== 1) {
            return null;
        }

        return $name;
    }

    public static function promptCopy(string $account, string $bankDisplay = ''): string
    {
        $resolved = PayoutRailResolver::resolveFromPhone($account);
        $flag = is_array($resolved) ? (string) ($resolved['flag'] ?? '') : '';
        if ($flag === '') {
            $country = XofCorridorCatalog::countryCodeFromPhone($account)
                ?? KoraCorridorCatalog::countryCodeFromPhone($account);
            if ($country !== null) {
                $meta = XofCorridorCatalog::countryMeta($country) ?? KoraCorridorCatalog::countryMeta($country);
                $flag = is_array($meta) ? (string) ($meta['flag'] ?? '') : '';
            }
        }

        return ($flag !== '' ? "{$flag} " : '')
            . "Who should receive the MoMo payout on `{$account}`"
            . ($bankDisplay !== '' ? " (*{$bankDisplay}*)" : '') . "?\n\n"
            . "Type the *receiver's full name* (as on their MoMo).\n\n"
            . "Type *cancel* to stop.";
    }

    public static function promptCopyZar(string $account, string $bankDisplay = ''): string
    {
        return self::promptCopyBank($account, $bankDisplay, 'ZAR', '🇿🇦');
    }

    public static function promptCopyBank(
        string $account,
        string $bankDisplay = '',
        string $fiat = 'ZAR',
        string $flag = ''
    ): string {
        $fiat = strtoupper(trim($fiat)) ?: 'ZAR';
        $prefix = $flag !== '' ? "{$flag} " : '';

        return $prefix
            . "Who should receive this *{$fiat}* bank payout on `{$account}`"
            . ($bankDisplay !== '' ? " (*{$bankDisplay}*)" : '') . "?\n\n"
            . "Type the *account holder's full name* (exactly as on the bank account).\n\n"
            . "Type *cancel* to stop.";
    }
}
