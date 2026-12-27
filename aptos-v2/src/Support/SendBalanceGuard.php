<?php

declare(strict_types=1);

namespace AptosV2\Support;

use App\Services\WhatsAppService;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;

/**
 * Pre-auth balance checks for P2P send. Blocks PIN/passkey when the chosen
 * network cannot cover the amount, and surfaces per-network balances.
 */
final class SendBalanceGuard
{
    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed>|null $recipientUser
     */
    public static function blockIfInsufficient(
        StepContext $ctx,
        WhatsAppService $whatsapp,
        array $user,
        string $amountStr,
        string $asset,
        string $chain,
        bool $canSwitchChain,
        string $switchRecipient = '',
        ?array $recipientUser = null,
    ): ?StepResult {
        $asset = strtoupper(trim($asset));
        if ($asset === 'USDT0') {
            $asset = 'USDT';
        }
        $amount = (float) str_replace(',', '', $amountStr);
        if ($amount <= 0) {
            return null;
        }

        $perChain = self::fetchPerChain($ctx, $user, $asset);
        $selected = $perChain[$chain] ?? null;

        if ($selected === null) {
            $whatsapp->sendMessage(
                $ctx->from,
                '❌ Could not read your ' . WalletChoice::label($chain) . " balance. Try again, or type *balance*."
            );

            return StepResult::complete(['action' => 'send_balance_fetch_failed', 'chain' => $chain]);
        }

        $avail = (float) str_replace(',', '', $selected);
        if ($avail + 1e-9 >= $amount) {
            return null;
        }

        $lines = [
            '❌ Not enough *' . $asset . '* on *' . WalletChoice::label($chain) . '*.',
            'You have: *' . self::displayAmount($selected) . ' ' . $asset . '*',
            'Needed: *' . self::displayAmount($amountStr) . ' ' . $asset . '*',
            '',
            '*Your balances*',
        ];
        foreach ([WalletChoice::APTOS, WalletChoice::STELLAR, WalletChoice::ARC] as $net) {
            if (!array_key_exists($net, $perChain)) {
                continue;
            }
            $bal = $perChain[$net];
            $label = WalletChoice::label($net);
            if ($bal === null) {
                $lines[] = "• {$label}: _unavailable_";
            } else {
                $lines[] = '• ' . $label . ': *' . self::displayAmount($bal) . ' ' . $asset . '*';
            }
        }

        $altButtons = [];
        if ($canSwitchChain && $switchRecipient !== '') {
            foreach (self::affordableAlternatives($perChain, $amount, $asset, $chain, $recipientUser) as $alt) {
                $altButtons['wallet_' . $alt] = WalletChoice::label($alt);
            }
        }

        $body = implode("\n", $lines);
        if ($altButtons !== []) {
            $body .= "\n\nYou have enough on another network. Send from there?";
            $whatsapp->sendButtonMessage($ctx->from, $body, $altButtons);

            return StepResult::transition('send', 'wallet', [
                'amount' => $amountStr,
                'currency' => $asset,
                'recipient' => $switchRecipient,
            ], [
                'action' => 'send_insufficient_balance',
                'chain' => $chain,
                'alternatives' => array_keys($altButtons),
            ]);
        }

        if ($canSwitchChain) {
            $body .= "\n\nNone of your other networks have enough for this send. Type *balance* anytime.";
        } else {
            $body .= "\n\nThis recipient is locked to *" . WalletChoice::label($chain)
                . '*. Move funds there first, or type *balance*.';
        }
        $whatsapp->sendMessage($ctx->from, $body);

        return StepResult::complete([
            'action' => 'send_insufficient_balance',
            'chain' => $chain,
        ]);
    }

