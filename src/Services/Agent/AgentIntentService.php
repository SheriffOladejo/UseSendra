<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Models\User;
use App\Services\WhatsAppMessagingWindow;
use App\Services\WhatsAppService;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\PhoneNormalizer;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarMemo;
use AptosV2\Support\StellarPasskeyUrls;
use AptosV2\Support\StellarServiceClient;
use AptosV2\Support\WalletChoice;
use PDO;

/**
 * Tier-0 agent intents: send + x402_pay (as a Stellar USDC payment intent).
 *
 * mode=passkey  → queue pending_transactions + WhatsApp CTA → owner passkey
 * mode=autonomous → demo wallet only (AGENT_DEMO_STELLAR_* env), server-held encrypted key
 *
 * WhatsApp: free session CTA inside the 23h window; outside → utility template (paid)
 * or needs_user_open_chat until the owner messages Sendra and /notify is called.
 */
final class AgentIntentService
{
    private const TTL_SECONDS = 600;

    /** Meta Nigeria utility list rate (USD per delivered template). */
    private const DEFAULT_UTILITY_FEE_USD = 0.0067;

    public function __construct(
        private PDO $db,
        private User $users,
        private PendingTransactionRepository $pendingTx,
        private WhatsAppService $whatsapp,
        private StellarServiceClient $stellar = new StellarServiceClient(),
    ) {
    }

    /**
     * @param array{agent_id: string, user_phone: string, allow_autonomous: bool, name?: string} $agent
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function createSend(array $agent, array $body): array
    {
        $amount = self::normalizeAmount($body['amount'] ?? null);
        $currency = strtoupper(trim((string) ($body['currency'] ?? 'USDC')));
        $chain = strtolower(trim((string) ($body['chain'] ?? 'stellar')));
        $recipient = trim((string) ($body['recipient'] ?? ''));
        $purpose = mb_substr(trim((string) ($body['purpose'] ?? '')), 0, 512);
        $mode = strtolower(trim((string) ($body['mode'] ?? 'passkey')));
        $idem = trim((string) ($body['idempotency_key'] ?? ''));
        $memo = self::parseMemo($body['memo'] ?? null);

        if ($amount === null) {
            throw new \InvalidArgumentException('amount must be a positive number');
        }
        if (!in_array($currency, ['USDC', 'USDT'], true)) {
            throw new \InvalidArgumentException('currency must be USDC or USDT');
        }
        if ($chain !== 'stellar') {
            throw new \InvalidArgumentException('Tier 0 only supports chain=stellar');
        }
        if (!in_array($mode, ['passkey', 'autonomous'], true)) {
            throw new \InvalidArgumentException('mode must be passkey or autonomous');
        }
        if ($purpose === '') {
            throw new \InvalidArgumentException('purpose is required');
        }

        $recipient = $this->resolveRecipient($recipient, $chain);
        if ($idem !== '') {
            $existing = $this->findByIdempotency($agent['agent_id'], $idem);
            if ($existing !== null) {
                return $this->present($existing);
            }
        }

        if ($mode === 'passkey') {
            return $this->createPasskeySend($agent, $amount, $currency, $chain, $recipient, $purpose, $idem, $memo, 'send');
        }

        return $this->createAutonomousSend($agent, $amount, $currency, $chain, $recipient, $purpose, $idem, $memo, 'send');
    }

    /**
     * x402_pay: treat the 402 quote as a Stellar payment intent (payTo + amount + resource).
     *
     * @param array{agent_id: string, user_phone: string, allow_autonomous: bool, name?: string} $agent
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function createX402(array $agent, array $body): array
    {
        $amount = self::normalizeAmount($body['amount'] ?? null);
        $currency = strtoupper(trim((string) ($body['currency'] ?? 'USDC')));
        $payTo = trim((string) ($body['pay_to'] ?? $body['payTo'] ?? ''));
        $resource = trim((string) ($body['resource'] ?? $body['url'] ?? ''));
        $network = trim((string) ($body['network'] ?? 'stellar'));
        $mode = strtolower(trim((string) ($body['mode'] ?? 'passkey')));
        $idem = trim((string) ($body['idempotency_key'] ?? ''));
        $purpose = mb_substr(trim((string) ($body['purpose'] ?? '')), 0, 512);
        if ($purpose === '' && $resource !== '') {
            $purpose = 'x402 ' . mb_substr($resource, 0, 480);
        }

        if ($amount === null) {
            throw new \InvalidArgumentException('amount must be a positive number');
        }
        if ($currency !== 'USDC') {
            throw new \InvalidArgumentException('x402_pay Tier 0 supports USDC only');
        }
        if ($payTo === '') {
            throw new \InvalidArgumentException('pay_to is required');
        }
        if ($purpose === '') {
            throw new \InvalidArgumentException('purpose or resource is required');
        }
        if (!in_array($mode, ['passkey', 'autonomous'], true)) {
            throw new \InvalidArgumentException('mode must be passkey or autonomous');
        }

        $recipient = $this->resolveRecipient($payTo, 'stellar');
        if ($idem !== '') {
            $existing = $this->findByIdempotency($agent['agent_id'], $idem);
            if ($existing !== null) {
                return $this->present($existing);
            }
        }

        $extra = [
            'x402' => [
                'resource' => $resource !== '' ? $resource : null,
                'network' => $network,
                'raw' => self::safePayloadSlice($body),
            ],
        ];

        if ($mode === 'passkey') {
            return $this->createPasskeySend(
                $agent,
                $amount,
                $currency,
                'stellar',
                $recipient,
                $purpose,
                $idem,
                null,
                'x402_pay',
                $extra
            );
        }

        return $this->createAutonomousSend(
            $agent,
            $amount,
            $currency,
            'stellar',
            $recipient,
            $purpose,
            $idem,
            null,
            'x402_pay',
            $extra
        );
    }

    /**
     * @param array{agent_id: string, user_phone: string} $agent
     * @return array<string, mixed>
     */
    public function get(array $agent, string $intentId): array
    {
        $row = $this->findOwned($agent['agent_id'], $intentId);
        if ($row === null) {
            throw new \InvalidArgumentException('Intent not found');
        }
        $row = $this->refreshFromPending($row);
        $row = $this->retryFeeHopForwardIfNeeded($row);

        return $this->present($row);
    }

