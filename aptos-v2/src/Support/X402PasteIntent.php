<?php

declare(strict_types=1);

namespace AptosV2\Support;

/**
 * Owner WhatsApp paste of an x402 URL.
 *
 * Matches a bare https link, or a short command plus that link.
 * Manual pastes always require passkey approval.
 */
final class X402PasteIntent
{
    /**
     * @return array{url: string, agent: string|null}|null
     */
    public static function parse(string $message): ?array
    {
        $text = trim($message);
        if ($text === '') {
            return null;
        }

        if (preg_match('#https://[^\s<>"\']+#i', $text, $m) !== 1) {
            return null;
        }

        $url = rtrim($m[0], '.,);]>\'"');
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $withoutUrl = trim(str_replace($m[0], ' ', $text));
        $withoutUrl = trim(preg_replace('/\s+/', ' ', $withoutUrl) ?? $withoutUrl);
        $lower = strtolower($withoutUrl);

        if ($lower === '' || in_array($lower, ['pay', 'unlock', 'x402', 'agent', 'agent pay', 'agent unlock', 'pay x402'], true)) {
            return ['url' => $url, 'agent' => null];
        }

        if (preg_match('/^(?:agent|pay with|unlock with)\s+(.+)$/i', $withoutUrl, $named) === 1) {
            $agent = trim($named[1]);
            $agent = trim(preg_replace('/\b(pay|unlock|x402)\b/i', '', $agent) ?? $agent);
            if ($agent === '' || in_array(strtolower($agent), ['pay', 'unlock', 'x402'], true)) {
                return ['url' => $url, 'agent' => null];
            }

            return ['url' => $url, 'agent' => $agent];
        }

        if (preg_match('/^(?:pay|unlock|x402)\s+(.+)$/i', $withoutUrl, $named) === 1) {
            $agent = trim($named[1]);
            if ($agent !== '') {
                return ['url' => $url, 'agent' => $agent];
            }
        }

        return null;
    }

    public static function matches(string $message): bool
    {
        return self::parse($message) !== null;
    }
}
