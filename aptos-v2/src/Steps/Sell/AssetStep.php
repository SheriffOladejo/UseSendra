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
 * USDT/USDC pick for fixed-fiat send-cash-out (NGN bank, Kora MoMo, BoundlessPay XOF).
 */
final class AssetStep extends AbstractStep
{
    public function handle(StepContext $ctx): StepResult
    {
        if ($this->wantsCancel($ctx)) {
            $this->reply($ctx, "Cancelled. Type *menu* for options.");

            return StepResult::complete(['action' => 'sell_cancelled']);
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

        $rail = strtolower((string) ($sized['payout_rail'] ?? $ctx->stateValue('payout_rail', '')));
        $fiat = strtoupper((string) ($sized['fiat'] ?? $ctx->stateValue('fiat', 'NGN')));
        $isBoundlessXof = ($fiat === 'XOF' || $rail === 'boundlesspay' || $rail === 'boundless')
            && $rail !== 'kora' && $rail !== 'korapay'
            && SendraBoundlessPayRampService::isXofRail();

        /** @var ExecutionService $execution */
        $execution = $ctx->services->get('sell_execution');

        if ($isBoundlessXof) {
            $account = (string) ($sized['preset_account'] ?? $ctx->stateValue('preset_account', $ctx->stateValue('account_number', '')));
            $bankDisplay = (string) ($sized['bank_name'] ?? $ctx->stateValue('bank_name', $ctx->stateValue('preset_bank_guess', 'MoMo')));
            $existingName = trim((string) ($sized['account_name'] ?? $ctx->stateValue('account_name', '')));
            $merged = array_merge($sized, [
                'payout_rail' => 'boundlesspay',
                'funding_rail' => 'boundlesspay_wallet',
                'fiat' => 'XOF',
                'account_number' => $account !== '' ? $account : (string) ($sized['account_number'] ?? ''),
                'bank_name' => $bankDisplay,
            ]);

            if ($existingName === '' || strcasecmp($existingName, 'MoMo User') === 0) {
                $this->reply($ctx, ReceiverNameStep::promptCopy($account, $bankDisplay));

                return StepResult::transition('sell', 'receiver_name', $merged, ['action' => 'sell_receiver_name_prompt']);
            }

            $merged['account_name'] = $existingName;

            return $execution->finalizeBoundlessPayWalletPayout($ctx, $merged);
        }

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
