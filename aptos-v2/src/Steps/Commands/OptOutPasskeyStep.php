<?php

declare(strict_types=1);

namespace AptosV2\Steps\Commands;

use AptosV2\Core\AbstractStep;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Support\PasskeyPreference;
use App\Models\User;

final class OptOutPasskeyStep extends AbstractStep
{
    public function handle(StepContext $ctx): StepResult
    {
        /** @var User $users */
        $users = $ctx->services->get('user_model');
        PasskeyPreference::optOut($users, $ctx->from);

        $this->reply(
            $ctx,
            "✅ *Switched to custodial PIN wallets*\n\n" .
            "Send, sell, and cash-out now use your Sendra custodial wallets + PIN again.\n\n" .
            "Any passkey wallets you already created stay on file (unchanged) if you want them later.\n" .
            "Type *opt in passkey* to switch back to Face ID / fingerprint."
        );

        return StepResult::complete(['action' => 'passkey_opt_out']);
    }
}
