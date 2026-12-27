<?php

declare(strict_types=1);

namespace App\Services\Agent;

use AptosV2\Support\PhoneNormalizer;
use PDO;

/**
 * Agent API key auth. Keys look like: sak_<prefix>_<secret>
 * Only the hash is stored. Plaintext is returned once at creation.
 */
final class AgentApiAuth
{
    public function __construct(private PDO $db)
    {
    }

    /**
     * @param array<string, mixed> $opts
     * @return array{agent_id: string, api_key: string, user_phone: string, allow_autonomous: bool, name: string}
     */
    public function create(string $userPhone, string $name = '', bool $allowAutonomous = false, array $opts = []): array
    {
        $phone = PhoneNormalizer::normalize($userPhone);
        if (strlen($phone) < 7 || strlen($phone) > 15) {
            throw new \InvalidArgumentException('Invalid user phone');
        }

        $policy = new AgentPolicyService($this->db);
        if ($policy->activeCountForPhone($phone) >= AgentPolicyService::MAX_AGENTS_PER_PHONE) {
            throw new \InvalidArgumentException('Maximum of ' . AgentPolicyService::MAX_AGENTS_PER_PHONE . ' active agents');
        }

        $agentId = bin2hex(random_bytes(16));
        $prefix = bin2hex(random_bytes(4));
        $secret = bin2hex(random_bytes(24));
        $apiKey = 'sak_' . $prefix . '_' . $secret;
        $hash = password_hash($apiKey, PASSWORD_DEFAULT);
        if (!is_string($hash) || $hash === '') {
            throw new \RuntimeException('Failed to hash agent API key');
        }

        $maxPerTx = self::money($opts['max_per_tx_usd'] ?? AgentPolicyService::DEFAULT_MAX_PER_TX);
        $daily = self::money($opts['daily_limit_usd'] ?? AgentPolicyService::DEFAULT_DAILY_LIMIT);
        $ownerCreated = !empty($opts['owner_created']);
        $allowlist = array_key_exists('allowlist_enabled', $opts)
            ? (!empty($opts['allowlist_enabled']) ? 1 : 0)
            : ($ownerCreated ? 1 : 0);

        $stmt = $this->db->prepare(
            'INSERT INTO agent_api_keys
                (agent_id, user_phone, name, key_prefix, key_hash, allow_autonomous,
                 max_per_tx_usd, daily_limit_usd, allowlist_enabled, paused, created_at)
             VALUES
                (:agent_id, :user_phone, :name, :key_prefix, :key_hash, :allow_autonomous,
                 :max_per_tx_usd, :daily_limit_usd, :allowlist_enabled, 0, NOW())'
        );
        $stmt->execute([
            'agent_id' => $agentId,
            'user_phone' => $phone,
            'name' => mb_substr(trim($name) !== '' ? trim($name) : 'agent', 0, 128),
            'key_prefix' => $prefix,
            'key_hash' => $hash,
            'allow_autonomous' => $allowAutonomous ? 1 : 0,
            'max_per_tx_usd' => $maxPerTx,
            'daily_limit_usd' => $daily,
            'allowlist_enabled' => $allowlist,
        ]);

        $merchants = $opts['merchants'] ?? [];
        if (is_array($merchants)) {
            foreach ($merchants as $item) {
                if (is_string($item) && $item !== '') {
                    $policy->addMerchant($agentId, $item, '');
                } elseif (is_array($item) && !empty($item['address'])) {
                    $policy->addMerchant($agentId, (string) $item['address'], (string) ($item['label'] ?? ''));
                }
            }
        }

        if ($allowAutonomous) {
            (new AgentWalletService($this->db))->provision($agentId, $phone);
        }

        return [
            'agent_id' => $agentId,
            'api_key' => $apiKey,
            'user_phone' => $phone,
            'allow_autonomous' => $allowAutonomous,
            'name' => mb_substr(trim($name) !== '' ? trim($name) : 'agent', 0, 128),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function authenticate(?string $authorizationHeader): ?array
    {
        $token = self::bearerToken($authorizationHeader);
        if ($token === null || !str_starts_with($token, 'sak_')) {
            return null;
        }

        $parts = explode('_', $token, 3);
        if (count($parts) !== 3 || $parts[1] === '' || $parts[2] === '') {
            return null;
        }
        $prefix = $parts[1];

        $stmt = $this->db->prepare(
            'SELECT agent_id, user_phone, name, key_hash, allow_autonomous, paused,
                    max_per_tx_usd, daily_limit_usd, allowlist_enabled,
                    agent_stellar_address, revoked_at
             FROM agent_api_keys
             WHERE key_prefix = :prefix
             LIMIT 8'
        );
        $stmt->execute(['prefix' => $prefix]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($rows) || $rows === []) {
            return null;
        }

        foreach ($rows as $row) {
            if (!empty($row['revoked_at'])) {
                continue;
            }
            $hash = (string) ($row['key_hash'] ?? '');
            if ($hash === '' || !password_verify($token, $hash)) {
                continue;
            }

            $touch = $this->db->prepare(
                'UPDATE agent_api_keys SET last_used_at = NOW() WHERE agent_id = :agent_id LIMIT 1'
            );
            $touch->execute(['agent_id' => (string) $row['agent_id']]);

            return [
                'agent_id' => (string) $row['agent_id'],
                'user_phone' => (string) $row['user_phone'],
                'allow_autonomous' => !empty($row['allow_autonomous']),
                'paused' => !empty($row['paused']),
                'name' => (string) ($row['name'] ?? ''),
                'max_per_tx_usd' => (string) ($row['max_per_tx_usd'] ?? AgentPolicyService::DEFAULT_MAX_PER_TX),
                'daily_limit_usd' => (string) ($row['daily_limit_usd'] ?? AgentPolicyService::DEFAULT_DAILY_LIMIT),
                'allowlist_enabled' => !empty($row['allowlist_enabled']),
                'agent_stellar_address' => (string) ($row['agent_stellar_address'] ?? ''),
            ];
        }

        return null;
    }

    /**
     * Issue a new API key for an existing agent. Wallet, policy, and history stay put.
     *
     * @return array{agent_id: string, api_key: string, name: string}
     */
    public function rotateKey(string $agentId, string $phone): array
    {
        $stmt = $this->db->prepare(
            'SELECT agent_id, name FROM agent_api_keys
             WHERE agent_id = :id AND user_phone = :phone AND revoked_at IS NULL
             LIMIT 1'
        );
        $stmt->execute(['id' => $agentId, 'phone' => $phone]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \InvalidArgumentException('Agent not found');
        }

        $prefix = bin2hex(random_bytes(4));
        $secret = bin2hex(random_bytes(24));
        $apiKey = 'sak_' . $prefix . '_' . $secret;
        $hash = password_hash($apiKey, PASSWORD_DEFAULT);
        if (!is_string($hash) || $hash === '') {
            throw new \RuntimeException('Failed to hash agent API key');
        }

        $upd = $this->db->prepare(
            'UPDATE agent_api_keys
             SET key_prefix = :prefix, key_hash = :hash
             WHERE agent_id = :id AND user_phone = :phone AND revoked_at IS NULL
             LIMIT 1'
        );
        $upd->execute([
            'prefix' => $prefix,
            'hash' => $hash,
            'id' => $agentId,
            'phone' => $phone,
        ]);
        if ($upd->rowCount() < 1) {
            throw new \RuntimeException('Could not rotate agent API key');
        }

        return [
            'agent_id' => $agentId,
            'api_key' => $apiKey,
            'name' => (string) ($row['name'] ?? 'agent'),
        ];
    }

    public function revoke(string $agentId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE agent_api_keys SET revoked_at = NOW()
             WHERE agent_id = :agent_id AND revoked_at IS NULL LIMIT 1'
        );
        $stmt->execute(['agent_id' => $agentId]);

        return $stmt->rowCount() > 0;
    }

    public function revokeOwned(string $agentId, string $phone): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE agent_api_keys SET revoked_at = NOW()
             WHERE agent_id = :agent_id AND user_phone = :phone AND revoked_at IS NULL LIMIT 1'
        );
        $stmt->execute(['agent_id' => $agentId, 'phone' => $phone]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOwnedByNameOrId(string $phone, string $needle): ?array
    {
        $needle = trim($needle);
        if ($needle === '') {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT * FROM agent_api_keys
             WHERE user_phone = :phone AND revoked_at IS NULL
               AND (agent_id = :id OR LOWER(name) = LOWER(:name) OR agent_id LIKE :prefix)
             ORDER BY created_at DESC
             LIMIT 1'
        );
        $stmt->execute([
            'phone' => $phone,
            'id' => $needle,
            'name' => $needle,
            'prefix' => $needle . '%',
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private static function money(mixed $raw): string
    {
        $n = (float) $raw;
        if ($n <= 0 || $n > 1_000_000) {
            throw new \InvalidArgumentException('limit must be a positive number');
        }

        return number_format($n, 2, '.', '');
    }

    private static function bearerToken(?string $header): ?string
    {
        $header = trim((string) $header);
        if ($header === '') {
            return null;
        }
        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $m) !== 1) {
            return null;
        }

        return $m[1];
    }
}
