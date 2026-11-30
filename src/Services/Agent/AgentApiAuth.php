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
     * @return array{agent_id: string, api_key: string, user_phone: string, allow_autonomous: bool}
     */
    public function create(string $userPhone, string $name = '', bool $allowAutonomous = false): array
    {
        $phone = PhoneNormalizer::normalize($userPhone);
        if (strlen($phone) < 7 || strlen($phone) > 15) {
            throw new \InvalidArgumentException('Invalid user phone');
        }

        $agentId = bin2hex(random_bytes(16));
        $prefix = bin2hex(random_bytes(4));
        $secret = bin2hex(random_bytes(24));
        $apiKey = 'sak_' . $prefix . '_' . $secret;
        $hash = password_hash($apiKey, PASSWORD_DEFAULT);
        if (!is_string($hash) || $hash === '') {
            throw new \RuntimeException('Failed to hash agent API key');
        }

        $stmt = $this->db->prepare(
            'INSERT INTO agent_api_keys
                (agent_id, user_phone, name, key_prefix, key_hash, allow_autonomous, created_at)
             VALUES
                (:agent_id, :user_phone, :name, :key_prefix, :key_hash, :allow_autonomous, NOW())'
        );
        $stmt->execute([
            'agent_id' => $agentId,
            'user_phone' => $phone,
            'name' => mb_substr(trim($name), 0, 128),
            'key_prefix' => $prefix,
            'key_hash' => $hash,
            'allow_autonomous' => $allowAutonomous ? 1 : 0,
        ]);

        return [
            'agent_id' => $agentId,
            'api_key' => $apiKey,
            'user_phone' => $phone,
            'allow_autonomous' => $allowAutonomous,
        ];
    }

    /**
     * @return array{agent_id: string, user_phone: string, allow_autonomous: bool, name: string}|null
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
            'SELECT agent_id, user_phone, name, key_hash, allow_autonomous, revoked_at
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
                'name' => (string) ($row['name'] ?? ''),
            ];
        }

        return null;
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
