<?php

declare(strict_types=1);

namespace AptosV2\Steps\Sell;

use AptosV2\Core\AbstractStep;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Support\AptosBalanceService;

use AptosV2\Support\PhoneNormalizer;
use AptosV2\Support\WalletChoice;

/**
 * Sell flow entry — `sell` or `sell 5 USDC` / `sell 1 USDT on stellar` one-liner.
 */
final class EntryStep extends AbstractStep
{
    public function handle(StepContext $ctx): StepResult
    {
        if ($block = Guard::entryBlock($ctx, $ctx->whatsapp())) {
            return $block;
        }

        $fiat = PhoneNormalizer::resolveFiat($ctx->from);

        $oneLiner = CryptoIntentParser::parseOneLiner($ctx->message);
        if ($oneLiner !== null) {
            return $this->beginCryptoSell(
                $ctx,
                $oneLiner['amount'],
                $oneLiner['asset'],
                $fiat,
                isset($oneLiner['chain']) ? (string) $oneLiner['chain'] : null
            );
        }

        if ($ctx->messageLower === 'sell' || str_starts_with($ctx->messageLower, 'sell_fiat_')) {
            $bankDesc = match ($fiat) {
                'KES' => 'M-Pesa or bank',
                'TZS' => 'Tanzania MoMo',
                'EGP' => 'Egypt MoMo',
                'XOF' => 'MoMo account',
                default => 'bank',
            };
            $exampleMsg = match ($fiat) {
                'KES' => '• Reply format: *0758901726 Mpesa*',
                'TZS' => "• Tanzania MoMo: *send 10000 tzs to 255712345678*\n• Or from wallet: *send 5 usdc to 255712345678*",
                'EGP' => "• Egypt MoMo: *send 100 egp to 201012345678*\n• Or from wallet: *send 5 usdc to 201012345678*",
                'XOF' => "• XOF MoMo: *send 2000 xof to 22890123456*\n• Or from wallet: *send 5 usdc to 22890123456*",
                default => "• Naira payout: *send 1000 naira to 0123456789 GTBank*\n"
                    . "• Ghana MoMo: *send 50 ghs to 233241234567*\n"
                    . "• Ghana bank: *send 50 ghs to 1234567890 Absa*\n"
                    . "• Kenya MoMo: *send 1000 kes to 254712345678*\n"
                    . "• Kenya bank: *send 1000 kes to 1234567890 Equity*\n"
                    . "• Tanzania MoMo: *send 10000 tzs to 255712345678*\n"
                    . "• South Africa: *send 500 zar to 1234567890 Absa*",
            };

            $this->reply(
                $ctx,
                "Cash out to your {$bankDesc}.\n\n" .
                "• Crypto amount: *5 USDC* or *1 USDT*\n" .
                "{$exampleMsg}\n\n" .
                'Type *cancel* to stop.'
            );

            return StepResult::transition('sell', 'amount', ['fiat' => $fiat], ['action' => 'sell_amount_prompt']);
        }

        $this->reply(
            $ctx,
            "Cash out needs a clearer amount.\n\n" .
            "Try *sell 5 USDC*, *sell 1 USDT on stellar*, or `send 1000 naira to 0123456789 GTBank`."
        );

        return StepResult::complete(['action' => 'sell_unknown']);
    }

    private function beginCryptoSell(
        StepContext $ctx,
        string $amountStr,
        string $asset,
        string $fiat = 'NGN',
        ?string $chain = null
    ): StepResult {
        $state = [
            'fiat' => $fiat,
            'crypto_amount' => $amountStr,
            'asset' => $asset,
        ];

        if ($chain !== null && $chain !== '') {
            return (new WalletStep())->handle($ctx->withState($state)->withMessage($chain));
        }

        WalletChoice::prompt($ctx, "Cash out *{$amountStr} {$asset}* from which wallet?");

        return StepResult::transition('sell', 'wallet', $state, ['action' => 'sell_wallet_prompt']);
    }
}
