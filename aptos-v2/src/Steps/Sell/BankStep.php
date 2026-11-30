<?php

declare(strict_types=1);

namespace AptosV2\Steps\Sell;

use AptosV2\Core\AbstractStep;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;

/**
 * Collects bank account (`0123456789 GTBank`) then queues PIN.
 */
final class BankStep extends AbstractStep
{
    public function handle(StepContext $ctx): StepResult
    {
        if ($this->wantsCancel($ctx)) {
            $this->reply($ctx, "Cancelled. Type *menu* for options.");

            return StepResult::complete(['action' => 'sell_cancelled']);
        }

        $fiat = strtoupper((string) $ctx->stateValue('fiat', 'NGN'));
        $cleanMsg = trim($ctx->message);

        if ($fiat === 'XOF') {
            /** @var ExecutionService $executor */
            $executor = $ctx->services->get('sell_execution');

            // Phone + network already collected (e.g. send 5 usdc to 228… → network → wallet)
            $presetAccount = preg_replace('/\D/', '', (string) $ctx->stateValue('preset_account', '')) ?? '';
            $presetNetwork = trim((string) $ctx->stateValue('bank_code', ''));
            $walletButtons = ['sell_wallet_stellar', 'sell_wallet_arc', 'sell_wallet_aptos'];
            $justPickedWallet = in_array($ctx->messageLower, $walletButtons, true)
                || in_array($ctx->messageLower, ['stellar', 'arc', 'aptos'], true);

            if ($presetAccount !== '' && $presetNetwork !== '' && ($justPickedWallet || $cleanMsg === '' || $cleanMsg === $presetAccount)) {
                return $executor->finalizeBankAndQueuePin($ctx, $presetAccount, $presetNetwork);
            }

            if (preg_match('/^(\d{8,15})(?:\s+(.+))?$/u', $cleanMsg, $m)) {
                $accountNumber = $m[1];
                $networkGuess = !empty($m[2]) ? trim($m[2]) : (string) $ctx->stateValue('bank_code', 'MTN');

                return $executor->finalizeBankAndQueuePin($ctx, $accountNumber, $networkGuess);
            }

            $example = \AptosV2\Support\XofCorridorCatalog::examplePhone(
                (string) $ctx->stateValue('xof_country', 'TG')
            );
            $this->reply(
                $ctx,
                "Enter your MoMo phone number (8–15 digits, with country code).\nExample: `{$example}`\n\nType *cancel* to stop."
            );

            return StepResult::stay(['action' => 'sell_bank_format']);
        }

        if (!preg_match('/^(\d{8,15})\s+(.+)$/u', $cleanMsg, $m)) {
            $example = $fiat === 'KES'
                ? "Use: `0758901726 Mpesa` or `0758901726 KCB`"
                : "Use: `0123456789 BankName` (NGN bank), or MoMo with country code "
                    . "e.g. `233241234567 MTN` / `22890123456 Moov`";

            $this->reply(
                $ctx,
                "{$example}.\nType *cancel* to stop."
            );

            return StepResult::stay(['action' => 'sell_bank_format']);
        }

        /** @var ExecutionService $executor */
        $executor = $ctx->services->get('sell_execution');

        return $executor->finalizeBankAndQueuePin($ctx, $m[1], trim($m[2]));
    }
}