    /**
     * Append per-network balances to an Arc fee-failure message.
     *
     * @param array<string, mixed> $user
     */
    public static function notifyArcInsufficient(
        StepContext $ctx,
        WhatsAppService $whatsapp,
        array $user,
        string $amountStr,
        string $feeError,
        bool $canSwitchChain,
        string $switchRecipient = '',
        ?array $recipientUser = null,
    ): StepResult {
        $perChain = self::fetchPerChain($ctx, $user, 'USDC');
        $lines = [
            '⚠️ ' . $feeError,
            '',
            '*Your balances*',
        ];
        foreach ([WalletChoice::APTOS, WalletChoice::STELLAR, WalletChoice::ARC] as $net) {
            if (!array_key_exists($net, $perChain)) {
                continue;
            }
            $bal = $perChain[$net];
            $label = WalletChoice::label($net);
            if ($bal === null) {
                $lines[] = "• {$label}: _unavailable_";
            } else {
                $lines[] = '• ' . $label . ': *' . self::displayAmount($bal) . ' USDC*';
            }
        }

        $amount = (float) str_replace(',', '', $amountStr);
        $altButtons = [];
        if ($canSwitchChain && $switchRecipient !== '') {
            foreach (self::affordableAlternatives($perChain, $amount, 'USDC', WalletChoice::ARC, $recipientUser) as $alt) {
                $altButtons['wallet_' . $alt] = WalletChoice::label($alt);
            }
        }

        $body = implode("\n", $lines);
        if ($altButtons !== []) {
            $body .= "\n\nYou have enough on another network. Send from there?";
            $whatsapp->sendButtonMessage($ctx->from, $body, $altButtons);

            return StepResult::transition('send', 'wallet', [
                'amount' => $amountStr,
                'currency' => 'USDC',
                'recipient' => $switchRecipient,
            ], ['action' => 'send_arc_insufficient_for_fee', 'alternatives' => array_keys($altButtons)]);
        }

        $whatsapp->sendMessage($ctx->from, $body);

        return StepResult::complete(['action' => 'send_arc_insufficient_for_fee']);
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, ?string> chain => balance string or null if fetch failed; omitted if no wallet
     */
    public static function fetchPerChain(StepContext $ctx, array $user, string $asset): array
    {
        $asset = strtoupper($asset) === 'USDT0' ? 'USDT' : strtoupper($asset);
        $out = [];

        $aptosAddr = AptosAddress::activeFromUser($user);
        if ($aptosAddr !== null) {
            /** @var AptosBalanceService $svc */
            $svc = $ctx->services->get('aptos_balance');
            $row = $svc->fetch($aptosAddr);
            $out[WalletChoice::APTOS] = $row === null ? null : (string) ($row[$asset] ?? '0');
        }

        $stellarAddr = StellarAddress::activeFromUser($user);
        if ($stellarAddr !== null) {
            /** @var StellarBalanceService $svc */
            $svc = $ctx->services->get('stellar_balance');
            $row = $svc->fetch($stellarAddr);
            if ($row === null) {
                $out[WalletChoice::STELLAR] = null;
            } else {
                $key = $asset === 'USDT' ? 'USDT' : 'USDC';
                $out[WalletChoice::STELLAR] = (string) ($row[$key] ?? '0');
            }
        }

        $arcAddr = ArcAddress::activeFromUser($user);
        if ($arcAddr !== null) {
            if ($asset !== 'USDC') {
                $out[WalletChoice::ARC] = '0';
            } else {
                /** @var ArcBalanceService $svc */
                $svc = $ctx->services->get('arc_balance');
                $row = $svc->fetch($arcAddr);
                $out[WalletChoice::ARC] = $row === null ? null : (string) ($row['USDC'] ?? '0');
            }
        }

        return $out;
    }

    /**
     * @param array<string, ?string> $perChain
     * @param array<string, mixed>|null $recipientUser
     * @return list<string>
     */
    private static function affordableAlternatives(
        array $perChain,
        float $amount,
        string $asset,
        string $selectedChain,
        ?array $recipientUser
    ): array {
        $alts = [];
        foreach ([WalletChoice::APTOS, WalletChoice::STELLAR, WalletChoice::ARC] as $net) {
            if ($net === $selectedChain) {
                continue;
            }
            if ($net === WalletChoice::ARC && $asset !== 'USDC') {
                continue;
            }
            if (!array_key_exists($net, $perChain) || $perChain[$net] === null) {
                continue;
            }
            $avail = (float) str_replace(',', '', (string) $perChain[$net]);
            if ($avail + 1e-9 < $amount) {
                continue;
            }
            if ($recipientUser !== null && !self::recipientHasChain($recipientUser, $net)) {
                continue;
            }
            $alts[] = $net;
        }

        return $alts;
    }

    /**
     * @param array<string, mixed> $recipientUser
     */
    private static function recipientHasChain(array $recipientUser, string $chain): bool
    {
        return match ($chain) {
            WalletChoice::STELLAR => StellarAddress::activeFromUser($recipientUser) !== null,
            WalletChoice::ARC => ArcAddress::activeFromUser($recipientUser) !== null,
            default => AptosAddress::activeFromUser($recipientUser) !== null,
        };
    }

    private static function displayAmount(string $raw): string
    {
        $raw = trim(str_replace(',', '', $raw));
        if ($raw === '' || !is_numeric($raw)) {
            return '0';
        }
        if (!str_contains($raw, '.')) {
            return $raw;
        }
        $trimmed = rtrim(rtrim($raw, '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }
}
