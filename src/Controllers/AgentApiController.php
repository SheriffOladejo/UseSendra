<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\User;
use App\Services\Agent\AgentApiAuth;
use App\Services\Agent\AgentIntentService;
use App\Services\Agent\AgentMerchantDomain;
use App\Services\Agent\AgentPolicyException;
use App\Services\Agent\AgentPolicyService;
use App\Services\Agent\AgentReadService;
use App\Services\Agent\AgentWalletService;
use App\Services\WebhookAuthService;
use App\Services\WhatsAppService;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\PhoneNormalizer;
use AptosV2\Support\StellarAddress;
use PDO;

final class AgentApiController
{
    private AgentApiAuth $auth;
    private AgentReadService $reads;
    private AgentIntentService $intents;
    private AgentPolicyService $policy;
    private AgentWalletService $wallets;
    private User $users;

    public function __construct(private PDO $db, private WhatsAppService $whatsapp)
    {
        $this->auth = new AgentApiAuth($db);
        $this->reads = new AgentReadService();
        $this->users = new User($db);
        $this->policy = new AgentPolicyService($db);
        $this->wallets = new AgentWalletService($db);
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
        if (($segments[0] ?? '') !== 'v1') {
            $this->json(['error' => 'Not found'], 404);
            return;
        }
        array_shift($segments);
        $resource = $segments[0] ?? '';

        try {
            if ($resource === 'agents' && $method === 'POST' && ($segments[1] ?? '') === '') {
                $this->requireInternal();
                $body = $this->jsonBody();
                $created = $this->auth->create(
                    (string) ($body['user_phone'] ?? ''),
                    (string) ($body['name'] ?? 'agent'),
                    !empty($body['allow_autonomous']),
                    $body
                );
                $row = $this->policy->loadAgent($created['agent_id']) ?? [];
                $this->json([
                    'agent_id' => $created['agent_id'],
                    'api_key' => $created['api_key'],
                    'user_phone' => $created['user_phone'],
                    'allow_autonomous' => $created['allow_autonomous'],
                    'policy' => $this->policy->presentPolicy($row),
                    'agent_wallet' => $this->wallets->present($created['agent_id']),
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
            if ($resource === 'agents' && ($segments[1] ?? '') !== '' && ($segments[2] ?? '') === 'policy'
                && in_array($method, ['PATCH', 'POST', 'PUT'], true)
            ) {
                $this->requireInternal();
                $agentId = (string) $segments[1];
                $body = $this->jsonBody();
                $this->policy->updateLimits(
                    $agentId,
                    isset($body['max_per_tx_usd']) ? (string) $body['max_per_tx_usd'] : null,
                    isset($body['daily_limit_usd']) ? (string) $body['daily_limit_usd'] : null
                );
                if (array_key_exists('paused', $body)) {
                    $this->policy->setPaused($agentId, !empty($body['paused']));
                }
                if (array_key_exists('allow_autonomous', $body)) {
                    $on = !empty($body['allow_autonomous']);
                    $this->policy->setAllowAutonomous($agentId, $on);
                    if ($on) {
                        $row = $this->policy->loadAgent($agentId);
                        $this->wallets->provision($agentId, (string) ($row['user_phone'] ?? 'agent'));
                    }
                }
                $row = $this->policy->loadAgent($agentId) ?? [];
                $this->json(['agent_id' => $agentId, 'policy' => $this->policy->presentPolicy($row)]);
                return;
            }
            if ($resource === 'agents' && ($segments[1] ?? '') !== '' && ($segments[2] ?? '') === 'merchants') {
                $this->requireInternal();
                $agentId = (string) $segments[1];
                if ($method === 'PUT' || $method === 'POST') {
                    $body = $this->jsonBody();
                    $address = $this->resolveMerchantKey((string) ($body['address'] ?? $body['recipient'] ?? $body['domain'] ?? ''));
                    $this->policy->addMerchant($agentId, $address, (string) ($body['label'] ?? ''));
                    $this->json(['ok' => true, 'merchants' => $this->policy->listMerchants($agentId)]);
                    return;
                }
                if ($method === 'DELETE') {
                    $body = $this->jsonBody();
                    $address = (string) ($body['address'] ?? $body['domain'] ?? ($_GET['address'] ?? $_GET['domain'] ?? ''));
                    $ok = $this->policy->removeMerchant($agentId, $address);
                    $this->json(['removed' => $ok, 'merchants' => $this->policy->listMerchants($agentId)]);
                    return;
                }
                if ($method === 'GET') {
                    $this->json(['merchants' => $this->policy->listMerchants($agentId)]);
                    return;
                }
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
                $row = $this->policy->loadAgent($agent['agent_id']) ?? $agent;
                $this->json([
                    'agent_id' => $agent['agent_id'],
                    'name' => $agent['name'],
                    'user_phone' => $agent['user_phone'],
                    'allow_autonomous' => $agent['allow_autonomous'],
                    'policy' => $this->policy->presentPolicy($row),
                    'agent_wallet' => $this->wallets->present($agent['agent_id']),
                ]);
                return;
            }

            if ($method === 'GET' && $resource === 'balances') {
                $payload = $this->reads->balances($user);
                $payload['agent_wallet'] = $this->wallets->present($agent['agent_id']);
                $this->json($payload);
                return;
            }

            if ($method === 'GET' && $resource === 'addresses') {
                $payload = $this->reads->addresses($user);
                $wallet = $this->wallets->present($agent['agent_id']);
                $payload['agent_wallet'] = $wallet['address'];
                $this->json($payload);
                return;
            }

            if ($method === 'GET' && $resource === 'merchants') {
                $this->json(['merchants' => $this->policy->listMerchants($agent['agent_id'])]);
                return;
            }

            if ($method === 'GET' && $resource === 'x402') {
                $url = trim((string) ($_GET['url'] ?? $_GET['resource'] ?? ''));
                $this->json($this->intents->quoteX402($url));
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
                if ($action === 'naira') {
                    $this->json($this->intents->createNaira($agent, $body), 201);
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
        } catch (AgentPolicyException $e) {
            $this->json(['error' => $e->getMessage(), 'code' => $e->errorCode], 400);
        } catch (\InvalidArgumentException $e) {
            $this->json(['error' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            error_log('AgentApiController: ' . $e->getMessage());
            $this->json(['error' => 'Internal server error'], 500);
        }
    }

    private function resolveMerchantKey(string $recipient): string
    {
        $recipient = trim($recipient);
        if (AgentMerchantDomain::looksLikeDomainInput($recipient)) {
            return AgentMerchantDomain::normalize($recipient);
        }
        if (StellarAddress::isValid($recipient)) {
            return StellarAddress::normalize($recipient);
        }
        $phone = PhoneNormalizer::normalize($recipient);
        if (strlen($phone) >= 7 && strlen($phone) <= 15) {
            $user = $this->users->findByPhone($phone);
            if (!is_array($user)) {
                throw new \InvalidArgumentException('Recipient phone is not a Sendra user');
            }
            $addr = StellarAddress::activeFromUser($user);
            if ($addr === null) {
                throw new \InvalidArgumentException('Recipient has no Stellar wallet');
            }

            return $addr;
        }
        throw new \InvalidArgumentException('Invalid merchant (G…/C…, phone, or domain)');
    }

    private function requireInternal(): void
    {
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
