<?php

declare(strict_types=1);

namespace App\Services\Agent;

use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarBalanceService;
use AptosV2\Support\StellarServiceClient;
use PDO;

/**
 * Per-agent custodial Stellar C wallet used for autonomous spends.
 */
final class AgentWalletService
{
    public function __construct(
        private PDO $db,
        private StellarServiceClient $stellar = new StellarServiceClient(),
        private StellarBalanceService $balances = new StellarBalanceService(),
    ) {
    }

    /**
     * @return array{address: string, encrypted_key: string}|null
     */
    public function credentials(string $agentId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT agent_stellar_address, agent_encrypted_private_key
             FROM agent_api_keys WHERE agent_id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $agentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $address = StellarAddress::normalize((string) ($row['agent_stellar_address'] ?? ''));
        $key = trim((string) ($row['agent_encrypted_private_key'] ?? ''));
        if ($address === '' || !StellarAddress::isValid($address) || $key === '') {
            return null;
        }

        return ['address' => $address, 'encrypted_key' => $key];
    }

    /**
     * @return array{address: string, encrypted_key: string}
     */
    public function provision(string $agentId, string $phone): array
    {
        $existing = $this->credentials($agentId);
        if ($existing !== null) {
            return $existing;
        }

        $created = $this->stellar->createAccount('agent:' . $agentId . ':' . $phone);
        if (empty($created['success']) || empty($created['stellar_address']) || empty($created['encrypted_stellar_private_key'])) {
            $err = (string) ($created['error'] ?? 'stellar account create failed');
            throw new \RuntimeException('Could not provision agent wallet: ' . $err);
        }

        $address = StellarAddress::normalize((string) $created['stellar_address']);
        $enc = (string) $created['encrypted_stellar_private_key'];
        $stmt = $this->db->prepare(
            'UPDATE agent_api_keys
             SET agent_stellar_address = :addr, agent_encrypted_private_key = :enc
             WHERE agent_id = :id LIMIT 1'
        );
        $stmt->execute(['addr' => $address, 'enc' => $enc, 'id' => $agentId]);

        return ['address' => $address, 'encrypted_key' => $enc];
    }

    /**
     * @return array{address: ?string, USDC: string, USDT: string, ok: bool}
     */
    public function present(string $agentId): array
    {
        $creds = $this->credentials($agentId);
        if ($creds === null) {
            return ['address' => null, 'USDC' => '0.00', 'USDT' => '0.00', 'ok' => false];
        }
        $row = $this->balances->fetch($creds['address']);
        $usdc = is_array($row) ? (string) ($row['USDC'] ?? '0') : '0';
        $usdt = is_array($row) ? (string) ($row['USDT'] ?? '0') : '0';

        return [
            'address' => $creds['address'],
            'USDC' => AgentAmount::display($usdc),
            'USDT' => AgentAmount::display($usdt),
            'ok' => is_array($row),
        ];
    }

    public function usdcBalance(string $agentId): float
    {
        $p = $this->present($agentId);

        return (float) $p['USDC'];
    }
}
