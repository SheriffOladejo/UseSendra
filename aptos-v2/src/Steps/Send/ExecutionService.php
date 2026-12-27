<?php

declare(strict_types=1);

namespace AptosV2\Steps\Send;

use App\Models\User;
use App\Services\WhatsAppService;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Persistence\UserRepository;
use AptosV2\Support\PhoneNormalizer;
use AptosV2\Support\PinPromptService;
use AptosV2\Support\AptosAddress;
use AptosV2\Support\AptosPasskeyUrls;
use AptosV2\Support\ArcAddress;
use AptosV2\Support\ArcGasFee;
use AptosV2\Support\ArcPasskeyUrls;
use AptosV2\Support\StellarPasskeyUrls;
use AptosV2\Support\ArcWalletService;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarMemo;
use AptosV2\Support\CustodialMigration;
use AptosV2\Support\SendBalanceGuard;
use AptosV2\Support\V2PinConfirmUrls;
use AptosV2\Support\VoucherCreationService;
use AptosV2\Support\WalletChoice;
use App\Services\StellarMemoHopRouter;

final class ExecutionService
{
    public function __construct(
        private WhatsAppService $whatsapp,
        private User $userModel,
        private UserRepository $users,
        private PendingTransactionRepository $pendingTx,
        private VoucherCreationService $vouchers,
        private PinPromptService $pinPrompts,
    ) {
    }

