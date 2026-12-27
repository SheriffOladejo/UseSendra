<?php

declare(strict_types=1);

namespace App\Services\Agent;

use PDO;

final class AgentKeyRevealService
{
    public function __construct(private PDO $db)
    {
    }

    public function store(string $agentId, string $phone, string $apiKey, int $ttlSeconds = 600): string
    {
        $id = bin2hex(random_bytes(16));
        $stmt = $this->db->prepare(
            'INSERT INTO agent_key_reveals
                (id, agent_id, user_phone, api_key_ciphertext, expires_at, created_at)
             VALUES
                (:id, :agent_id, :phone, :cipher, DATE_ADD(NOW(), INTERVAL ' . (int) max(60, $ttlSeconds) . ' SECOND), NOW())'
        );
        $stmt->execute([
            'id' => $id,
            'agent_id' => $agentId,
            'phone' => $phone,
            'cipher' => AgentCrypto::encrypt($apiKey),
        ]);

        return $id;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOpen(string $revealId, string $phone): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM agent_key_reveals
             WHERE id = :id AND user_phone = :phone AND consumed_at IS NULL AND expires_at > NOW()
             LIMIT 1'
        );
        $stmt->execute(['id' => $revealId, 'phone' => $phone]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function consume(string $revealId): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT api_key_ciphertext FROM agent_key_reveals
             WHERE id = :id AND consumed_at IS NULL AND expires_at > NOW() LIMIT 1'
        );
        $stmt->execute(['id' => $revealId]);
        $cipher = $stmt->fetchColumn();
        if (!is_string($cipher) || $cipher === '') {
            return null;
        }
        $plain = AgentCrypto::decrypt($cipher);
        $this->db->prepare(
            'UPDATE agent_key_reveals SET consumed_at = NOW(), api_key_ciphertext = \'\' WHERE id = :id LIMIT 1'
        )->execute(['id' => $revealId]);

        return $plain;
    }
}
