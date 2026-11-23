<?php

declare(strict_types=1);

namespace AptosV2\Steps\Commands;

use AptosV2\Core\AbstractStep;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Support\ArcAddress;
use AptosV2\Support\PasskeyPreference;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarReceive;

final class ReceiveStep extends AbstractStep
{
    use CommandSupport;

    public function handle(StepContext $ctx): StepResult
    {
        // Aptos
        if (PasskeyPreference::promptSetupIfNeeded($ctx, PasskeyPreference::CHAIN_APTOS)) {
            // CTA sent — finish Aptos passkey before using that deposit address
        } else {
            $wallet = $this->walletAddress($ctx);
            if ($wallet === null) {
                $this->reply($ctx, "❌ No wallet found. Type *hi* to create one.");

                return StepResult::complete(['action' => 'receive', 'error' => 'no_wallet']);
            }

            $this->reply($ctx, '💳 *Your Deposit Address*');
            usleep(300000);
            $this->reply($ctx, $wallet);
            usleep(300000);
            $this->reply(
                $ctx,
                "*📋 Aptos:*\n" .
                "• Copy the address above\n" .
                "• Send *USDC or USDT* on the *Aptos network* only\n" .
                "• Wrong network = lost funds"
            );
        }

        // Stellar
        if (PasskeyPreference::promptSetupIfNeeded($ctx, PasskeyPreference::CHAIN_STELLAR)) {
            // CTA sent for Stellar passkey
        } else {
            $memo = StellarReceive::memoFromUser($ctx->user);
            if ($memo === null && (
                \AptosV2\Support\StellarWalletService::hasAddress($ctx->user)
                || StellarAddress::passkeyFromUser($ctx->user) !== null
            )) {
                /** @var \AptosV2\Support\StellarWalletService $svc */
                $svc = $ctx->services->get('stellar_wallet');
                if (\AptosV2\Support\StellarWalletService::hasAddress($ctx->user)) {
                    $out = $svc->provision($ctx->from, $ctx->user);
                    $memo = isset($out['stellar_deposit_memo']) ? (string) $out['stellar_deposit_memo'] : null;
                } else {
                    /** @var \App\Models\User $users */
                    $users = $ctx->services->get('user_model');
                    $memo = StellarReceive::assignMemo($users, $ctx->from, $ctx->user);
                }
            }
            if ($memo !== null && $memo !== '') {
                usleep(250000);
                $this->reply($ctx, '💳 *Your Stellar deposit*');
                usleep(250000);
                StellarReceive::sendCopyableDeposit(
                    $ctx->whatsapp(),
                    $ctx->from,
                    $memo,
                    StellarAddress::activeFromUser($ctx->user)
                );
            }
        }

        // Arc
        if (PasskeyPreference::promptSetupIfNeeded($ctx, PasskeyPreference::CHAIN_ARC)) {
            // CTA sent for Arc passkey
        } else {
            $arcAddr = ArcAddress::activeFromUser($ctx->user);
            if ($arcAddr === null && ArcAddress::passkeyFromUser($ctx->user) === null) {
                /** @var \AptosV2\Support\ArcWalletService $arc */
                $arc = $ctx->services->get('arc_wallet');
                $out = $arc->provision($ctx->from, $ctx->user);
                $arcAddr = isset($out['arc_address']) ? (string) $out['arc_address'] : null;
            }
            if ($arcAddr !== null && $arcAddr !== '') {
                usleep(250000);
                $this->reply($ctx, '💳 *Your Arc deposit*');
                usleep(250000);
                $this->reply($ctx, $arcAddr);
                usleep(250000);
                $this->reply($ctx, "Send *USDC on Arc* only.\nWrong network = lost funds.");
            }
        }

        return StepResult::complete(['action' => 'receive']);
    }
}
