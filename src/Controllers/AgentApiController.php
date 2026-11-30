<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\User;
use App\Services\Agent\AgentApiAuth;
use App\Services\Agent\AgentIntentService;
use App\Services\Agent\AgentReadService;
use App\Services\WebhookAuthService;
use App\Services\WhatsAppService;
use AptosV2\Persistence\PendingTransactionRepository;
use PDO;

final class AgentApiController
{
    private AgentApiAuth $auth;
    private AgentReadService $reads;
    private AgentIntentService $intents;
    private User $users;

    public function __construct(private PDO $db, private WhatsAppService $whatsapp)
    {
        $this->auth = new AgentApiAuth($db);
        $this->reads = new AgentReadService();
        $this->users = new User($db);
        $this->intents = new AgentIntentService(
            $db,
            $this->users,
            new PendingTransactionRepository($db),
            $whatsapp
        );
    }

    public function handle(string $method, string $path): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }

        $segments = array_values(array_filter(explode('/', trim($path, '/'))));
        // Expect /v1/...
        if (($segments[0] ?? '') !== 'v1') {
            $this->json(['error' => 'Not found'], 404);
            return;
        }
        array_shift($segments);
        $resource = $segments[0] ?? '';

        try {
            // Internal: create / revoke agents
            if ($resource === 'agents' && $method === 'POST' && ($segments[1] ?? '') === '') {
                $this->requireInternal();
                $body = $this->jsonBody();
                $created = $this->auth->create(
                    (string) ($body['user_phone'] ?? ''),
                    (string) ($body['name'] ?? 'agent'),
                    !empty($body['allow_autonomous'])
                );
                $this->json([
                    'agent_id' => $created['agent_id'],
                    'api_key' => $created['api_key'],
                    'user_phone' => $created['user_phone'],
                    'allow_autonomous' => $created['allow_autonomous'],
                    'warning' => 'Store api_key now; it is shown only once.',
                ], 201);
                return;
            }
            if ($resource === 'agents' && $method === 'POST' && ($segments[2] ?? '') === 'revoke') {
                $this->requireInternal();
                $agentId = (string) ($segments[1] ?? '');
                $ok = $this->auth->revoke($agentId);
                $this->json(['revoked' => $ok, 'agent_id' => $agentId]);
                return;
            }

            $agent = $this->auth->authenticate($_SERVER['HTTP_AUTHORIZATION'] ?? null);
            if ($agent === null) {
                $this->json(['error' => 'Unauthorized'], 401);
                return;
            }

            $user = $this->users->findByPhone($agent['user_phone']);
            if (!is_array($user)) {
                $this->json(['error' => 'Owner account not found'], 404);
                return;
            }

            if ($method === 'GET' && $resource === 'me') {
                $this->json([
                    'agent_id' => $agent['agent_id'],
                    'name' => $agent['name'],
                    'user_phone' => $agent['user_phone'],
                    'allow_autonomous' => $agent['allow_autonomous'],
                ]);
                return;
            }

            if ($method === 'GET' && $resource === 'balances') {
                $this->json($this->reads->balances($user));
                return;
            }

            if ($method === 'GET' && $resource === 'addresses') {
                $this->json($this->reads->addresses($user));
                return;
            }

            if ($method === 'GET' && $resource === 'intents' && isset($segments[1]) && $segments[1] !== '') {
                $this->json($this->intents->get($agent, $segments[1]));
                return;
            }

            if ($method === 'POST' && $resource === 'intents') {
                $action = $segments[1] ?? '';
                $body = $this->jsonBody();
                $idemHeader = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
                if ($idemHeader !== '' && empty($body['idempotency_key'])) {
                    $body['idempotency_key'] = $idemHeader;
                }
                if ($action === 'send') {
                    $this->json($this->intents->createSend($agent, $body), 201);
                    return;
                }
                if ($action === 'x402') {
                    $this->json($this->intents->createX402($agent, $body), 201);
                    return;
                }
                if ($action !== '' && ($segments[2] ?? '') === 'cancel') {
                    $this->json($this->intents->cancel($agent, $action));
                    return;
                }
                if ($action !== '' && ($segments[2] ?? '') === 'notify') {
                    $this->json($this->intents->notify($agent, $action));
                    return;
                }
                $this->json(['error' => 'Unknown intent action'], 404);
                return;
            }

            $this->json(['error' => 'Not found'], 404);
        } catch (\InvalidArgumentException $e) {
            $this->json(['error' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            error_log('AgentApiController: ' . $e->getMessage());
            $this->json(['error' => 'Internal server error'], 500);
        }
    }

    private function requireInternal(): void
    {
        // Public docs use X-Agents-Admin-Secret / SENDRA_AGENTS_ADMIN_SECRET.
        // X-Internal-Secret remains accepted for Sendra-internal callers.
        $provided = trim((string) (
            $_SERVER['HTTP_X_AGENTS_ADMIN_SECRET']
            ?? $_SERVER['HTTP_X_INTERNAL_SECRET']
            ?? ''
        ));
        $expected = trim((string) (
            $_ENV['SENDRA_AGENTS_ADMIN_SECRET']
            ?? getenv('SENDRA_AGENTS_ADMIN_SECRET')
            ?: ''
        ));
        if ($expected === '') {
            $expected = WebhookAuthService::internalApiSecret();
        }
        if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
            $this->json(['error' => 'Forbidden'], 403);
            exit;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        if (strlen($raw) > 64_000) {
            throw new \InvalidArgumentException('Request body too large');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \InvalidArgumentException('Invalid JSON body');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(array $payload, int $code = 200): void
    {
        http_response_code($code);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
