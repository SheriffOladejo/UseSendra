<?php

declare(strict_types=1);

namespace AptosV2\Steps\Commands;

use AptosV2\Core\AbstractStep;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Support\PasskeyPreference;
use AptosV2\Support\UnifiedPasskeyUrls;
use App\Models\User;

final class OptInPasskeyStep extends AbstractStep
{
    public function handle(StepContext $ctx): StepResult
    {
        /** @var User $users */
        $users = $ctx->services->get('user_model');
        PasskeyPreference::optIn($users, $ctx->from);

        $fresh = $users->findByPhone($ctx->from);
        $user = is_array($fresh) ? $fresh : $ctx->user;

        $this->reply(
            $ctx,
            "✅ *Passkey wallets enabled*\n\n" .
            "Sendra will use Face ID / fingerprint instead of PIN once your passkeys are set up.\n\n" .
            "One setup creates wallets on *Aptos, Stellar & Arc* together.\n\n" .
            "Type *opt out passkey* anytime to switch back to custodial PIN wallets."
        );
        usleep(250000);

        if (UnifiedPasskeyUrls::userHasAllPasskeys($user)) {
            UnifiedPasskeyUrls::promptSetup($ctx->whatsapp(), $ctx->from, $user);

            return StepResult::complete(['action' => 'passkey_opt_in', 'status' => 'ready']);
        }

        UnifiedPasskeyUrls::promptSetup($ctx->whatsapp(), $ctx->from, $user);

        return StepResult::complete(['action' => 'passkey_opt_in', 'status' => 'setup_sent']);
    }
}
