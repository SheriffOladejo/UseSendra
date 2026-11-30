<?php

declare(strict_types=1);

namespace AptosV2\Steps\Sell;

use AptosV2\Support\WalletChoice;

/**
 * Parses crypto-first sell one-liners and amount-step replies.
 */
final class CryptoIntentParser
{
    /**
     * @return array{amount: string, asset: string, chain?: string}|null
     */
    public static function parseOneLiner(string $message): ?array
    {
        $trimmed = trim($message);
        $chain = null;
        $extracted = WalletChoice::extractTrailingNetwork($trimmed);
        if ($extracted !== null) {
            $chain = $extracted['chain'];
            $trimmed = $extracted['without_network'];
        }

        if (!preg_match('/^sell\s+(\d+(?:\.\d+)?)\s*(usdt0|usdc|usdt)\b/i', $trimmed, $m)) {
            return null;
        }

        $out = [
            'amount' => (string) $m[1],
            'asset' => \AptosV2\Support\StellarStable::display((string) $m[2]),
        ];
        if ($chain !== null) {
            $out['chain'] = $chain;
        }

        return $out;
    }

    /**
     * @return array{amount: string, asset: string, chain?: string}|null
     */
    public static function parseAmountLine(string $message): ?array
    {
        $trimmed = trim($message);
        $chain = null;
        $extracted = WalletChoice::extractTrailingNetwork($trimmed);
        if ($extracted !== null) {
            $chain = $extracted['chain'];
            $trimmed = $extracted['without_network'];
        }

        if (!preg_match('/^(\d+(?:\.\d+)?)\s*(usdt0|usdc|usdt)\s*$/i', $trimmed, $m)) {
            return null;
        }

        $out = [
            'amount' => (string) $m[1],
            'asset' => \AptosV2\Support\StellarStable::display((string) $m[2]),
        ];
        if ($chain !== null) {
            $out['chain'] = $chain;
        }

        return $out;
    }
}
