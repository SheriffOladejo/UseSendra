<?php

declare(strict_types=1);

namespace AptosV2\Steps\Send;

/**
 * Parses `send [amount] [currency] to [recipient]` crypto P2P commands.
 */
final class IntentParser
{
    public static function isHelpOnly(string $messageLower): bool
    {
        return $messageLower === 'send' || $messageLower === '/send';
    }

    /**
     * True for crypto wallet sends — excludes Naira bank cash-out (`send … naira …`).
     */
    public static function isCryptoSendIntent(string $messageLower): bool
    {
        $messageLower = self::stripCopyPasteMarks($messageLower);

        if ($messageLower === 'send' || $messageLower === '/send') {
            return true;
        }

        if (!str_starts_with($messageLower, 'send ')) {
            return false;
        }

        // Fiat / MoMo cash-outs are handled by sell:naira (incl. send 5 usdc to 255…).
        if (preg_match('/\b(naira|ngn|xof|cfa|kes|ghs|tzs|tsh|egp)\b/i', $messageLower)) {
            return false;
        }
        if (\AptosV2\Steps\Sell\FiatIntentParser::parse($messageLower) !== null) {
            return false;
        }

        return true;
    }

    /**
     * @return array{amount: string, currency: string, recipient: string, stellar_memo?: array{type: string, value: string}|null}|null
     */
    public static function parse(string $message): ?array
    {
        $message = self::stripCopyPasteMarks(trim($message));
        if (!preg_match('/^send\s+([\d.]+)\s+([a-zA-Z0-9]+)\s+to\s+(.+)$/i', $message, $matches)) {
            return null;
        }

        $amount = $matches[1];
        $currency = strtoupper($matches[2]);
        if ($currency === 'USDT0') {
            $currency = 'USDT';
        }
        $recipient = trim($matches[3]);
        $stellarMemo = null;
        $hasInlineMemo = false;

        if (preg_match('/^(.*?)\s+(?:with\s+)?memo(?:\s*[:=]|\s+)(.+)$/i', $recipient, $memoMatch) === 1) {
            $recipient = trim($memoMatch[1]);
            $hasInlineMemo = true;
            $stellarMemo = \AptosV2\Support\StellarMemo::normalize($memoMatch[2]);
        }

        if (!is_numeric($amount) || (float) $amount <= 0) {
            return null;
        }

        if (!in_array($currency, ['USDT', 'USDC'], true)) {
            return null;
        }

        $out = [
            'amount' => $amount,
            'currency' => $currency,
            'recipient' => $recipient,
        ];
        if ($hasInlineMemo) {
            $out['stellar_memo'] = $stellarMemo;
            $out['memo_prompted'] = true;
        }

        return $out;
    }

    /** Strip WhatsApp/iOS bidi + zero-width marks that break phone matching. */
    private static function stripCopyPasteMarks(string $message): string
    {
        $clean = preg_replace(
            '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}\x{00A0}]/u',
            '',
            $message
        );

        return is_string($clean) ? trim($clean) : trim($message);
    }
}