    /**
     * If hop-1 confirmed but hop-2 never finished, retry forward once on poll.
     * Idempotent: AgentWaFeeRouter no-ops when forward_tx_hash already set;
     * fee is only consumed after a successful forward.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function retryFeeHopForwardIfNeeded(array $row): array
    {
        $status = (string) ($row['status'] ?? '');
        if (!in_array($status, ['forwarding', 'forwarding_failed'], true)) {
            return $row;
        }
        $pendingId = trim((string) ($row['pending_tx_id'] ?? ''));
        if ($pendingId === '') {
            return $row;
        }
        $pending = $this->pendingTx->findById($pendingId);
        if (!is_array($pending) || (string) ($pending['status'] ?? '') !== 'confirmed') {
            return $row;
        }
        $meta = $this->pendingTx->decodeMeta($pending);
        if (empty($meta[AgentWaFeeRouter::META_FLAG]) || !empty($meta['fee_hop_forward_tx_hash'])) {
            return $this->refreshFromPending($row);
        }

        (new AgentWaFeeRouter($this->db, $this->pendingTx, $this->stellar))->forwardIfNeeded($pending);
        $fresh = $this->findOwned((string) $row['agent_id'], (string) $row['id']);

        return is_array($fresh) ? $this->refreshFromPending($fresh) : $row;
    }

    /**
     * @param array{agent_id: string, user_phone: string} $agent
     * @return array<string, mixed>
     */
    public function cancel(array $agent, string $intentId): array
    {
        $row = $this->findOwned($agent['agent_id'], $intentId);
        if ($row === null) {
            throw new \InvalidArgumentException('Intent not found');
        }

        $status = (string) ($row['status'] ?? '');
        if (in_array($status, ['completed', 'failed', 'cancelled', 'expired'], true)) {
            return $this->present($row);
        }

        $pendingId = trim((string) ($row['pending_tx_id'] ?? ''));
        $pendingMeta = [];
        if ($pendingId !== '') {
            $pending = $this->pendingTx->findById($pendingId);
            if (is_array($pending) && (string) ($pending['status'] ?? '') === 'pending') {
                $pendingMeta = $this->pendingTx->decodeMeta($pending);
                $this->pendingTx->updateStatus($pendingId, 'cancelled');
            }
            $this->users->clearPendingTransaction($agent['user_phone']);
        }

        // Restore reserved WA fee if the user never paid the hop.
        if (
            !empty($pendingMeta[AgentWaFeeRouter::META_FLAG])
            && !empty($pendingMeta['fee_reserved'])
            && empty($pendingMeta['fee_hop_forward_tx_hash'])
            && is_numeric($pendingMeta['fee_amount'] ?? null)
        ) {
            (new AgentWaFeeRouter($this->db, $this->pendingTx, $this->stellar))
                ->restoreOwnerWaFee($agent['user_phone'], (float) $pendingMeta['fee_amount']);
        }

        $this->updateIntent($intentId, [
            'status' => 'cancelled',
            'error_message' => 'cancelled_by_agent',
        ]);

        $fresh = $this->findOwned($agent['agent_id'], $intentId);

        return $this->present($fresh ?? $row);
    }

