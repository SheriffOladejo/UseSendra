<?php

declare(strict_types=1);

namespace AptosV2\Support;

/**
 * Optional Stellar tx memo for outbound sends (exchanges / memo accounts).
 */
final class StellarMemo
{
    public const MAX_TEXT_BYTES = 28;

    /**
     * Normalize user input into memo_id or memo_text.
     *
     * @return array{type: 'id'|'text', value: string}|null
     */
    public static function normalize(?string $raw): ?array
    {
        $raw = trim((string) $raw);
        if ($raw === '' || strcasecmp($raw, 'skip') === 0 || strcasecmp($raw, 'none') === 0 || $raw === '-') {
            return null;
        }

        // Explicit type prefixes.
        if (preg_match('/^(?:id|memo_id)\s*[:=]?\s*(\d{1,20})$/i', $raw, $m) === 1) {
            return ['type' => 'id', 'value' => $m[1]];
        }
        if (preg_match('/^(?:text|memo_text)\s*[:=]?\s*(.+)$/i', $raw, $m) === 1) {
            $text = trim($m[1]);

            return self::textOrNull($text);
        }

        // Bare digits → memo_id when they fit uint64.
        if (preg_match('/^\d{1,20}$/', $raw) === 1) {
            if (strlen($raw) > 20 || !self::fitsUint64($raw)) {
                return null;
            }

            return ['type' => 'id', 'value' => $raw];
        }

        return self::textOrNull($raw);
    }

    public static function isSkipMessage(string $messageLower): bool
    {
        $m = trim($messageLower);

        return in_array($m, ['skip', 'none', 'no', 'no memo', '-', 'send_memo_skip'], true);
    }

    /**
     * @param array{type: 'id'|'text', value: string}|null $memo
     */
    public static function display(?array $memo): string
    {
        if ($memo === null) {
            return '';
        }

        return $memo['type'] === 'id'
            ? ('id:' . $memo['value'])
            : $memo['value'];
    }

    /**
     * @return array{type: 'id'|'text', value: string}|null
     */
    private static function textOrNull(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        if (strlen($text) > self::MAX_TEXT_BYTES) {
            // Stellar memo_text max is 28 bytes.
            $text = substr($text, 0, self::MAX_TEXT_BYTES);
        }

        return ['type' => 'text', 'value' => $text];
    }

    private static function fitsUint64(string $digits): bool
    {
        // uint64 max = 18446744073709551615
        if (strlen($digits) < 20) {
            return true;
        }

        return strcmp($digits, '18446744073709551615') <= 0;
    }
}
