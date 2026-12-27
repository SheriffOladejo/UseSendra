<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Models\User;
use App\Services\WhatsAppService;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\AgentDashboardUrls;
use AptosV2\Support\PhoneNormalizer;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarBalanceService;
use AptosV2\Support\StellarPasskeyUrls;
use PDO;

final class AgentOwnerService
{
    public function __construct(
        private PDO $db,
        private User $users,
        private PendingTransactionRepository $pendingTx,
        private ?AgentApiAuth $auth = null,
        private ?AgentPolicyService $policy = null,
        private ?AgentWalletService $wallets = null,
        private ?AgentKeyRevealService $reveals = null,
        private StellarBalanceService $stellarBalances = new StellarBalanceService(),
    ) {
        $this->auth ??= new AgentApiAuth($db);
        $this->policy ??= new AgentPolicyService($db);
        $this->wallets ??= new AgentWalletService($db);
        $this->reveals ??= new AgentKeyRevealService($db);
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(string $phone): array
    {
        $user = $this->users->findByPhone($phone);
        if (!is_array($user)) {
            throw new \InvalidArgumentException('Owner account not found');
        }
        $passkey = StellarAddress::passkeyFromUser($user);
        $ownerBal = ['USDC' => '0.00', 'USDT' => '0.00', 'address' => $passkey];
        if ($passkey !== null) {
            $row = $this->stellarBalances->fetch($passkey);
            if (is_array($row)) {
                $ownerBal['USDC'] = AgentAmount::display($row['USDC'] ?? 0);
                $ownerBal['USDT'] = AgentAmount::display($row['USDT'] ?? 0);
            }
        }

        $stmt = $this->db->prepare(
            'SELECT * FROM agent_api_keys WHERE user_phone = :phone ORDER BY created_at DESC'
        );
        $stmt->execute(['phone' => $phone]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $agents = [];
        foreach ($rows as $row) {
            $agents[] = $this->presentAgent($row);
        }

        return [
            'phone' => $phone,
            'has_passkey' => StellarPasskeyUrls::userHasPasskey($user),
            'preferred_stellar_wallet' => (string) ($user['preferred_stellar_wallet'] ?? 'custodial'),
            'owner_wallet' => $ownerBal,
            'agents' => $agents,
            'mcp_url' => 'https://agents.usesendra.com/mcp',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function agentDetail(string $phone, string $agentId): array
    {
        $row = $this->ownedRow($phone, $agentId);
        $agent = $this->presentAgent($row);
        $agent['history'] = $this->history($agentId);
        $agent['merchants_paid'] = $this->merchantsPaid($agentId);

        return $agent;
    }

    /**
     * @return array<string, mixed>
     */
    public function createAgent(string $phone, string $name): array
    {
        $user = $this->users->findByPhone($phone);
        if (!is_array($user) || !StellarPasskeyUrls::userHasPasskey($user)) {
            throw new \InvalidArgumentException('Set up a Stellar passkey before creating an agent');
        }
        $created = $this->auth->create($phone, $name !== '' ? $name : 'Claude', false, [
            'owner_created' => true,
            'allowlist_enabled' => true,
        ]);
        $revealId = $this->reveals->store($created['agent_id'], $phone, $created['api_key']);

        return [
            'agent_id' => $created['agent_id'],
            'name' => $created['name'],
            'reveal_url' => AgentDashboardUrls::buildRevealUrl($phone, $revealId),
        ];
    }

    public function rotateAgent(string $phone, string $agentId): array
    {
        $this->ownedRow($phone, $agentId);
        $rotated = $this->auth->rotateKey($agentId, $phone);
        $revealId = $this->reveals->store($rotated['agent_id'], $phone, $rotated['api_key']);

        return [
            'agent_id' => $rotated['agent_id'],
            'name' => $rotated['name'],
            'reveal_url' => AgentDashboardUrls::buildRevealUrl($phone, $revealId),
        ];
    }

    public function revealUrlForAgent(string $phone, string $agentId): string
    {
        throw new \InvalidArgumentException('API keys are shown only once. Rotate the agent to issue a new key.');
    }

    public function setLimits(string $phone, string $agentId, string $maxPerTx, ?string $daily): void
    {
        $this->ownedRow($phone, $agentId);
        $this->policy->updateLimits($agentId, $maxPerTx, $daily);
    }

    /**
     * @return list<array{address: string, kind: string, label: string, created_at: string}>
     */
    public function addMerchant(string $phone, string $agentId, string $recipient, string $label): array
    {
        $this->ownedRow($phone, $agentId);
        $key = AgentMerchantDomain::looksLikeDomainInput($recipient)
            ? AgentMerchantDomain::normalize($recipient)
            : $this->resolveRecipient($recipient);
        $this->policy->addMerchant($agentId, $key, $label);

        return $this->policy->listMerchants($agentId);
    }

    public function removeMerchant(string $phone, string $agentId, string $address): void
    {
        $this->ownedRow($phone, $agentId);
        $this->policy->removeMerchant($agentId, $address);
    }

    /**
     * Owner pasted an x402 URL in WhatsApp. Always passkey; never autonomous.
     *
     * @return array<string, mixed>
     */
    public function startWhatsAppX402Pay(
        string $phone,
        string $url,
        ?string $agentName,
        WhatsAppService $whatsapp
    ): array {
        $user = $this->users->findByPhone($phone);
        if (!is_array($user)) {
            throw new \InvalidArgumentException('Owner account not found');
        }
        if (!StellarPasskeyUrls::userHasPasskey($user)) {
            throw new \InvalidArgumentException('Set up a Stellar passkey before paying an x402 link');
        }
        if (!StellarPasskeyUrls::shouldUsePasskeyForStellar($user)) {
            throw new \InvalidArgumentException('Switch to your Stellar passkey wallet before paying an x402 link');
        }

        $row = $this->resolvePasteAgent($phone, $agentName);
        $agent = [
            'agent_id' => (string) $row['agent_id'],
            'user_phone' => $phone,
            'allow_autonomous' => false,
            'name' => (string) ($row['name'] ?? 'agent'),
        ];

        $intents = new AgentIntentService($this->db, $this->users, $this->pendingTx, $whatsapp);

        return $intents->createX402($agent, [
            'url' => $url,
            'mode' => 'passkey',
            'purpose' => 'WhatsApp unlock ' . mb_substr($url, 0, 460),
            'owner_whatsapp_paste' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolvePasteAgent(string $phone, ?string $agentName): array
    {
        $agentName = trim((string) $agentName);
        if ($agentName !== '') {
            $row = $this->auth->findOwnedByNameOrId($phone, $agentName);
            if ($row === null) {
                throw new \InvalidArgumentException('No active agent matched that name. Type *agents* to open the dashboard.');
            }

            return $row;
        }

        $stmt = $this->db->prepare(
            'SELECT * FROM agent_api_keys
             WHERE user_phone = :phone AND revoked_at IS NULL
             ORDER BY created_at DESC
             LIMIT 1'
        );
        $stmt->execute(['phone' => $phone]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \InvalidArgumentException('Create an agent first with *create agent Claude*, then paste the x402 link again.');
        }

        return $row;
    }

    public function setPaused(string $phone, string $agentId, bool $paused): void
    {
        $this->ownedRow($phone, $agentId);
        $this->policy->setPaused($agentId, $paused);
    }

    public function disableAutonomous(string $phone, string $agentId): void
    {
        $this->ownedRow($phone, $agentId);
        $this->policy->setAllowAutonomous($agentId, false);
    }

    public function enableAutonomousUrl(string $phone, string $agentId): string
    {
        $this->ownedRow($phone, $agentId);
        $user = $this->users->findByPhone($phone);
        if (!is_array($user) || !StellarPasskeyUrls::userHasPasskey($user)) {
            throw new \InvalidArgumentException('Stellar passkey required');
        }

        return AgentDashboardUrls::buildActionUrl($phone, 'enable_' . $agentId);
    }

    public function completeEnableAutonomous(string $phone, string $agentId): void
    {
        $this->ownedRow($phone, $agentId);
        $this->wallets->provision($agentId, $phone);
        $this->policy->setAllowAutonomous($agentId, true);
    }

    public function revoke(string $phone, string $agentId): void
    {
        $this->ownedRow($phone, $agentId, true);
        $this->auth->revokeOwned($agentId, $phone);
    }

    /**
     * @return array{confirm_url: string, pending_tx_id: string}
     */
    public function startFund(string $phone, string $agentId, string $amount, string $currency = 'USDC'): array
    {
        $row = $this->ownedRow($phone, $agentId);
        $user = $this->users->findByPhone($phone);
        if (!is_array($user) || !StellarPasskeyUrls::shouldUsePasskeyForStellar($user)) {
            throw new \InvalidArgumentException('Owner must use a Stellar passkey wallet');
        }
        if (!empty($user['pending_tx_id'])) {
            throw new \InvalidArgumentException('You already have a pending transaction; cancel it first');
        }
        $creds = $this->wallets->credentials($agentId);
        if ($creds === null) {
            $this->wallets->provision($agentId, $phone);
            $creds = $this->wallets->credentials($agentId);
        }
        if ($creds === null) {
            throw new \RuntimeException('Agent wallet missing');
        }
        $amountFmt = AgentAmount::normalize($amount);
        if ($amountFmt === null) {
            throw new \InvalidArgumentException('amount must be positive');
        }
        $currency = strtoupper($currency) === 'USDT' ? 'USDT' : 'USDC';
        $expiresAtUnix = time() + 600;
        $expiresAtSql = date('Y-m-d H:i:s', $expiresAtUnix);
        $pendingId = $this->pendingTx->create([
            'user_phone' => $phone,
            'tx_type' => 'transfer',
            'amount' => $amountFmt,
            'currency' => $currency,
            'recipient_address' => $creds['address'],
            'human_description' => json_encode([
                'kind' => 'transfer',
                'aptos_v2' => true,
                'chain' => 'stellar',
                'agent_fund' => true,
                'agent_id' => $agentId,
                'agent_name' => (string) ($row['name'] ?? ''),
                'summary' => 'Fund agent wallet ' . $amountFmt . ' ' . $currency,
            ], JSON_UNESCAPED_UNICODE),
            'expires_at' => $expiresAtSql,
        ]);
        $this->users->setPendingTransaction($phone, $pendingId);

        return [
            'pending_tx_id' => $pendingId,
            'confirm_url' => StellarPasskeyUrls::buildConfirmUrl($pendingId, $phone, $expiresAtUnix),
        ];
    }

    public function cancelPendingIntent(string $phone, string $intentId): void
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM agent_intents WHERE id = :id AND user_phone = :phone LIMIT 1'
        );
        $stmt->execute(['id' => $intentId, 'phone' => $phone]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \InvalidArgumentException('Intent not found');
        }
        $status = (string) ($row['status'] ?? '');
        if (!in_array($status, ['awaiting_approval', 'needs_user_open_chat'], true)) {
            throw new \InvalidArgumentException('Intent is not awaiting approval');
        }
        $agent = [
            'agent_id' => (string) $row['agent_id'],
            'user_phone' => $phone,
        ];
        $intents = new AgentIntentService(
            $this->db,
            $this->users,
            $this->pendingTx,
            new \App\Services\WhatsAppService('', ''),
        );
        $intents->cancel($agent, $intentId);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentAgent(array $row): array
    {
        $agentId = (string) $row['agent_id'];
        $revoked = !empty($row['revoked_at']);
        $status = $revoked ? 'revoked' : (!empty($row['paused']) ? 'paused' : 'active');
        $last = $this->db->prepare(
            'SELECT created_at FROM agent_intents WHERE agent_id = :id ORDER BY created_at DESC LIMIT 1'
        );
        $last->execute(['id' => $agentId]);
        $lastAt = $last->fetchColumn();

        return [
            'agent_id' => $agentId,
            'name' => (string) ($row['name'] ?? ''),
            'status' => $status,
            'allow_autonomous' => !empty($row['allow_autonomous']),
            'paused' => !empty($row['paused']),
            'revoked' => $revoked,
            'policy' => $this->policy->presentPolicy($row),
            'agent_wallet' => $this->wallets->present($agentId),
            'last_payment_at' => is_string($lastAt) ? $lastAt : null,
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function history(string $agentId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, intent_type, mode, status, amount, currency, recipient_address, purpose,
                    result_json, error_message, created_at
             FROM agent_intents WHERE agent_id = :id ORDER BY created_at DESC LIMIT 100'
        );
        $stmt->execute(['id' => $agentId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $row) {
            $result = json_decode((string) ($row['result_json'] ?? ''), true);
            $out[] = [
                'id' => (string) $row['id'],
                'type' => (string) $row['intent_type'],
                'mode' => (string) $row['mode'],
                'status' => (string) $row['status'],
                'amount' => (string) ($row['amount'] ?? ''),
                'currency' => (string) ($row['currency'] ?? ''),
                'recipient' => (string) ($row['recipient_address'] ?? ''),
                'purpose' => (string) ($row['purpose'] ?? ''),
                'tx_hash' => is_array($result) ? (string) ($result['tx_hash'] ?? '') : '',
                'explorer_url' => is_array($result) ? (string) ($result['explorer_url'] ?? '') : '',
                'error' => (string) ($row['error_message'] ?? ''),
                'created_at' => (string) $row['created_at'],
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function merchantsPaid(string $agentId): array
    {
        $stmt = $this->db->prepare(
            "SELECT recipient_address,
                    COUNT(*) AS payment_count,
                    COALESCE(SUM(CAST(amount AS DECIMAL(18,7))), 0) AS total_paid,
                    MAX(created_at) AS last_paid_at
             FROM agent_intents
             WHERE agent_id = :id AND status = 'completed' AND recipient_address IS NOT NULL
             GROUP BY recipient_address
             ORDER BY last_paid_at DESC"
        );
        $stmt->execute(['id' => $agentId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $labels = [];
        foreach ($this->policy->listMerchants($agentId) as $m) {
            $labels[$m['address']] = $m['label'];
        }
        $out = [];
        foreach ($rows as $row) {
            $addr = (string) $row['recipient_address'];
            $out[] = [
                'address' => $addr,
                'label' => $labels[$addr] ?? '',
                'total_paid' => AgentAmount::display($row['total_paid']),
                'payment_count' => (int) $row['payment_count'],
                'last_paid_at' => (string) $row['last_paid_at'],
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function ownedRow(string $phone, string $agentId, bool $allowRevoked = false): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM agent_api_keys WHERE agent_id = :id AND user_phone = :phone LIMIT 1'
        );
        $stmt->execute(['id' => $agentId, 'phone' => $phone]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \InvalidArgumentException('Agent not found');
        }
        if (!$allowRevoked && !empty($row['revoked_at'])) {
            throw new \InvalidArgumentException('Agent is revoked');
        }

        return $row;
    }

    private function resolveRecipient(string $recipient): string
    {
        $recipient = trim($recipient);
        if (StellarAddress::isValid($recipient)) {
            return StellarAddress::normalize($recipient);
        }
        $norm = PhoneNormalizer::normalize($recipient);
        if (strlen($norm) >= 7 && strlen($norm) <= 15) {
            $user = $this->users->findByPhone($norm);
            if (!is_array($user)) {
                throw new \InvalidArgumentException('Phone is not a Sendra user');
            }
            $addr = StellarAddress::activeFromUser($user);
            if ($addr === null) {
                throw new \InvalidArgumentException('User has no Stellar wallet');
            }

            return $addr;
        }
        throw new \InvalidArgumentException('Enter a Stellar address, Sendra phone, or domain like stellar.org');
    }
}
