<?php

declare(strict_types=1);

namespace AptosV2\Steps\Buy;

use App\Services\SendraBuyRampService;
use App\Services\WhatsAppService;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\CustodialMigration;

/**
 * Shared buy entry guards.
 */
final class Guard
{
    public static function entryBlock(StepContext $ctx, WhatsAppService $whatsapp): ?StepResult
    {
        $hold = \App\Services\SendraTxMonitorService::blockMessage($ctx->db(), $ctx->from);
        if ($hold !== null) {
            $whatsapp->sendMessage($ctx->from, $hold);

            return StepResult::complete(['action' => 'activity_hold']);
        }

        if (\AptosV2\Support\AptosAddress::activeFromUser($ctx->user) === null
            && \AptosV2\Support\AptosAddress::fromUser($ctx->user) === null
            && \AptosV2\Support\AptosAddress::passkeyFromUser($ctx->user) === null
        ) {
            $whatsapp->sendMessage($ctx->from, '❌ No wallet on file. Type *hi* to get started.');

            return StepResult::complete(['action' => 'buy_blocked']);
        }

        if (!empty($ctx->user['pending_tx_id'])) {
            $whatsapp->sendMessage(
                $ctx->from,
                '⚠️ You already have a pending transaction. Tap *Enter PIN* on our last message, or type *cancel*.'
            );

            return StepResult::complete(['action' => 'buy_pending_exists']);
        }

        $pendingRepo = new PendingTransactionRepository($ctx->db());
        if (CustodialMigration::interceptIfNeeded($whatsapp, new \App\Models\User($ctx->db()), $pendingRepo, $ctx->from, $ctx->user)) {
            return StepResult::complete(['action' => 'migration_required']);
        }


        $buySvc = new SendraBuyRampService();
        $centiivOk = $buySvc->isCentiivConfigured();
        $dayaOk = \App\Services\SendraAptosRamp::usesDayaForAptos();
        if (!$centiivOk && !$dayaOk) {
            $whatsapp->sendMessage(
                $ctx->from,
                "❌ Buy isn't available right now. Try again later or email support@usesendra.com"
            );

            return StepResult::complete(['action' => 'buy_unconfigured']);
        }

        return null;
    }

    public static function providerConfiguredOrExit(StepContext $ctx, WhatsAppService $whatsapp): ?StepResult
    {
        $dest = strtolower((string) $ctx->stateValue('dest_chain', 'aptos'));
        if ($dest === 'aptos' && \App\Services\SendraAptosRamp::usesDayaForAptos()) {
            return null;
        }
        $buySvc = new SendraBuyRampService();
        if (!$buySvc->isCentiivConfigured()) {
            $whatsapp->sendMessage($ctx->from, '❌ Buy is temporarily unavailable. Try again later.');

            return StepResult::complete(['action' => 'buy_unconfigured']);
        }

        return null;
    }

    /** @deprecated use providerConfiguredOrExit */
    public static function centiivConfiguredOrExit(StepContext $ctx, WhatsAppService $whatsapp): ?StepResult
    {
        return self::providerConfiguredOrExit($ctx, $whatsapp);
    }
}