    /**
     * @param array{agent_id: string, user_phone: string, allow_autonomous: bool, name?: string} $agent
     * @param array{type: string, value: string}|null $memo
     * @param array<string, mixed> $extraPayload
     * @return array<string, mixed>
     */
    private function createPasskeySend(
        array $agent,
        string $amount,
        string $currency,
        string $chain,
        string $recipient,
        string $purpose,
        string $idem,
        ?array $memo,
        string $intentType,
        array $extraPayload = []
    ): array {
        $phone = $agent['user_phone'];
        $user = $this->users->findByPhone($phone);
        if (!is_array($user)) {
            throw new \InvalidArgumentException('Owner Sendra account not found');
        }
        if (!StellarPasskeyUrls::shouldUsePasskeyForStellar($user)) {
            throw new \InvalidArgumentException(
                'Owner must use a Stellar passkey wallet (preferred_stellar_wallet=passkey)'
            );
        }
        if (!empty($user['pending_tx_id'])) {
            throw new \InvalidArgumentException('Owner already has a pending transaction; cancel it first');
        }

        // Token expiry is unix-time (timezone-safe). DATETIME expiry must match MySQL NOW()
        // (server local), not PHP date() under UTC.
        $expiresAtUnix = time() + self::TTL_SECONDS;
        $expiresAtSql = $this->mysqlExpiryDatetime(self::TTL_SECONDS);
        $intentId = bin2hex(random_bytes(16));
        $agentLabel = trim((string) ($agent['name'] ?? '')) !== ''
            ? (string) $agent['name']
            : substr($agent['agent_id'], 0, 8);

        $feeRouter = new AgentWaFeeRouter($this->db, $this->pendingTx, $this->stellar);
        $feeAmount = $feeRouter->billableFeeUsd($phone);
        $netAmount = $amount;
        $grossAmount = $amount;
        $pendingRecipient = $recipient;
        $finalDestination = $recipient;
        $feeHopMeta = [];
        if ($feeAmount > 0) {
            if (!AgentWaFeeRouter::isConfigured()) {
                throw new \InvalidArgumentException(
                    'WhatsApp fee is due but Sendra Stellar fee wallet (voucher escrow) is not configured'
                );
            }
            $grossAmount = number_format((float) $amount + $feeAmount, 2, '.', '');
            $pendingRecipient = StellarAddress::normalize(AgentWaFeeRouter::escrowAddress());
            $feeHopMeta = [
                AgentWaFeeRouter::META_FLAG => true,
                'final_destination' => $finalDestination,
                'net_amount' => $netAmount,
                'fee_amount' => number_format($feeAmount, 2, '.', ''),
                'fee_wallet' => $pendingRecipient,
                'fee_reserved' => true,
            ];
            // Reserve immediately so a parallel intent cannot bill the same fee twice.
            $feeRouter->reserveOwnerWaFee($phone, $feeAmount);
        }

        $shortFinal = substr($finalDestination, 0, 8) . '...' . substr($finalDestination, -4);
        $shortPending = substr($pendingRecipient, 0, 8) . '...' . substr($pendingRecipient, -4);

        $pendingId = $this->pendingTx->create([
            'user_phone' => $phone,
            'tx_type' => 'transfer',
            'amount' => $grossAmount,
            'currency' => $currency,
            'recipient_address' => $pendingRecipient,
            'human_description' => json_encode([
                'kind' => 'transfer',
                'aptos_v2' => true,
                'chain' => $chain,
                'agent_intent' => true,
                'agent_intent_id' => $intentId,
                'agent_id' => $agent['agent_id'],
                'agent_name' => $agentLabel,
                'purpose' => $purpose,
                'origin_whatsapp_phone_id' => $this->whatsapp->getPhoneNumberId(),
                'stellar_memo' => $memo,
                'summary' => $feeAmount > 0
                    ? "Agent {$agentLabel}: send {$netAmount} {$currency} to {$shortFinal} + {$feeAmount} WA fee via Sendra router — {$purpose}"
                    : "Agent {$agentLabel}: send {$netAmount} {$currency} on Stellar to {$shortFinal} — {$purpose}",
            ] + $feeHopMeta + $extraPayload, JSON_UNESCAPED_UNICODE),
            'expires_at' => $expiresAtSql,
        ]);

        $this->users->setPendingTransaction($phone, $pendingId);
        $confirmUrl = StellarPasskeyUrls::buildConfirmUrl($pendingId, $phone, $expiresAtUnix);

        $memoDisplay = StellarMemo::display($memo);
        $memoLine = $memoDisplay !== '' ? "Memo: *{$memoDisplay}*\n" : '';
        $feeBlock = '';
        if ($feeAmount > 0) {
            $feeBlock =
                "To: `{$shortFinal}`\n" .
                "WhatsApp notify fee: *{$feeAmount} {$currency}*\n" .
                "Total debit: *{$grossAmount} {$currency}*\n" .
                "_Fee is routed via Sendra, then *{$netAmount}* is forwarded to the destination._\n";
        } else {
            $feeBlock = "To: `{$shortPending}`\n";
        }
        $bodyText =
            "🤖 *Agent payment request*\n\n" .
            "Agent: *{$agentLabel}*\n" .
            "Purpose: {$purpose}\n\n" .
            "Send: *{$netAmount} {$currency}* on Stellar\n" .
            $feeBlock .
            $memoLine .
            "\nApprove with your passkey, or type *cancel*.";

        $notify = $this->notifyOwnerPasskeyApproval($phone, $bodyText, $confirmUrl, $amount, $currency, $purpose);

        $status = $notify['status'] === 'needs_user_open_chat' ? 'needs_user_open_chat' : 'awaiting_approval';

        $this->insertIntent([
            'id' => $intentId,
            'agent_id' => $agent['agent_id'],
            'user_phone' => $phone,
            'intent_type' => $intentType,
            'mode' => 'passkey',
            'status' => $status,
            'amount' => $netAmount,
            'currency' => $currency,
            'chain' => $chain,
            'recipient_address' => $finalDestination,
            'purpose' => $purpose,
            'wa_window' => $notify['wa_window'],
            'wa_notify_status' => $notify['wa_notify_status'],
            // Notify fee (template) accrues on the user; hop fee is billed from that balance on this send.
            'wa_fee_usd' => $feeAmount > 0 ? $feeAmount : $notify['wa_fee_usd'],
            'idempotency_key' => $idem !== '' ? $idem : null,
            'pending_tx_id' => $pendingId,
            'payload_json' => json_encode([
                'confirm_url' => $confirmUrl,
                'memo' => $memo,
                'wa' => $notify,
                'fee_hop' => $feeAmount > 0 ? [
                    'gross_amount' => $grossAmount,
                    'net_amount' => $netAmount,
                    'fee_amount' => number_format($feeAmount, 2, '.', ''),
                    'fee_wallet' => $pendingRecipient,
                    'final_destination' => $finalDestination,
                ] : null,
            ] + $extraPayload, JSON_UNESCAPED_UNICODE),
            'expires_at' => $expiresAtSql,
        ]);

        if ($notify['wa_fee_usd'] > 0) {
            $this->accrueOwnerWaFee($phone, $notify['wa_fee_usd']);
        }

        $row = $this->findOwned($agent['agent_id'], $intentId);

        return $this->present($row ?? ['id' => $intentId, 'status' => $status]);
    }

