<?php

declare(strict_types=1);

namespace AptosV2\Steps\Commands;

use App\Models\User;
use App\Services\Agent\AgentApiAuth;
use App\Services\Agent\AgentOwnerService;
use AptosV2\Core\AbstractStep;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\AgentDashboardUrls;

final class AgentOwnerStep extends AbstractStep
{
    public function handle(StepContext $ctx): StepResult
    {
        $db = $ctx->db();
        $users = new User($db);
        $owner = new AgentOwnerService($db, $users, new PendingTransactionRepository($db));
        $auth = new AgentApiAuth($db);
        $msg = trim($ctx->message);
        $lower = $ctx->messageLower;

        try {
            if (in_array($lower, ['agents', 'my agents', 'agent dashboard', '/agents'], true)) {
                $url = AgentDashboardUrls::buildDashboardUrl($ctx->from);
                $ctx->whatsapp()->sendCTAUrlButton(
                    $ctx->from,
                    "🤖 *Your Sendra agents*\n\nOpen the dashboard to see balances, spend, merchants paid, and limits. The link expires in 30 minutes.",
                    'Open dashboard',
                    $url
                );

                return StepResult::complete(['action' => 'agents_dashboard']);
            }

            if (preg_match('/^create agent(?:\s+(.+))?$/i', $msg, $m) === 1) {
                $name = trim((string) ($m[1] ?? 'Claude'));
                $created = $owner->createAgent($ctx->from, $name !== '' ? $name : 'Claude');
                $ctx->whatsapp()->sendCTAUrlButton(
                    $ctx->from,
                    "✅ *Agent created:* {$created['name']}\n\nAuthenticate with your passkey to reveal the API key once. Then paste it into Claude MCP.",
                    'Reveal key',
                    (string) $created['reveal_url']
                );

                return StepResult::complete(['action' => 'agent_created']);
            }

            if (preg_match('/^revoke agent\s+(.+)$/i', $msg, $m) === 1) {
                $row = $auth->findOwnedByNameOrId($ctx->from, trim($m[1]));
                if ($row === null) {
                    $this->reply($ctx, 'No active agent matched that name. Type *agents* to open the dashboard.');

                    return StepResult::complete(['action' => 'agent_revoke_miss']);
                }
                $owner->revoke($ctx->from, (string) $row['agent_id']);
                $this->reply($ctx, '🛑 Agent *' . $row['name'] . '* revoked. Its API key no longer works.');

                return StepResult::complete(['action' => 'agent_revoked']);
            }

            if (preg_match('/^agent pause\s+(.+)$/i', $msg, $m) === 1) {
                $row = $auth->findOwnedByNameOrId($ctx->from, trim($m[1]));
                if ($row === null) {
                    $this->reply($ctx, 'No active agent matched that name. Type *agents* to open the dashboard.');

                    return StepResult::complete(['action' => 'agent_pause_miss']);
                }
                $owner->setPaused($ctx->from, (string) $row['agent_id'], true);
                $this->reply($ctx, '⏸️ Agent *' . $row['name'] . '* paused. Resume it from the dashboard.');

                return StepResult::complete(['action' => 'agent_paused']);
            }
        } catch (\InvalidArgumentException $e) {
            $this->reply($ctx, '❌ ' . $e->getMessage());

            return StepResult::complete(['action' => 'agent_owner_error']);
        } catch (\Throwable $e) {
            error_log('AgentOwnerStep: ' . $e->getMessage());
            $this->reply($ctx, '❌ Could not update agents right now. Try again shortly.');

            return StepResult::complete(['action' => 'agent_owner_fail']);
        }

        $url = AgentDashboardUrls::buildDashboardUrl($ctx->from);
        $ctx->whatsapp()->sendCTAUrlButton(
            $ctx->from,
            "Type *agents* to open your dashboard.\nYou can also *create agent Claude*, *revoke agent Claude*, or *agent pause Claude*.\nPaste an https x402 link to pay it with your passkey.",
            'Open dashboard',
            $url
        );

        return StepResult::complete(['action' => 'agents_help']);
    }
}
