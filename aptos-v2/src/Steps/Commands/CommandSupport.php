<?php

declare(strict_types=1);

namespace AptosV2\Steps\Commands;

use AptosV2\Core\StepContext;

/**
 * Shared helpers for one-shot command steps.
 */
trait CommandSupport
{
    protected function walletAddress(StepContext $ctx): ?string
    {
        return \AptosV2\Support\AptosAddress::activeFromUser($ctx->user);
    }

    protected function displayName(StepContext $ctx): string
    {
        $name = $ctx->user['username'] ?? null;

        return is_string($name) && trim($name) !== '' ? trim($name) : 'there';
    }
}
