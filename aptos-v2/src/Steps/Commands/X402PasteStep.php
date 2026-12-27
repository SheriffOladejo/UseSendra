<?php

declare(strict_types=1);

namespace AptosV2\Steps\Commands;

use App\Models\User;
use App\Services\Agent\AgentOwnerService;
use AptosV2\Core\AbstractStep;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\X402PasteIntent;

final class X402PasteStep extends AbstractStep
{
    public function handle(StepContext $ctx): StepResult
    {
        $parsed = X402PasteIntent::parse($ctx->message);
        if ($parsed === null) {
            $this->reply($ctx, 'Paste an https x402 link to start a passkey payment.');

            return StepResult::complete(['action' => 'x402_paste_miss']);
        }

        $db = $ctx->db();
        $owner = new AgentOwnerService($db, new User($db), new PendingTransactionRepository($db));

        try {
            $started = $owner->startWhatsAppX402Pay(
                $ctx->from,
                $parsed['url'],
                $parsed['agent'],
                $ctx->whatsapp()
            );
        } catch (\InvalidArgumentException $e) {
            $this->reply($ctx, '❌ ' . $e->getMessage());

            return StepResult::complete(['action' => 'x402_paste_rejected']);
        } catch (\RuntimeException $e) {
            error_log('X402PasteStep: ' . $e->getMessage());
            $msg = $e->getMessage();
            if (str_starts_with($msg, 'x402 ')) {
                $this->reply($ctx, '❌ Could not read that x402 page. Check the link and try again.');
            } else {
                $this->reply($ctx, '❌ Could not start that x402 payment right now. Try again shortly.');
            }

            return StepResult::complete(['action' => 'x402_paste_fail']);
        } catch (\Throwable $e) {
            error_log('X402PasteStep: ' . $e->getMessage());
            $this->reply($ctx, '❌ Could not start that x402 payment right now. Try again shortly.');

            return StepResult::complete(['action' => 'x402_paste_fail']);
        }

        $alreadyUnlocked = !empty($started['already_unlocked'])
            || !empty($started['result']['already_unlocked']);
        if ($alreadyUnlocked) {
            $this->reply($ctx, 'That link is already unlocked. No payment is needed.');

            return StepResult::complete(['action' => 'x402_already_unlocked']);
        }

        return StepResult::complete([
            'action' => 'x402_paste_started',
            'intent_id' => $started['id'] ?? null,
        ]);
    }
}
