<?php

declare(strict_types=1);

namespace AptosV2\Steps\Sell;

use App\Services\SendraBoundlessPayRampService;
use AptosV2\Core\AbstractStep;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Services\NairaSizingResult;
use AptosV2\Services\NairaSizingService;

/**
 * USDT/USDC pick for fixed-NGN send-naira cash-out.
 * BoundlessPay XOF skips crypto sizing and opens NGN VA funding instead.
 */
final class AssetStep extends AbstractStep
{
    public function handle(StepContext $ctx): StepResult
    {
        if ($this->wantsCancel($ctx)) {
            $this->reply($ctx, "Cancelled. Type *menu* for options.");

            return StepResult::complete(['action' => 'sell_cancelled']);
        }

        $fiat = strtoupper((string) $ctx->stateValue('fiat', 'NGN'));
        $rail = strtolower((string) $ctx->stateValue('payout_rail', ''));
        $isBoundlessXof = ($fiat === 'XOF' || $rail === 'boundlesspay' || $rail === 'boundless')
            && $rail !== 'kora' && $rail !== 'korapay'
            && SendraBoundlessPayRampService::isXofRail();

        // BoundlessPay XOF: never size crypto here — collect receiver name (or open VA if already set).
        if ($isBoundlessXof) {
            $account = (string) $ctx->stateValue('preset_account', $ctx->stateValue('account_number', ''));
            $bankDisplay = (string) $ctx->stateValue('bank_name', $ctx->stateValue('preset_bank_guess', 'MoMo'));
            $existingName = trim((string) $ctx->stateValue('account_name', ''));
            if ($existingName === '' || strcasecmp($existingName, 'MoMo User') === 0) {
                $this->reply($ctx, ReceiverNameStep::promptCopy($account, $bankDisplay));

                return StepResult::transition('sell', 'receiver_name', [
                    'fiat' => 'XOF',
                    'target_receive_ngn' => (float) $ctx->stateValue('target_receive_ngn', 0),
                    'preset_account' => $account,
                    'account_number' => $account,
                    'preset_bank_guess' => (string) $ctx->stateValue('preset_bank_guess', $bankDisplay),
                    'bank_code' => (string) $ctx->stateValue('bank_code', ''),
                    'bank_name' => $bankDisplay,
                    'xof_country' => (string) $ctx->stateValue('xof_country', ''),
                    'payout_rail' => 'boundlesspay',
                    'funding_rail' => 'boundlesspay_va',
                ], ['action' => 'sell_receiver_name_prompt']);
            }

            $sellCtx = [
                'fiat' => 'XOF',
                'target_receive_ngn' => (float) $ctx->stateValue('target_receive_ngn', 0),
                'preset_account' => $account,
                'account_number' => $account,
                'preset_bank_guess' => (string) $ctx->stateValue('preset_bank_guess', $bankDisplay),
                'bank_code' => (string) $ctx->stateValue('bank_code', ''),
                'bank_name' => $bankDisplay,
                'account_name' => $existingName,
                'xof_country' => (string) $ctx->stateValue('xof_country', ''),
                'payout_rail' => 'boundlesspay',
                'funding_rail' => 'boundlesspay_va',
            ];
            /** @var ExecutionService $execution */
            $execution = $ctx->services->get('sell_execution');

            return $execution->finalizeBoundlessPayXofVaFunding($ctx, $sellCtx);
        }

        $asset = $this->parseAsset($ctx->messageLower);
        if ($asset === null) {
            $this->buttons(
                $ctx,
                "Tap *USDT* or *USDC*, or type *USDT* / *USDC*.\n*cancel* stops.",
                [
                    'sell_pick_usdt' => 'USDT',
                    'sell_pick_usdc' => 'USDC',
                ]
            );

            return StepResult::stay(['action' => 'sell_send_naira_asset_reprompt']);
        }

        $targetNgn = (float) $ctx->stateValue('target_receive_ngn', 0);

        /** @var NairaSizingService $sizing */
        $sizing = $ctx->services->get('sell_naira_sizing');
        $sized = $sizing->solve($ctx, $asset, $targetNgn);

        if ($sized === NairaSizingResult::LEGACY_REQUIRED || $sized === null) {
            if ($sized === NairaSizingResult::LEGACY_REQUIRED) {
                $this->reply($ctx, '❌ Could not size this cash-out automatically. Try again, or *sell 5 USDC*.');
            }

            return StepResult::stay(['action' => 'sell_send_naira_sizing_failed']);
        }

        /** @var ExecutionService $execution */
        $execution = $ctx->services->get('sell_execution');

        return $execution->finalizeSendNairaAfterSizing($ctx, $sized);
    }

    private function parseAsset(string $messageLower): ?string
    {
        if ($messageLower === 'sell_pick_usdt' || $messageLower === 'usdt' || $messageLower === 'usdt0') {
            return 'USDT';
        }
        if ($messageLower === 'sell_pick_usdc' || $messageLower === 'usdc') {
            return 'USDC';
        }

        return null;
    }
}