    private function mysqlExpiryDatetime(int $ttlSeconds): string
    {
        $ttlSeconds = max(60, $ttlSeconds);
        $stmt = $this->db->query('SELECT DATE_ADD(NOW(), INTERVAL ' . (int) $ttlSeconds . ' SECOND)');
        $raw = $stmt ? $stmt->fetchColumn() : false;

        return is_string($raw) && $raw !== ''
            ? $raw
            : gmdate('Y-m-d H:i:s', time() + $ttlSeconds);
    }

    /**
     * Retry WhatsApp notify after the owner opens the 23h window (or when a utility template is configured).
     *
     * @param array{agent_id: string, user_phone: string, name?: string} $agent
     * @return array<string, mixed>
     */
    public function notify(array $agent, string $intentId): array
    {
        $row = $this->findOwned($agent['agent_id'], $intentId);
        if ($row === null) {
            throw new \InvalidArgumentException('Intent not found');
        }
        if ((string) ($row['mode'] ?? '') !== 'passkey') {
            throw new \InvalidArgumentException('Only passkey intents can be notified');
        }

        $status = (string) ($row['status'] ?? '');
        if (!in_array($status, ['awaiting_approval', 'needs_user_open_chat'], true)) {
            throw new \InvalidArgumentException('Intent is not awaiting approval');
        }

        $payload = json_decode((string) ($row['payload_json'] ?? ''), true);
        $confirmUrl = is_array($payload) ? trim((string) ($payload['confirm_url'] ?? '')) : '';
        if ($confirmUrl === '') {
            throw new \InvalidArgumentException('Intent has no confirm_url');
        }

        $amount = (string) ($row['amount'] ?? '');
        $currency = (string) ($row['currency'] ?? 'USDC');
        $purpose = (string) ($row['purpose'] ?? '');
        $recipient = (string) ($row['recipient_address'] ?? '');
        $shortAddr = strlen($recipient) > 12
            ? substr($recipient, 0, 8) . '...' . substr($recipient, -4)
            : $recipient;
        $agentLabel = trim((string) ($agent['name'] ?? '')) !== ''
            ? (string) $agent['name']
            : substr($agent['agent_id'], 0, 8);

        $bodyText =
            "🤖 *Agent payment request*\n\n" .
            "Agent: *{$agentLabel}*\n" .
            "Purpose: {$purpose}\n\n" .
            "Send: *{$amount} {$currency}* on Stellar\n" .
            "To: `{$shortAddr}`\n\n" .
            'Approve with your passkey, or type *cancel*.';

        $alreadyFee = (float) ($row['wa_fee_usd'] ?? 0);
        $notify = $this->notifyOwnerPasskeyApproval(
            $agent['user_phone'],
            $bodyText,
            $confirmUrl,
            $amount,
            $currency,
            $purpose
        );

        $newStatus = $notify['status'] === 'needs_user_open_chat' ? 'needs_user_open_chat' : 'awaiting_approval';
        $feeToAccrue = 0.0;
        if ($notify['wa_fee_usd'] > 0 && $alreadyFee <= 0) {
            $feeToAccrue = $notify['wa_fee_usd'];
        }

        $payloadOut = is_array($payload) ? $payload : [];
        $payloadOut['wa'] = $notify;

        $this->updateIntent($intentId, [
            'status' => $newStatus,
            'wa_window' => $notify['wa_window'],
            'wa_notify_status' => $notify['wa_notify_status'],
            'wa_fee_usd' => $alreadyFee > 0 ? $alreadyFee : $notify['wa_fee_usd'],
            'payload_json' => json_encode($payloadOut, JSON_UNESCAPED_UNICODE),
            'error_message' => $newStatus === 'needs_user_open_chat'
                ? 'owner_outside_whatsapp_window'
                : null,
        ]);

        if ($feeToAccrue > 0) {
            $this->accrueOwnerWaFee($agent['user_phone'], $feeToAccrue);
        }

        $fresh = $this->findOwned($agent['agent_id'], $intentId);

        return $this->present($fresh ?? $row);
    }

