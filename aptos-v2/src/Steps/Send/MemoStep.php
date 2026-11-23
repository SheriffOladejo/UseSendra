<?php

declare(strict_types=1);

namespace AptosV2\Steps\Send;

use AptosV2\Core\AbstractStep;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Support\StellarMemo;

/**
 * Optional Stellar memo before confirming an external G/C send.
 */
final class MemoStep extends AbstractStep
{
    public function handle(StepContext $ctx): StepResult
    {
        if ($this->wantsCancel($ctx)) {
            $this->reply($ctx, 'Cancelled. Type *menu* for options.');

            return StepResult::complete(['action' => 'send_cancelled']);
        }

        $amount = (string) $ctx->stateValue('amount', '');
        $currency = (string) $ctx->stateValue('currency', '');
        $recipient = (string) $ctx->stateValue('recipient', '');
        $chain = (string) $ctx->stateValue('chain', 'stellar');
        $recipientName = $ctx->stateValue('recipient_name');
        $recipientName = is_string($recipientName) && $recipientName !== '' ? $recipientName : null;

        if ($amount === '' || $currency === '' || $recipient === '') {
            $this->reply($ctx, '⚠️ Send session expired. Start again with e.g. `send 10 USDC to G…`.');

            return StepResult::complete(['action' => 'send_memo_state_invalid']);
        }

        $memo = null;
        if (!StellarMemo::isSkipMessage($ctx->messageLower)) {
            $memo = StellarMemo::normalize($ctx->message);
            if ($memo === null && trim($ctx->message) !== '') {
                $this->buttons(
                    $ctx,
                    "That memo looks invalid.\n\n"
                    . "Send a *memo id* (numbers) or *memo text* (up to 28 characters),\n"
                    . 'or tap *Skip* if none is required.',
                    ['send_memo_skip' => 'Skip']
                );

                return StepResult::stay(['action' => 'send_memo_reprompt']);
            }
        }

        /** @var ExecutionService $executor */
        $executor = $ctx->services->get('send_execution');

        return $executor->queueAfterMemo($ctx, [
            'amount' => $amount,
            'currency' => $currency,
            'recipient' => $recipient,
            'chain' => $chain,
            'recipient_name' => $recipientName,
            'stellar_memo' => $memo,
            'memo_prompted' => true,
        ]);
    }
}
