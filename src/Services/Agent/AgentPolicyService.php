<?php

declare(strict_types=1);

namespace App\Services\Agent;

use AptosV2\Support\StellarAddress;
use PDO;

/**
 * Spend policy: pause, merchant allowlist, per-tx cap, UTC daily cap.
 */
final class AgentPolicyService
{
    public const DEFAULT_MAX_PER_TX = '5.00';
    public const DEFAULT_DAILY_LIMIT = '25.00';
    public const MAX_AGENTS_PER_PHONE = 5;

    public function __construct(private PDO $db)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadAgent(string $agentId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM agent_api_keys WHERE agent_id = :id LIMIT 1');
        $stmt->execute(['id' => $agentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $agent Auth row or DB row (must include agent_id)
     */
    public function assertAllowed(
        array $agent,
        string $amount,
        string $recipient,
        bool $ownerInitiated = false,
        ?string $x402ResourceUrl = null
    ): void {
        $agentId = (string) ($agent['agent_id'] ?? '');
        $row = $this->loadAgent($agentId);
        if ($row === null || !empty($row['revoked_at'])) {
            throw new AgentPolicyException('agent_revoked', 'This agent key has been revoked');
        }
        if (!empty($row['paused'])) {
            throw new AgentPolicyException('agent_paused', 'This agent is paused by the owner');
        }

        $amountN = (float) $amount;
        $maxPerTx = (float) ($row['max_per_tx_usd'] ?? self::DEFAULT_MAX_PER_TX);
        if ($maxPerTx > 0 && $amountN - $maxPerTx > 0.0000001) {
            throw new AgentPolicyException(
                'limit_exceeded',
                'Amount exceeds per-transaction limit of ' . number_format($maxPerTx, 2, '.', '')
            );
        }

        $daily = (float) ($row['daily_limit_usd'] ?? self::DEFAULT_DAILY_LIMIT);
        if ($daily > 0) {
            $spent = $this->spentTodayUsd($agentId);
            if ($spent + $amountN - $daily > 0.0000001) {
                throw new AgentPolicyException(
                    'limit_exceeded',
                    'Amount exceeds remaining daily limit of '
                    . number_format(max(0, $daily - $spent), 2, '.', '')
                );
            }
        }

        $allowlistOn = !empty($row['allowlist_enabled']) || $this->merchantCount($agentId) > 0;
        if ($ownerInitiated || !$allowlistOn) {
            return;
        }
        if ($this->isMerchant($agentId, $recipient)) {
            return;
        }
        $resource = trim((string) $x402ResourceUrl);
        if ($resource !== '' && preg_match('#^https://#i', $resource)) {
            $host = AgentMerchantDomain::hostFromHttpsUrl($resource);
            if ($this->isMerchantDomain($agentId, $host)) {
                return;
            }
            throw new AgentPolicyException(
                'merchant_not_allowed',
                'x402 host ' . $host . ' is not an approved merchant domain, and payTo is not an approved wallet'
            );
        }

        throw new AgentPolicyException(
            'merchant_not_allowed',
            'Recipient is not an approved merchant for this agent'
        );
    }

    /**
     * Naira bank payouts always need owner passkey approval.
     * USD caps apply to the quoted Stellar debit. If a checkout URL is given
     * and the allowlist is on, the live https host must match an approved domain.
     *
     * @param array<string, mixed> $agent
     */
    public function assertNairaAllowed(array $agent, string $usdAmount, ?string $merchantUrl = null): void
    {
        $agentId = (string) ($agent['agent_id'] ?? '');
        $row = $this->loadAgent($agentId);
        if ($row === null || !empty($row['revoked_at'])) {
            throw new AgentPolicyException('agent_revoked', 'This agent key has been revoked');
        }
        if (!empty($row['paused'])) {
            throw new AgentPolicyException('agent_paused', 'This agent is paused by the owner');
        }

        $amountN = (float) $usdAmount;
        $maxPerTx = (float) ($row['max_per_tx_usd'] ?? self::DEFAULT_MAX_PER_TX);
        if ($maxPerTx > 0 && $amountN - $maxPerTx > 0.0000001) {
            throw new AgentPolicyException(
                'limit_exceeded',
                'Amount exceeds per-transaction limit of ' . number_format($maxPerTx, 2, '.', '')
            );
        }

        $daily = (float) ($row['daily_limit_usd'] ?? self::DEFAULT_DAILY_LIMIT);
        if ($daily > 0) {
            $spent = $this->spentTodayUsd($agentId);
            if ($spent + $amountN - $daily > 0.0000001) {
                throw new AgentPolicyException(
                    'limit_exceeded',
                    'Amount exceeds remaining daily limit of '
                    . number_format(max(0, $daily - $spent), 2, '.', '')
                );
            }
        }

        $url = trim((string) $merchantUrl);
        if ($url === '') {
            return;
        }
        if (!preg_match('#^https://#i', $url)) {
            throw new \InvalidArgumentException('merchant_url must be an https checkout URL');
        }
        $allowlistOn = !empty($row['allowlist_enabled']) || $this->merchantCount($agentId) > 0;
        if (!$allowlistOn) {
            return;
        }
        $host = AgentMerchantDomain::hostFromHttpsUrl($url);
        if ($this->isMerchantDomain($agentId, $host)) {
            return;
        }

        throw new AgentPolicyException(
            'merchant_not_allowed',
            'Checkout host ' . $host . ' is not an approved merchant domain'
        );
    }

    public function spentTodayUsd(string $agentId): float
    {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(SUM(CAST(amount AS DECIMAL(18, 7))), 0)
             FROM agent_intents
             WHERE agent_id = :agent_id
               AND status IN ('completed', 'processing', 'awaiting_approval', 'needs_user_open_chat', 'forwarding', 'forwarding_failed')
               AND created_at >= UTC_DATE()"
        );
        $stmt->execute(['agent_id' => $agentId]);

        return (float) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    public function presentPolicy(array $row): array
    {
        $agentId = (string) ($row['agent_id'] ?? '');
        $spent = $agentId !== '' ? $this->spentTodayUsd($agentId) : 0.0;
        $daily = (float) ($row['daily_limit_usd'] ?? self::DEFAULT_DAILY_LIMIT);

        return [
            'paused' => !empty($row['paused']),
            'allow_autonomous' => !empty($row['allow_autonomous']),
            'allowlist_enabled' => !empty($row['allowlist_enabled']) || $this->merchantCount($agentId) > 0,
            'max_per_tx_usd' => number_format((float) ($row['max_per_tx_usd'] ?? self::DEFAULT_MAX_PER_TX), 2, '.', ''),
            'daily_limit_usd' => number_format($daily, 2, '.', ''),
            'spent_today_usd' => AgentAmount::display($spent),
            'remaining_daily_usd' => AgentAmount::display(max(0, $daily - $spent)),
            'merchants' => $this->listMerchants($agentId),
        ];
    }

    /**
     * @return list<array{address: string, kind: string, label: string, created_at: string}>
     */
    public function listMerchants(string $agentId): array
    {
        $stmt = $this->db->prepare(
            'SELECT address, label, created_at FROM agent_merchants WHERE agent_id = :id ORDER BY created_at ASC'
        );
        $stmt->execute(['id' => $agentId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $row) {
            $address = (string) $row['address'];
            $out[] = [
                'address' => $address,
                'kind' => AgentMerchantDomain::isStoredDomain($address) ? 'domain' : 'address',
                'label' => (string) $row['label'],
                'created_at' => (string) $row['created_at'],
            ];
        }

        return $out;
    }

    public function addMerchant(string $agentId, string $address, string $label = ''): void
    {
        $address = $this->normalizeMerchantKey($address);
        if (AgentMerchantDomain::isStoredDomain($address)) {
            AgentMerchantDomain::assertResolvablePublic($address);
        }
        if ($this->storedMerchant($agentId, $address)) {
            throw new \InvalidArgumentException('That merchant is already approved');
        }
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO agent_merchants (agent_id, address, label, created_at)
                 VALUES (:agent_id, :address, :label, NOW())'
            );
            $stmt->execute([
                'agent_id' => $agentId,
                'address' => $address,
                'label' => mb_substr(trim($label), 0, 128),
            ]);
        } catch (\PDOException $e) {
            if ($this->storedMerchant($agentId, $address)) {
                throw new \InvalidArgumentException('That merchant is already approved');
            }
            throw $e;
        }
        $this->db->prepare(
            'UPDATE agent_api_keys SET allowlist_enabled = 1 WHERE agent_id = :id LIMIT 1'
        )->execute(['id' => $agentId]);
    }

    public function removeMerchant(string $agentId, string $address): bool
    {
        $address = $this->normalizeMerchantKey($address);
        $stmt = $this->db->prepare(
            'DELETE FROM agent_merchants WHERE agent_id = :id AND address = :address LIMIT 1'
        );
        $stmt->execute(['id' => $agentId, 'address' => $address]);

        return $stmt->rowCount() > 0;
    }

    public function merchantCount(string $agentId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM agent_merchants WHERE agent_id = :id');
        $stmt->execute(['id' => $agentId]);

        return (int) $stmt->fetchColumn();
    }

    public function isMerchant(string $agentId, string $address): bool
    {
        if (StellarAddress::isValid($address)) {
            $address = StellarAddress::normalize($address);
        }

        return $this->storedMerchant($agentId, $address)
            && !AgentMerchantDomain::isStoredDomain($address);
    }

    public function isMerchantDomain(string $agentId, string $host): bool
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '') {
            return false;
        }
        foreach ($this->listMerchants($agentId) as $merchant) {
            if (($merchant['kind'] ?? '') !== 'domain') {
                continue;
            }
            if (AgentMerchantDomain::hostMatches($host, (string) $merchant['address'])) {
                return true;
            }
        }

        return false;
    }