    /**
     * @param array{agent_id: string, user_phone: string, allow_autonomous: bool, name?: string} $agent
     * @param array{type: string, value: string}|null $memo
     * @param array<string, mixed> $extraPayload
     * @return array<string, mixed>
     */
    private function createAutonomousSend(
        array $agent,
        string $amount,
        string $currency,
        string $chain,
        string $recipient,
        string $purpose,
        string $idem,
        ?array $memo,
        string $intentType,
        array $extraPayload = []
    ): array {
        if (empty($agent['allow_autonomous'])) {
            throw new \InvalidArgumentException('This agent is not allowed to use autonomous mode');
        }

        $demoAddress = trim((string) ($_ENV['AGENT_DEMO_STELLAR_ADDRESS'] ?? getenv('AGENT_DEMO_STELLAR_ADDRESS') ?: ''));
        $demoKey = trim((string) (
            $_ENV['AGENT_DEMO_STELLAR_ENCRYPTED_PRIVATE_KEY']
            ?? getenv('AGENT_DEMO_STELLAR_ENCRYPTED_PRIVATE_KEY')
            ?: ''
        ));
        if ($demoAddress === '' || $demoKey === '') {
            throw new \InvalidArgumentException(
                'Autonomous demo wallet not configured (AGENT_DEMO_STELLAR_ADDRESS / AGENT_DEMO_STELLAR_ENCRYPTED_PRIVATE_KEY)'
            );
        }
        if (!StellarAddress::isValid($demoAddress)) {
            throw new \InvalidArgumentException('AGENT_DEMO_STELLAR_ADDRESS is invalid');
        }
        $demoAddress = StellarAddress::normalize($demoAddress);

        $intentId = bin2hex(random_bytes(16));
        $expiresAt = time() + self::TTL_SECONDS;
        $this->insertIntent([
            'id' => $intentId,
            'agent_id' => $agent['agent_id'],
            'user_phone' => $agent['user_phone'],
            'intent_type' => $intentType,
            'mode' => 'autonomous',
            'status' => 'processing',
            'amount' => $amount,
            'currency' => $currency,
            'chain' => $chain,
            'recipient_address' => $recipient,
            'purpose' => $purpose,
            'idempotency_key' => $idem !== '' ? $idem : null,
            'pending_tx_id' => null,
            'payload_json' => json_encode([
                'demo_wallet' => $demoAddress,
                'memo' => $memo,
            ] + $extraPayload, JSON_UNESCAPED_UNICODE),
            'expires_at' => date('Y-m-d H:i:s', $expiresAt),
        ]);

        $payload = [
            'sender_address' => $demoAddress,
            'encrypted_stellar_private_key' => $demoKey,
            'recipient' => $recipient,
            'amount' => $amount,
            'currency' => $currency,
        ];
        if (is_array($memo) && isset($memo['type'], $memo['value'])) {
            $payload['memo_type'] = (string) $memo['type'];
            $payload['memo'] = (string) $memo['value'];
        }

        $result = $this->stellar->executeGasless($payload);
        if (!empty($result['success'])) {
            $hash = (string) ($result['tx_hash'] ?? '');
            $explorer = (string) ($result['explorer_url'] ?? '');
            $this->updateIntent($intentId, [
                'status' => 'completed',
                'result_json' => json_encode([
                    'tx_hash' => $hash,
                    'explorer_url' => $explorer,
                    'demo_wallet' => $demoAddress,
                ], JSON_UNESCAPED_UNICODE),
            ]);
        } else {
            $err = mb_substr((string) ($result['error'] ?? 'autonomous_send_failed'), 0, 512);
            $this->updateIntent($intentId, [
                'status' => 'failed',
                'error_message' => $err,
                'result_json' => json_encode([
                    'raw_error' => mb_substr((string) ($result['raw'] ?? ''), 0, 1000),
                ], JSON_UNESCAPED_UNICODE),
            ]);
        }

        $row = $this->findOwned($agent['agent_id'], $intentId);

        return $this->present($row ?? ['id' => $intentId, 'status' => 'failed']);
    }