    /**
     * @param array{
     *   amount: string,
     *   currency: string,
     *   recipient: string,
     *   chain?: string,
     *   stellar_memo?: array{type: string, value: string}|null,
     *   memo_prompted?: bool,
     *   recipient_name?: ?string
     * } $parsed
     */
    public function initiate(StepContext $ctx, array $parsed): StepResult
    {
        $from = $ctx->from;
        $user = $ctx->user;

        if (!empty($user['pending_tx_id'])) {
            $this->whatsapp->sendMessage(
                $from,
                "⚠️ You already have a pending transaction. Tap *Enter PIN* on our last message, or type *cancel*."
            );

            return StepResult::complete(['action' => 'send_pending_exists']);
        }

        $amount = $parsed['amount'];
        $currency = $parsed['currency'];
        $recipient = trim((string) $parsed['recipient']);
        $chain = strtolower((string) ($parsed['chain'] ?? WalletChoice::APTOS));
        $recipientName = isset($parsed['recipient_name']) && is_string($parsed['recipient_name'])
            ? $parsed['recipient_name']
            : null;
        $stellarMemo = array_key_exists('stellar_memo', $parsed)
            ? (is_array($parsed['stellar_memo'] ?? null) ? $parsed['stellar_memo'] : null)
            : null;
        $memoPrompted = !empty($parsed['memo_prompted']);
        $externalStellarAddress = false;

        if ($chain === WalletChoice::ARC) {
            $hasCustodialArc = !empty($user['arc_address']) && !empty($user['encrypted_arc_private_key']);
            $hasPasskeyArc = ArcPasskeyUrls::userHasPasskey($user);
            if (!$hasCustodialArc && !$hasPasskeyArc) {
                /** @var ArcWalletService $arc */
                $arc = $ctx->services->get('arc_wallet');
                $arc->promptCreate($this->whatsapp, $from);

                return StepResult::complete(['action' => 'send_arc_missing']);
            }
            if (strtoupper($currency) !== 'USDC') {
                $this->whatsapp->sendMessage($from, 'Arc sends are *USDC* only.');

                return StepResult::complete(['action' => 'send_arc_usdc_only']);
            }
            if (ArcAddress::isValid($recipient)) {
                $recipient = ArcAddress::normalize($recipient);
            }
        }

        if ($chain === WalletChoice::STELLAR) {
            $hasCustodialStellar = !empty($user['stellar_address']) && !empty($user['encrypted_stellar_private_key']);
            $hasPasskeyStellar = StellarPasskeyUrls::userHasPasskey($user);
            if (!$hasCustodialStellar && !$hasPasskeyStellar) {
                /** @var \AptosV2\Support\StellarWalletService $stellar */
                $stellar = $ctx->services->get('stellar_wallet');
                $stellar->promptCreate($this->whatsapp, $from);

                return StepResult::complete(['action' => 'send_stellar_missing']);
            }
            if (strtoupper($currency) === 'USDT0') {
                $currency = 'USDT';
            }
            // Prefer external G/C address even if WhatsApp wrapped it with hyphens/spaces.
            if (StellarAddress::isValid($recipient)) {
                $recipient = StellarAddress::normalize($recipient);
            }
        }

        $lookupPhone = PhoneNormalizer::normalize($recipient);
        $stellarLike = (bool) preg_match('/^[GC]/i', preg_replace('/[\s\-]+/', '', $recipient) ?? $recipient);
        $looksLikePhone = !str_starts_with(strtolower($recipient), '0x')
            && !StellarAddress::isValid($recipient)
            && !$stellarLike
            && strlen($lookupPhone) >= 7 && strlen($lookupPhone) <= 15;

        $canSwitchChain = false;
        $switchRecipient = '';
        $recipientUserRow = null;

        if ($looksLikePhone) {
            $recipientUser = $this->users->findByPhone($lookupPhone);
            $canSwitchChain = true;
            $switchRecipient = $lookupPhone;
            $recipientUserRow = is_array($recipientUser) ? $recipientUser : null;

            if ($chain === WalletChoice::ARC) {
                $recipientRow = is_array($recipientUser) ? $recipientUser : [];
                $recipientArc = ArcAddress::activeFromUser($recipientRow);
                if (!is_array($recipientUser)) {
                    $result = $this->vouchers->create($from, $user, $lookupPhone, $amount, $currency, WalletChoice::ARC);

                    return StepResult::complete(['action' => 'send_voucher'] + $result);
                }
                if ($recipientArc === null) {
                    $this->whatsapp->sendMessage(
                        $from,
                        "They don't have a Sendra Arc wallet yet.\nAsk them to open Sendra and tap *Create Arc*, or send to their Arc address."
                    );

                    return StepResult::complete(['action' => 'send_recipient_no_arc']);
                }
                $recipientName = is_string($recipientUser['username'] ?? null)
                    ? $recipientUser['username']
                    : $lookupPhone;
                $recipient = $recipientArc;
            } elseif ($chain === WalletChoice::STELLAR) {
                $recipientRow = is_array($recipientUser) ? $recipientUser : [];
                $recipientStellar = StellarAddress::activeFromUser($recipientRow);
                if (!is_array($recipientUser)) {
                    $result = $this->vouchers->create($from, $user, $lookupPhone, $amount, $currency, WalletChoice::STELLAR);

                    return StepResult::complete(['action' => 'send_voucher'] + $result);
                }
                if ($recipientStellar === null) {
                    $this->whatsapp->sendMessage(
                        $from,
                        "They don't have a Sendra Stellar wallet yet.\nAsk them to open Sendra and tap *Create Stellar*, or send to their Stellar address."
                    );

                    return StepResult::complete(['action' => 'send_recipient_no_stellar']);
                }
                $recipientName = is_string($recipientUser['username'] ?? null)
                    ? $recipientUser['username']
                    : $lookupPhone;
                $recipient = $recipientStellar;
            } else {
                $recipientRow = is_array($recipientUser) ? $recipientUser : [];
                $recipientAptos = AptosAddress::activeFromUser($recipientRow);
                if (!is_array($recipientUser) || $recipientAptos === null) {
                    $result = $this->vouchers->create($from, $user, $lookupPhone, $amount, $currency, WalletChoice::APTOS);

                    return StepResult::complete(['action' => 'send_voucher'] + $result);
                }

                $recipientName = is_string($recipientUser['username'] ?? null)
                    ? $recipientUser['username']
                    : $lookupPhone;
                $recipient = $recipientAptos;
                error_log("Send v2: resolved phone {$lookupPhone} to {$recipient} ({$recipientName})");
            }
        } elseif ($chain === WalletChoice::STELLAR) {
            if (!StellarAddress::isValid($recipient)) {
                $this->whatsapp->sendMessage(
                    $from,
                    "⚠️ Invalid Stellar recipient.\n\nSend to a *phone number* or a Stellar address (`G…` or `C…`).\n\nTip: paste the address on one line with no spaces or dashes."
                );

                return StepResult::complete(['action' => 'send_invalid_recipient']);
            }
            $recipient = StellarAddress::normalize($recipient);
            $externalStellarAddress = true;
        } elseif ($chain === WalletChoice::ARC) {
            if (!ArcAddress::isValid($recipient)) {
                $this->whatsapp->sendMessage(
                    $from,
                    "⚠️ Invalid Arc recipient.\n\nSend to a *phone number* or an Arc address (`0x` and 40 hex characters)."
                );

                return StepResult::complete(['action' => 'send_invalid_recipient']);
            }
            $recipient = ArcAddress::normalize($recipient);
        } elseif (!preg_match('/^0x[a-fA-F0-9]{60,64}$/', $recipient)) {
            $this->whatsapp->sendMessage(
                $from,
                "⚠️ Invalid recipient.\n\n" .
                'Send to a *phone number* (e.g. `2348012345678`) or an *Aptos address* (e.g. `0x1234...`).'
            );

            return StepResult::complete(['action' => 'send_invalid_recipient']);
        }

        if ($chain === WalletChoice::APTOS
            && empty($user['encrypted_private_key'])
            && !AptosPasskeyUrls::userHasPasskey($user)
        ) {
            return $this->petraRedirect($from, $amount, $currency, $recipient, $recipientName);
        }

        // Block before memo / PIN / passkey when the chosen network cannot cover the amount.
        // Arc keeps its fee-aware check inside queueForPin.
        if ($chain !== WalletChoice::ARC) {
            $blocked = SendBalanceGuard::blockIfInsufficient(
                $ctx,
                $this->whatsapp,
                $user,
                $amount,
                $currency,
                $chain,
                $canSwitchChain,
                $switchRecipient,
                $recipientUserRow
            );
            if ($blocked !== null) {
                return $blocked;
            }
        }

        if ($chain === WalletChoice::STELLAR && $externalStellarAddress && !$memoPrompted) {
            $shortAddr = substr($recipient, 0, 8) . '...' . substr($recipient, -4);
            $ctx->whatsapp()->sendButtonMessage(
                $from,
                "📤 Sending *{$amount} {$currency}* on Stellar to `{$shortAddr}`.\n\n"
                . "Does this account need a *memo*?\n\n"
                . "Reply with the memo (numbers or text), or tap *Skip* if none is required.",
                ['send_memo_skip' => 'Skip']
            );

            return StepResult::transition('send', 'memo', [
                'amount' => $amount,
                'currency' => $currency,
                'recipient' => $recipient,
                'chain' => $chain,
                'recipient_name' => $recipientName,
            ], ['action' => 'send_memo_prompt']);
        }

        return $this->queueForPin(
            $ctx,
            $from,
            $user,
            $amount,
            $currency,
            $recipient,
            $recipientName,
            $chain,
            $stellarMemo,
            $canSwitchChain,
            $switchRecipient,
            $recipientUserRow
        );
    }

