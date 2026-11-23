<?php

declare(strict_types=1);

namespace AptosV2\Support;

/**
 * Arc network fee estimates for WhatsApp confirm prompts.
 */
final class ArcGasFee
{
    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    public static function estimateForUser(array $user, ?string $recipient = null, ?string $amount = null): ?array
    {
        $preferPasskey = ArcPasskeyUrls::shouldUsePasskeyForArc($user);
        $sender = $preferPasskey
            ? (ArcAddress::passkeyFromUser($user) ?? ArcAddress::fromUser($user))
            : (ArcAddress::fromUser($user) ?? ArcAddress::passkeyFromUser($user));
        if ($sender === null) {
            return null;
        }

        $mode = ($preferPasskey && ArcAddress::passkeyFromUser($user) !== null)
            ? 'passkey'
            : 'custodial';

        $client = new ArcServiceClient();
        $resp = $client->estimateFee([
            'arc_address' => $sender,
            'recipient' => $recipient,
            'amount' => $amount ?? '0',
            'mode' => $mode,
        ]);
        if (empty($resp['success'])) {
            return null;
        }

        return $resp;
    }

    /**
     * One or two WhatsApp lines, or empty string if estimate unavailable.
     *
     * @param array<string, mixed>|null $estimate
     */
    public static function whatsappLine(?array $estimate): string
    {
        if ($estimate === null || empty($estimate['success'])) {
            return '';
        }
        $fromWallet = trim((string) ($estimate['estimated_usdc'] ?? ''));
        $gross = trim((string) ($estimate['gross_estimated_usdc'] ?? ''));
        if ($fromWallet === '' || $fromWallet === '0') {
            $fromWallet = trim((string) ($estimate['prefund_usdc'] ?? ''));
        }
        if (($fromWallet === '' || $fromWallet === '0') && $gross !== '' && $gross !== '0') {
            $line = "Network fee (est.): *~{$gross} USDC* _(covered by prepaid gas)_";
        } elseif ($fromWallet === '' || $fromWallet === '0') {
            $line = 'Network fee (est.): *~0 USDC* _(covered by prepaid gas)_';
        } else {
            $line = "Network fee (est.): *~{$fromWallet} USDC*";
        }
        if (!empty($estimate['first_send'])) {
            $line .= "\n_(first send includes wallet setup)_";
        }

        return $line;
    }

    /**
     * Prefund ceiling in USDC (6-decimal float string) for balance checks.
     *
     * @param array<string, mixed>|null $estimate
     */
    public static function prefundUsdc(?array $estimate): ?string
    {
        if ($estimate === null) {
            return null;
        }
        $v = trim((string) ($estimate['prefund_usdc'] ?? ''));

        return $v !== '' ? $v : null;
    }

    /**
     * Block sends when amount + estimated gas prefund exceeds wallet USDC.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed>|null $estimate Optional precomputed estimate
     * @return array{
     *   ok: bool,
     *   error?: string,
     *   balance?: string,
     *   amount?: string,
     *   fee?: string,
     *   need?: string,
     *   estimate?: array<string, mixed>|null
     * }
     */
    public static function assertCanSend(
        array $user,
        string $amount,
        ?string $recipient = null,
        ?array $estimate = null
    ): array {
        $amount = trim($amount);
        if ($amount === '' || !is_numeric($amount) || (float) $amount <= 0) {
            return ['ok' => false, 'error' => 'Invalid send amount.', 'estimate' => $estimate];
        }

        $preferPasskey = ArcPasskeyUrls::shouldUsePasskeyForArc($user);
        $sender = $preferPasskey
            ? (ArcAddress::passkeyFromUser($user) ?? ArcAddress::fromUser($user))
            : (ArcAddress::fromUser($user) ?? ArcAddress::passkeyFromUser($user));
        if ($sender === null) {
            return ['ok' => false, 'error' => 'No Arc wallet on file.', 'estimate' => $estimate];
        }

        if ($estimate === null) {
            $estimate = self::estimateForUser($user, $recipient, $amount);
        }

        $feeStr = self::prefundUsdc($estimate);
        if ($feeStr === null || $feeStr === '') {
            // Conservative floor if estimate unavailable.
            $feeStr = !empty($estimate['wallet_deployed']) ? '0.03' : '0.12';
        }

        $client = new ArcServiceClient();
        $balResp = $client->balance($sender);
        if (empty($balResp['success'])) {
            return [
                'ok' => false,
                'error' => 'Could not check your Arc USDC balance. Try again in a moment.',
                'estimate' => $estimate,
            ];
        }
        $balanceStr = trim((string) ($balResp['balances']['USDC'] ?? '0'));

        $amountMicro = self::toMicroUsdc($amount);
        $feeMicro = self::toMicroUsdc($feeStr);
        $balanceMicro = self::toMicroUsdc($balanceStr);
        if ($amountMicro === null || $feeMicro === null || $balanceMicro === null) {
            return ['ok' => false, 'error' => 'Could not validate Arc balance.', 'estimate' => $estimate];
        }

        $needMicro = $amountMicro + $feeMicro;
        if ($balanceMicro >= $needMicro) {
            return [
                'ok' => true,
                'balance' => self::formatMicro($balanceMicro),
                'amount' => self::formatMicro($amountMicro),
                'fee' => self::formatMicro($feeMicro),
                'need' => self::formatMicro($needMicro),
                'estimate' => $estimate,
            ];
        }

        $balDisp = self::formatMicro($balanceMicro);
        $amtDisp = self::formatMicro($amountMicro);
        $feeDisp = self::formatMicro($feeMicro);
        $needDisp = self::formatMicro($needMicro);

        return [
            'ok' => false,
            'error' => "Not enough Arc USDC for this send plus network fee.\n"
                . "Have: *{$balDisp} USDC*\n"
                . "Need: *{$needDisp} USDC* (send {$amtDisp} + fee ~{$feeDisp})\n\n"
                . 'Send a smaller amount, or buy more USDC on Arc first.',
            'balance' => $balDisp,
            'amount' => $amtDisp,
            'fee' => $feeDisp,
            'need' => $needDisp,
            'estimate' => $estimate,
        ];
    }

    private static function toMicroUsdc(string $value): ?int
    {
        $value = trim($value);
        if ($value === '' || !is_numeric($value)) {
            return null;
        }
        if (function_exists('bcmul')) {
            $scaled = bcmul($value, '1000000', 0);

            return is_numeric($scaled) ? (int) $scaled : null;
        }
        return (int) round((float) $value * 1_000_000);
    }

    private static function formatMicro(int $micro): string
    {
        if (function_exists('bcdiv')) {
            $s = bcdiv((string) $micro, '1000000', 6);

            return rtrim(rtrim($s, '0'), '.') ?: '0';
        }
        $s = number_format($micro / 1_000_000, 6, '.', '');

        return rtrim(rtrim($s, '0'), '.') ?: '0';
    }
}