    private function resolveRecipient(string $recipient, string $chain): string
    {
        $recipient = trim($recipient);
        if ($recipient === '') {
            throw new \InvalidArgumentException('recipient is required');
        }

        if ($chain === WalletChoice::STELLAR || $chain === 'stellar') {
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
            throw new \InvalidArgumentException('Invalid Stellar recipient (G…/C… or phone)');
        }

        throw new \InvalidArgumentException('Unsupported chain');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function refreshFromPending(array $row): array
    {
        $pendingId = trim((string) ($row['pending_tx_id'] ?? ''));
        if ($pendingId === '') {
            return $row;
        }
        $pending = $this->pendingTx->findById($pendingId);
        if (!is_array($pending)) {
            return $row;
        }

        $meta = $this->pendingTx->decodeMeta($pending);
        $pStatus = (string) ($pending['status'] ?? '');
        $mapped = match ($pStatus) {
            'pending' => 'awaiting_approval',
            'processing' => 'processing',
            'confirmed' => 'completed',
            'failed' => 'failed',
            'cancelled' => 'cancelled',
            'expired' => 'expired',
            default => (string) ($row['status'] ?? 'awaiting_approval'),
        };

        // Fee hop: user leg confirmed on escrow, but destination forward may still be pending.
        if ($pStatus === 'confirmed' && !empty($meta[AgentWaFeeRouter::META_FLAG])) {
            if (empty($meta['fee_hop_forward_tx_hash'])) {
                $mapped = ((string) ($row['status'] ?? '') === 'forwarding_failed')
                    ? 'forwarding_failed'
                    : 'forwarding';
            } else {
                $mapped = 'completed';
            }
        }

        if ($mapped !== (string) ($row['status'] ?? '')) {
            $patch = ['status' => $mapped];
            if ($mapped === 'completed') {
                $patch['result_json'] = json_encode([
                    'tx_hash' => (string) ($pending['tx_hash'] ?? $meta['transfer_tx_hash'] ?? ''),
                    'pending_tx_id' => $pendingId,
                    'fee_hop' => !empty($meta[AgentWaFeeRouter::META_FLAG]),
                    'forward_tx_hash' => $meta['fee_hop_forward_tx_hash'] ?? null,
                    'final_destination' => $meta['final_destination'] ?? null,
                    'net_amount' => $meta['net_amount'] ?? null,
                    'fee_amount' => $meta['fee_amount'] ?? null,
                ], JSON_UNESCAPED_UNICODE);
            }
            if ($mapped === 'failed') {
                $patch['error_message'] = 'pending_tx_failed';
            }
            $this->updateIntent((string) $row['id'], $patch);
            $fresh = $this->findOwned((string) $row['agent_id'], (string) $row['id']);
            if (is_array($fresh)) {
                return $fresh;
            }
        }

        return $row;
    }

    /**
     * Send owner approval ping respecting the WhatsApp 23h window.
     *
     * @return array{
     *   status: string,
     *   wa_window: string,
     *   wa_notify_status: string,
     *   wa_fee_usd: float,
     *   message?: string
     * }
     */
    private function notifyOwnerPasskeyApproval(
        string $phone,
        string $bodyText,
        string $confirmUrl,
        string $amount,
        string $currency,
        string $purpose
    ): array {
        $inside = WhatsAppMessagingWindow::canSendTo($this->db, $phone);
        if ($inside) {
            $result = $this->whatsapp->sendCTAUrlButton($phone, $bodyText, 'Authenticate', $confirmUrl);
            $ok = !empty($result['success']) || (isset($result['blocked']) && !$result['blocked']);
            // makeRequest shapes vary; treat non-blocked as attempted session send.
            if (!empty($result['blocked'])) {
                return [
                    'status' => 'needs_user_open_chat',
                    'wa_window' => 'outside',
                    'wa_notify_status' => 'blocked_session',
                    'wa_fee_usd' => 0.0,
                    'message' => 'WhatsApp session send blocked; owner must message Sendra first',
                ];
            }

            return [
                'status' => 'awaiting_approval',
                'wa_window' => 'inside',
                'wa_notify_status' => 'sent_session',
                'wa_fee_usd' => 0.0,
                'wa_send_ok' => $ok,
            ];
        }

        $template = trim((string) (
            $_ENV['AGENT_WA_UTILITY_TEMPLATE']
            ?? getenv('AGENT_WA_UTILITY_TEMPLATE')
            ?: ''
        ));
        if ($template !== '') {
            $fee = $this->utilityFeeUsd();
            $params = [
                $amount . ' ' . $currency,
                mb_substr($purpose, 0, 60),
            ];
            $result = $this->whatsapp
                ->allowOutsideMessagingWindow(true)
                ->sendTemplate($phone, $template, $params);
            if (!empty($result['blocked'])) {
                return [
                    'status' => 'needs_user_open_chat',
                    'wa_window' => 'outside',
                    'wa_notify_status' => 'template_blocked',
                    'wa_fee_usd' => 0.0,
                    'message' => 'Utility template send failed',
                ];
            }

            return [
                'status' => 'awaiting_approval',
                'wa_window' => 'outside',
                'wa_notify_status' => 'sent_template',
                'wa_fee_usd' => $fee,
                'template' => $template,
                'message' => 'Sent paid utility template; fee accrued for next transaction',
            ];
        }

        return [
            'status' => 'needs_user_open_chat',
            'wa_window' => 'outside',
            'wa_notify_status' => 'needs_user_open_chat',
            'wa_fee_usd' => 0.0,
            'message' => 'Owner outside 23h WhatsApp window. Ask them to message Sendra, then POST /v1/intents/{id}/notify',
            'confirm_url' => $confirmUrl,
        ];
    }

    private function utilityFeeUsd(): float
    {
        $raw = trim((string) ($_ENV['AGENT_WA_UTILITY_FEE_USD'] ?? getenv('AGENT_WA_UTILITY_FEE_USD') ?: ''));
        if ($raw !== '' && is_numeric($raw)) {
            return max(0.0, (float) $raw);
        }

        return self::DEFAULT_UTILITY_FEE_USD;
    }

    private function accrueOwnerWaFee(string $phone, float $feeUsd): void
    {
        if ($feeUsd <= 0) {
            return;
        }
        try {
            $stmt = $this->db->prepare(
                'UPDATE users
                 SET pending_agent_wa_fee_usd = pending_agent_wa_fee_usd + :fee
                 WHERE phone_number = :phone
                 LIMIT 1'
            );
            $stmt->execute(['fee' => number_format($feeUsd, 6, '.', ''), 'phone' => $phone]);
        } catch (\Throwable $e) {
            error_log('AgentIntentService accrueOwnerWaFee: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $payload = json_decode((string) ($row['payload_json'] ?? ''), true);
        $result = json_decode((string) ($row['result_json'] ?? ''), true);

        return [
            'id' => (string) ($row['id'] ?? ''),
            'agent_id' => (string) ($row['agent_id'] ?? ''),
            'type' => (string) ($row['intent_type'] ?? ''),
            'mode' => (string) ($row['mode'] ?? ''),
            'status' => (string) ($row['status'] ?? ''),
            'amount' => $row['amount'] ?? null,
            'currency' => $row['currency'] ?? null,
            'chain' => $row['chain'] ?? null,
            'recipient' => $row['recipient_address'] ?? null,
            'purpose' => $row['purpose'] ?? null,
            'pending_tx_id' => $row['pending_tx_id'] ?? null,
            'confirm_url' => is_array($payload) ? ($payload['confirm_url'] ?? null) : null,
            'whatsapp' => [
                'window' => $row['wa_window'] ?? null,
                'notify_status' => $row['wa_notify_status'] ?? null,
                'fee_usd' => isset($row['wa_fee_usd']) ? (float) $row['wa_fee_usd'] : 0.0,
                'fee_charged_at' => $row['wa_fee_charged_at'] ?? null,
            ],
            'fee_hop' => is_array($payload) ? ($payload['fee_hop'] ?? null) : null,
            'result' => is_array($result) ? $result : null,
            'error' => $row['error_message'] ?? null,
            'expires_at' => $row['expires_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findOwned(string $agentId, string $intentId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM agent_intents WHERE id = :id AND agent_id = :agent_id LIMIT 1'
        );
        $stmt->execute(['id' => $intentId, 'agent_id' => $agentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findByIdempotency(string $agentId, string $idem): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM agent_intents WHERE agent_id = :agent_id AND idempotency_key = :idem LIMIT 1'
        );
        $stmt->execute(['agent_id' => $agentId, 'idem' => $idem]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function insertIntent(array $data): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO agent_intents
                (id, agent_id, user_phone, intent_type, mode, status, amount, currency, chain,
                 recipient_address, purpose, wa_window, wa_notify_status, wa_fee_usd,
                 idempotency_key, pending_tx_id, payload_json, expires_at, created_at)
             VALUES
                (:id, :agent_id, :user_phone, :intent_type, :mode, :status, :amount, :currency, :chain,
                 :recipient_address, :purpose, :wa_window, :wa_notify_status, :wa_fee_usd,
                 :idempotency_key, :pending_tx_id, :payload_json, :expires_at, NOW())'
        );
        $stmt->execute([
            'id' => $data['id'],
            'agent_id' => $data['agent_id'],
            'user_phone' => $data['user_phone'],
            'intent_type' => $data['intent_type'],
            'mode' => $data['mode'],
            'status' => $data['status'],
            'amount' => $data['amount'],
            'currency' => $data['currency'],
            'chain' => $data['chain'],
            'recipient_address' => $data['recipient_address'],
            'purpose' => $data['purpose'],
            'wa_window' => $data['wa_window'] ?? null,
            'wa_notify_status' => $data['wa_notify_status'] ?? null,
            'wa_fee_usd' => number_format((float) ($data['wa_fee_usd'] ?? 0), 6, '.', ''),
            'idempotency_key' => $data['idempotency_key'],
            'pending_tx_id' => $data['pending_tx_id'],
            'payload_json' => $data['payload_json'],
            'expires_at' => $data['expires_at'],
        ]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function updateIntent(string $id, array $fields): void
    {
        $allowed = [
            'status' => true,
            'error_message' => true,
            'result_json' => true,
            'pending_tx_id' => true,
            'payload_json' => true,
            'wa_window' => true,
            'wa_notify_status' => true,
            'wa_fee_usd' => true,
            'wa_fee_charged_at' => true,
        ];
        $sets = [];
        $params = ['id' => $id];
        foreach ($fields as $k => $v) {
            if (!isset($allowed[$k])) {
                continue;
            }
            $sets[] = "{$k} = :{$k}";
            $params[$k] = $v;
        }
        if ($sets === []) {
            return;
        }
        $sql = 'UPDATE agent_intents SET ' . implode(', ', $sets) . ' WHERE id = :id LIMIT 1';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
    }

    private static function normalizeAmount(mixed $raw): ?string
    {
        if (is_int($raw) || is_float($raw)) {
            $n = (float) $raw;
        } elseif (is_string($raw)) {
            $raw = trim(str_replace(',', '', $raw));
            if ($raw === '' || !is_numeric($raw)) {
                return null;
            }
            $n = (float) $raw;
        } else {
            return null;
        }
        if ($n <= 0 || $n > 1_000_000) {
            return null;
        }

        return number_format($n, 2, '.', '');
    }

    /**
     * @return array{type: string, value: string}|null
     */
    private static function parseMemo(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_string($raw)) {
            $v = trim($raw);
            if ($v === '') {
                return null;
            }
            if (ctype_digit($v)) {
                return ['type' => 'id', 'value' => $v];
            }

            return ['type' => 'text', 'value' => mb_substr($v, 0, 28)];
        }
        if (is_array($raw) && isset($raw['type'], $raw['value'])) {
            return [
                'type' => (string) $raw['type'],
                'value' => (string) $raw['value'],
            ];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function safePayloadSlice(array $body): array
    {
        $copy = $body;
        unset($copy['idempotency_key'], $copy['mode']);

        return $copy;
    }
}