    public function normalizeMerchantKey(string $raw): string
    {
        $raw = trim($raw);
        if (AgentMerchantDomain::looksLikeDomainInput($raw)) {
            return AgentMerchantDomain::normalize($raw);
        }
        if (StellarAddress::isValid($raw)) {
            return StellarAddress::normalize($raw);
        }

        return $raw;
    }

    private function storedMerchant(string $agentId, string $address): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM agent_merchants WHERE agent_id = :id AND address = :address LIMIT 1'
        );
        $stmt->execute(['id' => $agentId, 'address' => $address]);

        return (bool) $stmt->fetchColumn();
    }

    public function updateLimits(string $agentId, ?string $maxPerTx, ?string $daily): void
    {
        $sets = [];
        $params = ['id' => $agentId];
        if ($maxPerTx !== null) {
            $n = (float) $maxPerTx;
            if ($n <= 0 || $n > 1_000_000) {
                throw new \InvalidArgumentException('max_per_tx_usd must be a positive number');
            }
            $sets[] = 'max_per_tx_usd = :max_per_tx';
            $params['max_per_tx'] = number_format($n, 2, '.', '');
        }
        if ($daily !== null) {
            $n = (float) $daily;
            if ($n <= 0 || $n > 1_000_000) {
                throw new \InvalidArgumentException('daily_limit_usd must be a positive number');
            }
            $sets[] = 'daily_limit_usd = :daily';
            $params['daily'] = number_format($n, 2, '.', '');
        }
        if ($sets === []) {
            return;
        }
        $sql = 'UPDATE agent_api_keys SET ' . implode(', ', $sets) . ' WHERE agent_id = :id LIMIT 1';
        $this->db->prepare($sql)->execute($params);
    }

    public function setPaused(string $agentId, bool $paused): void
    {
        $this->db->prepare(
            'UPDATE agent_api_keys SET paused = :paused WHERE agent_id = :id AND revoked_at IS NULL LIMIT 1'
        )->execute(['paused' => $paused ? 1 : 0, 'id' => $agentId]);
    }

    public function setAllowAutonomous(string $agentId, bool $on): void
    {
        $this->db->prepare(
            'UPDATE agent_api_keys SET allow_autonomous = :on WHERE agent_id = :id AND revoked_at IS NULL LIMIT 1'
        )->execute(['on' => $on ? 1 : 0, 'id' => $agentId]);
    }

    public function activeCountForPhone(string $phone): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM agent_api_keys WHERE user_phone = :phone AND revoked_at IS NULL'
        );
        $stmt->execute(['phone' => $phone]);

        return (int) $stmt->fetchColumn();
    }
}