    /**
     * Continue after optional Stellar memo prompt.
     *
     * @param array<string, mixed> $parsed
     */
    public function queueAfterMemo(StepContext $ctx, array $parsed): StepResult
    {
        $parsed['memo_prompted'] = true;

        return $this->initiate($ctx, $parsed);
    }

    /**
     * @param array<string, mixed> $user
     * @param array{type: string, value: string}|null $stellarMemo
     * @param array<string, mixed>|null $recipientUserRow
     */
    private function queueForPin(
        StepContext $ctx,
        string $from,
        array $user,
        string $amount,
        string $currency,
        string $recipient,
        ?string $recipientName,
        string $chain = 'aptos',
        ?array $stellarMemo = null,
        bool $canSwitchChain = false,
        string $switchRecipient = '',
        ?array $recipientUserRow = null
    ): StepResult {
        if (CustodialMigration::interceptIfNeeded($this->whatsapp, $this->userModel, $this->pendingTx, $from, $user)) {
            return StepResult::complete(['action' => 'migration_required']);
        }

        $willUsePasskey = ($chain === WalletChoice::APTOS && AptosPasskeyUrls::shouldUsePasskeyForAptos($user))
            || ($chain === WalletChoice::ARC && ArcPasskeyUrls::shouldUsePasskeyForArc($user))
            || ($chain === WalletChoice::STELLAR && StellarPasskeyUrls::shouldUsePasskeyForStellar($user));
        if (empty($user['pin_hash']) && !$willUsePasskey) {
            $this->whatsapp->sendMessage(
                $from,
                "⚠️ You haven't set a PIN yet.\n" .
                'Set one now to enable transactions:'
            );
            $this->userModel->update($from, ['awaiting_pin_setup' => 1]);
            $this->pinPrompts->sendSetupPrompt($from);

            return StepResult::complete(['action' => 'send_no_pin']);
        }

        $shortAddr = substr($recipient, 0, 8) . '...' . substr($recipient, -4);
        $displayRecipient = $recipientName !== null ? "*{$recipientName}*" : "`{$shortAddr}`";
        $descRecipient = $recipientName !== null ? "{$recipientName} ({$shortAddr})" : $shortAddr;
        $chainLabel = WalletChoice::label($chain);

        $memoDisplay = StellarMemo::display($stellarMemo);

        $arcFeeEstimate = null;
        $arcFeeLine = '';
        if ($chain === WalletChoice::ARC) {
            $afford = ArcGasFee::assertCanSend($user, $amount, $recipient);
            $arcFeeEstimate = is_array($afford['estimate'] ?? null) ? $afford['estimate'] : null;
            if (empty($afford['ok'])) {
                return SendBalanceGuard::notifyArcInsufficient(
                    $ctx,
                    $this->whatsapp,
                    $user,
                    $amount,
                    (string) ($afford['error'] ?? 'Not enough Arc USDC for amount + network fee.'),
                    $canSwitchChain,
                    $switchRecipient,
                    $recipientUserRow
                );
            }
            $arcFeeLine = ArcGasFee::whatsappLine($arcFeeEstimate);
        }

        $useAptosPasskey = $chain === WalletChoice::APTOS && AptosPasskeyUrls::shouldUsePasskeyForAptos($user);
        $useArcPasskey = $chain === WalletChoice::ARC && ArcPasskeyUrls::shouldUsePasskeyForArc($user);
        $useStellarPasskey = $chain === WalletChoice::STELLAR && StellarPasskeyUrls::shouldUsePasskeyForStellar($user);

        // Passkey Soroban cannot carry classic memos → hop via Sendra pool G, then classic pay + memo.
        $memoHop = false;
        $pendingRecipient = $recipient;
        $memoHopMeta = [];
        if (
            $useStellarPasskey
            && $stellarMemo !== null
            && StellarAddress::isClassic($recipient)
            && StellarMemoHopRouter::isConfigured()
        ) {
            $memoHop = true;
            $pendingRecipient = StellarMemoHopRouter::poolAddress();
            $memoHopMeta = [
                StellarMemoHopRouter::META_FLAG => true,
                'final_destination' => $recipient,
            ];
        } elseif ($useStellarPasskey && $stellarMemo !== null) {
            $this->whatsapp->sendMessage(
                $from,
                "❌ This send needs a *memo*, but the destination isn't a classic Stellar G address "
                . "(or the memo-hop pool isn't configured).\n\nTry again without a memo, or contact support."
            );

            return StepResult::complete(['action' => 'send_stellar_passkey_memo_unsupported']);
        }

        $pendingId = $this->pendingTx->create([
            'user_phone' => $from,
            'tx_type' => 'transfer',
            'amount' => $amount,
            'currency' => $currency,
            'recipient_address' => $pendingRecipient,
            'human_description' => json_encode(array_merge([
                'kind' => 'transfer',
                'aptos_v2' => true,
                'chain' => $chain,
                'origin_whatsapp_phone_id' => $this->whatsapp->getPhoneNumberId(),
                'recipient_name' => $recipientName,
                'display_recipient' => $displayRecipient,
                'stellar_memo' => $stellarMemo,
                'summary' => "Send {$amount} {$currency} ({$chainLabel}) to {$descRecipient}"
                    . ($memoDisplay !== '' ? " memo {$memoDisplay}" : ''),
                'arc_fee_estimate_usdc' => $arcFeeEstimate['estimated_usdc'] ?? null,
                'arc_fee_prefund_usdc' => $arcFeeEstimate['prefund_usdc'] ?? null,
                'arc_fee_first_send' => !empty($arcFeeEstimate['first_send']),
            ], $memoHopMeta), JSON_UNESCAPED_UNICODE),
            'expires_at' => date('Y-m-d H:i:s', time() + 5 * 60),
        ]);

        $this->userModel->setPendingTransaction($from, $pendingId);

        if ($useAptosPasskey || $useArcPasskey || $useStellarPasskey) {
            $url = $useAptosPasskey
                ? AptosPasskeyUrls::buildConfirmUrl($pendingId, $from, time() + 300)
                : ($useArcPasskey
                    ? ArcPasskeyUrls::buildConfirmUrl($pendingId, $from, time() + 300)
                    : StellarPasskeyUrls::buildConfirmUrl($pendingId, $from, time() + 300));
            $memoLine = $memoDisplay !== '' ? "Memo: *{$memoDisplay}*\n" : '';
            $feeBlock = $arcFeeLine !== '' ? $arcFeeLine . "\n" : '';
            $this->whatsapp->sendCTAUrlButton(
                $from,
                "📤 *Confirm Transaction*\n\n" .
                "Send: *{$amount} {$currency}* on {$chainLabel}\n" .
                "To: {$displayRecipient}\n" .
                $memoLine .
                $feeBlock .
                "\n" .
                'Type *cancel* to abort.',
                'Authenticate',
                $url
            );

            $action = $useAptosPasskey
                ? 'send_aptos_passkey_queued'
                : ($useArcPasskey ? 'send_arc_passkey_queued' : 'send_stellar_passkey_queued');

            return StepResult::complete([
                'action' => $action,
                'pending_id' => $pendingId,
            ]);
        }

        $url = V2PinConfirmUrls::buildConfirmUrl(
            $pendingId,
            $from,
            time() + 300
        );

        $memoLinePin = $memoDisplay !== '' ? "Memo: *{$memoDisplay}*\n" : '';
        $feeBlockPin = $arcFeeLine !== '' ? $arcFeeLine . "\n" : '';
        $this->whatsapp->sendCTAUrlButton(
            $from,
            "📤 *Confirm Transaction*\n\n" .
            "Send: *{$amount} {$currency}* on {$chainLabel}\n" .
            "To: {$displayRecipient}\n" .
            $memoLinePin .
            $feeBlockPin .
            "\n" .
            "🔐 Tap *Enter PIN* below to confirm securely.\n\n" .
            'Type *cancel* to abort.',
            'Enter PIN',
            $url
        );

        return StepResult::complete([
            'action' => 'send_pin_queued',
            'pending_id' => $pendingId,
        ]);
    }

    private function petraRedirect(
        string $from,
        string $amount,
        string $currency,
        string $recipient,
        ?string $recipientName
    ): StepResult {
        $url = 'https://usesendra.com/client?action=send'
            . '&amount=' . rawurlencode($amount)
            . '&currency=' . rawurlencode($currency)
            . '&recipient=' . rawurlencode($recipient)
            . '&sender=' . rawurlencode($from);

        $toLabel = $recipientName !== null ? "*{$recipientName}*" : "`{$recipient}`";
        $summary = "📤 *New Transaction*\n\n" .
            "Send: *{$amount} {$currency}*\n" .
            "To: {$toLabel}\n\n" .
            'Click below to approve with your Petra wallet.';

        $this->whatsapp->sendCTAUrlButton($from, $summary, 'Approve Transaction', $url);

        return StepResult::complete(['action' => 'send_petra', 'account_type' => 'petra']);
    }
}
