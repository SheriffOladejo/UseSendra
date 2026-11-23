<?php

declare(strict_types=1);

namespace AptosV2\Steps\Sell;

/**
 * Parses fixed-fiat / crypto→MoMo cash-outs for sell:naira entry.
 */
final class NairaIntentParser
{
    /**
     * @return array{
     *   amount_ngn: float,
     *   account: string,
     *   bank_guess: string,
     *   fiat?: string,
     *   funding_asset?: string,
     *   funding_amount?: float,
     *   mode?: string,
     *   payout_rail?: string,
     *   dest_country?: string
     * }|null
     */
    public static function parse(string $message): ?array
    {
        $parsed = FiatIntentParser::parse($message);
        if ($parsed === null) {
            return null;
        }

        $out = [
            'amount_ngn' => $parsed['amount'],
            'account' => $parsed['account'],
            'bank_guess' => $parsed['bank_guess'],
            'fiat' => $parsed['fiat'],
            'mode' => $parsed['mode'] ?? 'fiat_to_momo',
        ];
        if (isset($parsed['funding_asset'])) {
            $out['funding_asset'] = $parsed['funding_asset'];
        }
        if (isset($parsed['funding_amount'])) {
            $out['funding_amount'] = $parsed['funding_amount'];
        }
        if (isset($parsed['payout_rail'])) {
            $out['payout_rail'] = $parsed['payout_rail'];
        }
        if (isset($parsed['dest_country'])) {
            $out['dest_country'] = $parsed['dest_country'];
            $out['xof_country'] = $parsed['dest_country'];
        }
        if (isset($parsed['kora_payout_type'])) {
            $out['kora_payout_type'] = $parsed['kora_payout_type'];
        }

        return $out;
    }
}
