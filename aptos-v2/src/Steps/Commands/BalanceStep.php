<?php

declare(strict_types=1);

namespace AptosV2\Steps\Commands;

use AptosV2\Core\AbstractStep;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Support\AptosBalanceService;
use AptosV2\Support\WalletChoice;

final class BalanceStep extends AbstractStep
{
    use CommandSupport;

    public function handle(StepContext $ctx): StepResult
    {
        $wallet = $this->walletAddress($ctx);
        if ($wallet === null) {
            $this->reply($ctx, "❌ No wallet found for your account.\n\nType *hi* to get started.");

            return StepResult::complete(['action' => 'balance', 'error' => 'no_wallet']);
        }

        $this->reply($ctx, '💰 Fetching your balance...');

        $usdc = 0.0;
        $usdt = 0.0;
        $gotAny = false;
        $anyFailed = false;
        $sections = [];

        /** @var AptosBalanceService $balances */
        $balances = $ctx->services->get('aptos_balance');
        $row = $balances->fetch($wallet);
        if ($row !== null) {
            $gotAny = true;
            $aptUsdc = self::parseAmount($row['USDC'] ?? '0');
            $aptUsdt = self::parseAmount($row['USDT'] ?? '0');
            $usdc += $aptUsdc;
            $usdt += $aptUsdt;
            $sections[] = '*' . WalletChoice::label(WalletChoice::APTOS) . "*\n"
                . '💵 USDC: *$' . self::fmt($aptUsdc) . "*\n"
                . '💵 USDT: *$' . self::fmt($aptUsdt) . '*';
        } else {
            $anyFailed = true;
            $sections[] = '*' . WalletChoice::label(WalletChoice::APTOS) . "*\n_temporarily unavailable_";
        }

        $stellarAddr = \AptosV2\Support\StellarAddress::activeFromUser($ctx->user);
        if ($stellarAddr !== null) {
            /** @var \AptosV2\Support\StellarBalanceService $stellarBal */
            $stellarBal = $ctx->services->get('stellar_balance');
            $srow = $stellarBal->fetch($stellarAddr);
            if ($srow !== null) {
                $gotAny = true;
                $sUsdc = self::parseAmount($srow['USDC'] ?? '0');
                $sUsdt = self::parseAmount($srow['USDT'] ?? '0');
                $usdc += $sUsdc;
                $usdt += $sUsdt;
                $sections[] = '*' . WalletChoice::label(WalletChoice::STELLAR) . "*\n"
                    . '💵 USDC: *$' . self::fmt($sUsdc) . "*\n"
                    . '💵 USDT: *$' . self::fmt($sUsdt) . '*';
            } else {
                $anyFailed = true;
                $sections[] = '*' . WalletChoice::label(WalletChoice::STELLAR) . "*\n_temporarily unavailable_";
            }
        }

        $arcAddr = \AptosV2\Support\ArcAddress::activeFromUser($ctx->user);
        if ($arcAddr !== null) {
            /** @var \AptosV2\Support\ArcBalanceService $arcBal */
            $arcBal = $ctx->services->get('arc_balance');
            $arow = $arcBal->fetch($arcAddr);
            if ($arow !== null) {
                $gotAny = true;
                $aUsdc = self::parseAmount($arow['USDC'] ?? '0');
                $usdc += $aUsdc;
                $sections[] = '*' . WalletChoice::label(WalletChoice::ARC) . "*\n"
                    . '💵 USDC: *$' . self::fmt($aUsdc) . '*';
            } else {
                $anyFailed = true;
                $sections[] = '*' . WalletChoice::label(WalletChoice::ARC) . "*\n_temporarily unavailable_";
            }
        }

        if (!$gotAny) {
            $this->reply($ctx, '❌ Failed to fetch balance. Please try again.');

            return StepResult::complete(['action' => 'balance', 'error' => 'fetch_failed']);
        }

        $note = $anyFailed
            ? "\n\n_Note: some networks were temporarily unavailable; totals may be incomplete._"
            : '';

        $this->reply(
            $ctx,
            "*💰 Your Wallet Balance*\n\n" .
            implode("\n\n", $sections) . "\n\n" .
            "*Total*\n" .
            '💵 USDC: *$' . self::fmt($usdc) . "*\n" .
            '💵 USDT: *$' . self::fmt($usdt) . "*\n\n" .
            '_Updated: ' . date('M d, Y g:i A') . '_' .
            $note
        );

        return StepResult::complete([
            'action' => 'balance',
            'partial_failure' => $anyFailed,
        ]);
    }

    private static function parseAmount(string $raw): float
    {
        return (float) str_replace(',', '', $raw);
    }

    private static function fmt(float $amount): string
    {
        return number_format($amount, 2);
    }
}
