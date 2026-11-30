<?php

declare(strict_types=1);

namespace AptosV2\Services;

use App\Services\SendraBoundlessPayRampService;
use App\Services\SendraCentiivRampService;
use App\Services\WhatsAppService;
use AptosV2\Core\StepContext;
use AptosV2\Support\AptosBalanceService;
use AptosV2\Support\StellarWalletService;

/**
 * Fixed-fiat send-cash-out sizing orchestration for v2 steps (balance + WhatsApp + ctx patch).
 * Supports NGN, XOF (CFA MoMo), and KES (M-Pesa).
 *
 * When wallet_chain is not already chosen, tries each native wallet (Stellar first, then Aptos)
 * and uses the first single wallet that can fund the payout.
 */
final class NairaSizingService
{
    public function __construct(
        private WhatsAppService $whatsapp,
        private AptosBalanceService $balances,
    ) {
    }

    /**
     * Size crypto debit for a target NGN payout.
     *
     * @return array<string, mixed>|null Context patch on success; null on error (user notified).
     *         Returns {@see NairaSizingResult::LEGACY_REQUIRED} as string when caller should use legacy.
     */
    public function solve(StepContext $ctx, string $asset, float $targetNgn): array|string|null
    {
        $from = $ctx->from;
        $asset = \AptosV2\Support\StellarStable::display($asset);
        $fiat = strtoupper((string) $ctx->stateValue('fiat', 'NGN'));
        if ($fiat === '') {
            $fiat = 'NGN';
        }
        $displayTarget = $targetNgn;
        $sym = SendraCentiivRampService::currencySymbol($fiat);
        $this->whatsapp->sendMessage(
            $from,
            '⏳ Getting a rate for *≈ ' . $sym . number_format($displayTarget, 0, '.', ',') . "*…"
        );

        $rail = strtolower((string) ($ctx->stateValue('payout_rail', '')));

        $bpMeta = null;
        $koraMeta = null;
        $sizingTarget = $targetNgn;
        $sizingFiat = 'NGN';

        // BoundlessPay XOF: target_receive_ngn holds destination XOF; size NGN via BP quote first.
        if (($fiat === 'XOF' || $rail === 'boundlesspay' || $rail === 'boundless')
            && $rail !== 'kora' && $rail !== 'korapay'
            && SendraBoundlessPayRampService::isXofRail()
        ) {
            $country = strtoupper((string) ($ctx->stateValue('xof_country', $ctx->stateValue('dest_country', ''))));
            if ($country === '') {
                $acct = preg_replace('/\D/', '', (string) ($ctx->stateValue('preset_account', $ctx->stateValue('account_number', '')))) ?? '';
                $country = (string) (\AptosV2\Support\XofCorridorCatalog::countryCodeFromPhone($acct) ?? 'BJ');
            }
            $sized = SendraBoundlessPayRampService::estimateNgnForXofPayout($country, $targetNgn, 'MobileMoney:XOF');
            if (empty($sized['success'])) {
                $err = (string) ($sized['error'] ?? 'BoundlessPay rate failed');
                $this->whatsapp->sendMessage($from, "❌ Could not price this XOF MoMo payout right now.\n\n{$err}\n\nTry again shortly.");

                return null;
            }
            $ngnOnBp = (float) ($sized['ngn_amount'] ?? 0);
            $payStack = SendraBoundlessPayRampService::buildCentiivVaUserPayQuote($ngnOnBp);
            if (empty($payStack['success'])) {
                $err = (string) ($payStack['error'] ?? 'Could not size Naira funding');
                $this->whatsapp->sendMessage($from, "❌ Could not price this XOF MoMo payout right now.\n\n{$err}\n\nTry again shortly.");

                return null;
            }
            // Crypto must cover full stack (BP cushion + deposit + Centiiv + Sendra).
            $sizingTarget = (float) ($payStack['user_pay_ngn'] ?? $payStack['transfer_to_boundlesspay_ngn'] ?? $ngnOnBp);
            $bpMeta = array_merge($sized, $payStack);
            $bpMeta['ngn_amount'] = $ngnOnBp;
            if ($sizingTarget < 100) {
                $this->whatsapp->sendMessage($from, '❌ Amount too small after conversion. Try a larger payout.');

                return null;
            }
        }

        // Kora MoMo/bank: target_receive_ngn holds destination fiat; gross up payout+funding fees into NGN.
        if ($rail === 'kora' || $rail === 'korapay') {
            $destCcy = strtoupper((string) ($ctx->stateValue('kora_dest_currency', $fiat)));
            if ($destCcy === '' || $destCcy === 'NGN') {
                $destCcy = $fiat !== '' ? $fiat : 'GHS';
            }
            $payoutType = strtolower(trim((string) $ctx->stateValue('kora_payout_type', 'mobile_money')));
            if ($payoutType !== 'bank_account' && $payoutType !== 'bank') {
                $payoutType = 'mobile_money';
            } else {
                $payoutType = 'bank_account';
            }
            $sized = \App\Services\SendraKoraRampService::buildUserPayQuote($destCcy, $targetNgn, $payoutType);
            if (empty($sized['success'])) {
                $err = (string) ($sized['error'] ?? 'Kora rate failed');
                $this->whatsapp->sendMessage($from, "❌ Could not price this MoMo payout right now.\n\n{$err}\n\nTry again shortly.");

                return null;
            }
            // Crypto must cover full pay stack (deposit + Centiiv + Sendra) so Kora lands dest_gross.
            $sizingTarget = (float) ($sized['user_pay_ngn'] ?? $sized['transfer_to_kora_ngn'] ?? $sized['ngn_on_kora'] ?? 0);
            $koraMeta = $sized;
            $koraMeta['dest_currency'] = $destCcy;
            $koraMeta['ngn_amount'] = (float) ($sized['ngn_on_kora'] ?? 0);
            $koraMeta['dest_amount'] = (float) ($sized['target_dest'] ?? $targetNgn);
            if ($sizingTarget < 100) {
                $this->whatsapp->sendMessage($from, '❌ Amount too small after conversion. Try a larger payout.');

                return null;
            }
        }

        $agg = new SendraCentiivRampService();
        $explicitChain = isset($ctx->state['wallet_chain'])
            ? strtolower(trim((string) $ctx->state['wallet_chain']))
            : '';

        if ($explicitChain === 'stellar' || $explicitChain === 'aptos' || $explicitChain === 'arc') {
            $attempt = $this->attemptChain($ctx, $asset, $sizingTarget, $explicitChain, $agg, $sizingFiat);
            if ($attempt['ok']) {
                return $this->buildSuccessPatch($ctx, $asset, $displayTarget, $fiat, $sym, $attempt, $bpMeta, $koraMeta);
            }

            $this->whatsapp->sendMessage(
                $from,
                $attempt['result']->userMessage ?? '❌ Could not get a rate right now. Try again.'
            );

            return null;
        }

        // Auto-pick: Stellar first, then Aptos. Prefer the first wallet that can fund alone.
        $attempts = [];
        $order = strtoupper($asset) === 'USDC' ? ['stellar', 'arc', 'aptos'] : ['stellar', 'aptos'];
        foreach ($order as $chain) {
            $attempt = $this->attemptChain($ctx, $asset, $sizingTarget, $chain, $agg, $sizingFiat);
            $attempts[$chain] = $attempt;
            if ($attempt['ok']) {
                return $this->buildSuccessPatch($ctx, $asset, $displayTarget, $fiat, $sym, $attempt, $bpMeta, $koraMeta);
            }
        }

        $this->whatsapp->sendMessage($from, $this->autoPickFailureMessage($asset, $displayTarget, $fiat, $sym, $attempts));

        return null;
    }

    /**
     * @return array{
     *   ok: bool,
     *   chain: string,
     *   avail: float,
     *   result: NairaSizingResult,
     *   skip?: bool
     * }
     */
    private function attemptChain(
        StepContext $ctx,
        string $asset,
        float $targetNgn,
        string $chain,
        SendraCentiivRampService $agg,
        string $fiat
    ): array {
        $from = $ctx->from;
        $user = $ctx->user;

        if ($chain === 'stellar') {
            if (!StellarWalletService::hasAddress($user)) {
                return [
                    'ok' => false,
                    'chain' => 'stellar',
                    'avail' => 0.0,
                    'skip' => true,
                    'result' => NairaSizingResult::fail(
                        'no_stellar_wallet',
                        '❌ No Stellar wallet on file. Type *create stellar* first.'
                    ),
                ];
            }
            $stellarAddr = (string) (\AptosV2\Support\StellarAddress::activeFromUser($user) ?? '');
            /** @var \AptosV2\Support\StellarBalanceService $stellarBal */
            $stellarBal = $ctx->services->get('stellar_balance');
            $balanceMap = $stellarBal->fetch($stellarAddr);
            if ($balanceMap === null) {
                return [
                    'ok' => false,
                    'chain' => 'stellar',
                    'avail' => 0.0,
                    'skip' => true,
                    'result' => NairaSizingResult::fail(
                        'balance_read_failed',
                        '❌ Could not read your Stellar balance. Try again.'
                    ),
                ];
            }
            $avail = (float) str_replace(',', '', $balanceMap[$asset] ?? '0');
            $result = NairaSizing::solveStellarDirect($asset, $avail, $targetNgn, $agg, NairaSizing::toleranceNgn(), $fiat);

            return [
                'ok' => $result->success && !$result->needsLegacyFallback(),
                'chain' => 'stellar',
                'avail' => $avail,
                'result' => $result,
            ];
        }

        if ($chain === 'arc') {
            if (strtoupper($asset) !== 'USDC' || !\AptosV2\Support\ArcWalletService::hasAddress($user)) {
                return [
                    'ok' => false,
                    'chain' => 'arc',
                    'avail' => 0.0,
                    'skip' => true,
                    'result' => NairaSizingResult::fail(
                        'no_arc_wallet',
                        '❌ No Arc USDC wallet on file. Type *create arc* first.'
                    ),
                ];
            }
            $arcAddr = (string) (\AptosV2\Support\ArcAddress::activeFromUser($user) ?? '');
            /** @var \AptosV2\Support\ArcBalanceService $arcBal */
            $arcBal = $ctx->services->get('arc_balance');
            $balanceMap = $arcBal->fetch($arcAddr);
            if ($balanceMap === null) {
                return [
                    'ok' => false,
                    'chain' => 'arc',
                    'avail' => 0.0,
                    'skip' => true,
                    'result' => NairaSizingResult::fail(
                        'balance_read_failed',
                        '❌ Could not read your Arc balance. Try again.'
                    ),
                ];
            }
            $avail = (float) str_replace(',', '', $balanceMap['USDC'] ?? '0');
            $result = NairaSizing::solveStellarDirect($asset, $avail, $targetNgn, $agg, NairaSizing::toleranceNgn(), $fiat, 'ARC', 'Arc');

            return [
                'ok' => $result->success && !$result->needsLegacyFallback(),
                'chain' => 'arc',
                'avail' => $avail,
                'result' => $result,
            ];
        }

        $aptosAddress = (string) (\AptosV2\Support\AptosAddress::activeFromUser($user) ?? '');
        if ($aptosAddress === '') {
            return [
                'ok' => false,
                'chain' => 'aptos',
                'avail' => 0.0,
                'skip' => true,
                'result' => NairaSizingResult::fail(
                    'no_wallet',
                    '❌ Could not read your wallet. Try again.'
                ),
            ];
        }

        $balanceMap = $this->balances->fetch($aptosAddress);
        if ($balanceMap === null) {
            return [
                'ok' => false,
                'chain' => 'aptos',
                'avail' => 0.0,
                'skip' => true,
                'result' => NairaSizingResult::fail(
                    'balance_read_failed',
                    '❌ Could not read your balance. Try again.'
                ),
            ];
        }

        $avail = (float) str_replace(',', '', $balanceMap[$asset] ?? '0');
        $result = NairaSizing::solve(
            $asset,
            $avail,
            $targetNgn,
            $aptosAddress,
            $agg,
            $from,
            $fiat
        );

        return [
            'ok' => $result->success && !$result->needsLegacyFallback(),
            'chain' => 'aptos',
            'avail' => $avail,
            'result' => $result,
        ];
    }

    /**
     * @param array{ok: bool, chain: string, avail: float, result: NairaSizingResult} $attempt
     * @param array<string, mixed>|null $bpMeta BoundlessPay reverse-quote metadata when fiat=XOF
     * @return array<string, mixed>|null
     */
    private function buildSuccessPatch(
        StepContext $ctx,
        string $asset,
        float $targetNgn,
        string $fiat,
        string $sym,
        array $attempt,
        ?array $bpMeta = null,
        ?array $koraMeta = null
    ): ?array {
        $from = $ctx->from;
        $chain = $attempt['chain'];
        $avail = $attempt['avail'];
        $solved = $attempt['result']->data;

        if ($avail + 1e-9 < (float) $solved['crypto_amount']) {
            $this->whatsapp->sendMessage($from, '❌ Balance changed. Try again.');

            return null;
        }

        $solved = NairaSizing::applyIntermediarySendNairaDisplay($targetNgn, $solved, $fiat);
        if (
            $fiat === 'NGN'
            && SendraCentiivRampService::isIntermediaryNgnPayoutEnabled()
            && $targetNgn > 0
        ) {
            $poolQuoted = (float) ($solved['receive_ngn_pool'] ?? 0);
            $poolFloor = NairaSizing::poolSizingTarget($targetNgn);
            if ($poolQuoted > 0 && $poolQuoted + 1e-9 < $poolFloor) {
                $this->whatsapp->sendMessage(
                    $from,
                    '❌ Could not guarantee *' . $sym . number_format($targetNgn, 0, '.', ',') . "* to your account at the current rate.\nTry again or a slightly different amount."
                );

                return null;
            }
        }

        // For BoundlessPay XOF, show the target CFA amount (not the Centiiv NGN leg).
        if ($fiat === 'XOF' && is_array($bpMeta) && !empty($bpMeta['success'])) {
            $xofOut = (float) ($bpMeta['xof_amount'] ?? $targetNgn);
            $solved['receive_ngn_display'] = number_format($xofOut, 0, '.', ',');
            $solved['sendra_quoted_receive_ngn'] = $xofOut;
        }

        // Kora MoMo: show destination fiat; request exact NGN for intermediary → Kora convert.
        if (is_array($koraMeta) && !empty($koraMeta['success'])) {
            $destOut = (float) ($koraMeta['dest_amount'] ?? $targetNgn);
            $ngnNeed = (float) ($koraMeta['ngn_amount'] ?? 0);
            $solved['receive_ngn_display'] = number_format($destOut, 0, '.', ',');
            $solved['sendra_quoted_receive_ngn'] = $destOut;
            if ($ngnNeed > 0) {
                $solved['receive_ngn_pool'] = $ngnNeed;
            }
        }

        $patch = [
            'flow' => 'sell',
            'step' => 'await_send_naira_asset',
            'fiat' => $fiat,
            'target_receive_ngn' => $targetNgn,
            'preset_account' => (string) $ctx->stateValue('preset_account', ''),
            'preset_bank_guess' => (string) $ctx->stateValue('preset_bank_guess', ''),
            'bank_code' => (string) $ctx->stateValue('bank_code', ''),
            'bank_name' => (string) $ctx->stateValue('bank_name', ''),
            'account_name' => (string) $ctx->stateValue('account_name', ''),
            'xof_country' => (string) $ctx->stateValue('xof_country', $ctx->stateValue('dest_country', '')),
            'dest_country' => (string) $ctx->stateValue('dest_country', $ctx->stateValue('xof_country', '')),
            'payout_rail' => (string) $ctx->stateValue('payout_rail', ''),
            'funding_rail' => (string) $ctx->stateValue('funding_rail', ''),
            'kora_operator_slug' => (string) $ctx->stateValue('kora_operator_slug', ''),
            'kora_dest_currency' => (string) ($koraMeta['dest_currency'] ?? $ctx->stateValue('kora_dest_currency', $fiat)),
            'crypto_amount' => $solved['crypto_amount'],
            'asset' => $asset,
            'wallet_chain' => $chain,
            'receive_ngn_display' => $solved['receive_ngn_display'],
            'send_naira_quick' => true,
        ];
        if ($fiat === 'XOF' && SendraBoundlessPayRampService::isXofRail()) {
            $patch['payout_rail'] = 'boundlesspay';
            $patch['funding_rail'] = 'boundlesspay_wallet';
        }
        if (is_array($bpMeta) && !empty($bpMeta['success'])) {
            $ngnNeed = (float) ($bpMeta['ngn_on_boundlesspay'] ?? $bpMeta['ngn_amount'] ?? 0);
            $transferNgn = (float) ($bpMeta['transfer_to_boundlesspay_ngn'] ?? $ngnNeed);
            $patch['payout_rail'] = 'boundlesspay';
            $patch['funding_rail'] = 'boundlesspay_wallet';
            $patch['boundlesspay_quote_id'] = (string) ($bpMeta['quote_id'] ?? '');
            $patch['boundlesspay_ngn_amount'] = $ngnNeed;
            $patch['boundlesspay_transfer_ngn'] = $transferNgn;
            $patch['boundlesspay_fee_ngn'] = (float) ($bpMeta['fee'] ?? 0);
            $patch['boundlesspay_rate'] = (float) ($bpMeta['rate'] ?? 0);
            $patch['boundlesspay_xof_amount'] = (float) ($bpMeta['xof_amount'] ?? $targetNgn);
            $patch['boundlesspay_deposit_fee_ngn'] = (float) ($bpMeta['deposit_fee_ngn'] ?? 0);
            $patch['boundlesspay_sendra_fee_ngn'] = (float) ($bpMeta['sendra_fee_ngn'] ?? 0);
            $patch['boundlesspay_centiiv_disburse_fee_ngn'] = (float) ($bpMeta['centiiv_disburse_fee_ngn'] ?? 0);
            $patch['boundlesspay_transfer_fee_ngn'] = (float) ($bpMeta['bp_transfer_fee_ngn'] ?? 0);
            $patch['sendra_intermediary_payout'] = '1';
            $patch['sendra_requested_ngn'] = $ngnNeed > 0 ? (string) round($ngnNeed, 2) : null;
            if ($ngnNeed > 0) {
                $solved['receive_ngn_pool'] = $transferNgn > 0 ? $transferNgn : $ngnNeed;
            }
        }
        if (is_array($koraMeta) && !empty($koraMeta['success'])) {
            $patch['payout_rail'] = 'kora';
            $patch['funding_rail'] = 'kora_wallet';
            $patch['kora_ngn_amount'] = (float) ($koraMeta['ngn_on_kora'] ?? $koraMeta['ngn_amount'] ?? 0);
            $patch['kora_transfer_ngn'] = (float) ($koraMeta['transfer_to_kora_ngn'] ?? 0);
            $patch['kora_dest_amount'] = (float) ($koraMeta['target_dest'] ?? $koraMeta['dest_amount'] ?? $targetNgn);
            $patch['kora_dest_gross'] = (float) ($koraMeta['dest_gross'] ?? $patch['kora_dest_amount']);
            $patch['kora_payout_fee_dest'] = (float) ($koraMeta['kora_payout_fee_dest'] ?? 0);
            $patch['kora_deposit_fee_ngn'] = (float) ($koraMeta['deposit_fee_ngn'] ?? 0);
            $patch['kora_sendra_fee_ngn'] = (float) ($koraMeta['sendra_fee_ngn'] ?? 0);
            $patch['kora_centiiv_disburse_fee_ngn'] = (float) ($koraMeta['centiiv_disburse_fee_ngn'] ?? 0);
            $patch['kora_rate'] = (float) ($koraMeta['rate'] ?? 0);
            $patch['kora_rate_reference'] = (string) ($koraMeta['rate_reference'] ?? '');
            $patch['sendra_intermediary_payout'] = '1';
            $patch['sendra_requested_ngn'] = (string) round((float) ($koraMeta['ngn_on_kora'] ?? $koraMeta['ngn_amount'] ?? 0), 2);
            $fee = (float) ($koraMeta['kora_payout_fee_dest'] ?? 0);
            if ($fee > 0) {
                $destCcy = (string) ($koraMeta['dest_currency'] ?? $fiat);
                $symFee = \AptosV2\Support\KoraCorridorCatalog::currencySymbol($destCcy);
                $patch['fee_hint'] = 'Recipient gets '
                    . $symFee . number_format((float) $patch['kora_dest_amount'], 2, '.', ',')
                    . ' exact · ' . $symFee . number_format($fee, 2, '.', ',')
                    . ' payout fee included in your pay-in';
            }
        }
        if (!empty($solved['sendra_quoted_receive_ngn'])) {
            $patch['sendra_quoted_receive_ngn'] = $solved['sendra_quoted_receive_ngn'];
        }
        if (!empty($solved['rate_hint'])) {
            $patch['send_naira_rate_line'] = 'Rate: *' . $solved['rate_hint'] . '*';
            $patch['rate_hint'] = $solved['rate_hint'];
        }
        if (!empty($solved['fee_hint'])) {
            $patch['fee_hint'] = $solved['fee_hint'];
        }
        if (!empty($solved['daya_rate_id'])) {
            $patch['daya_rate_id'] = $solved['daya_rate_id'];
        }
        if (!empty($solved['daya_rate'])) {
            $patch['daya_rate'] = $solved['daya_rate'];
        }
        if (!empty($solved['ramp'])) {
            $patch['ramp'] = $solved['ramp'];
        } else if (\App\Services\SendraAptosRamp::usesDayaForAptos() && $chain !== 'stellar' && $fiat === 'NGN') {
            $patch['ramp'] = 'daya';
        }
        $oneclickDry = $solved['oneclick_dry_quote_data'] ?? $solved['oneclick_quote_data'] ?? null;
        if (is_array($oneclickDry) && $oneclickDry !== []) {
            $patch['oneclick_dry_quote_data'] = $oneclickDry;
            $patch['oneclick_dry_est_usdc'] = $solved['oneclick_est_usdc'] ?? null;
        }
        if (!empty($solved['oneclick_live_quote_data']) && is_array($solved['oneclick_live_quote_data'])) {
            $patch['oneclick_live_quote_data'] = $solved['oneclick_live_quote_data'];
        }

        return $patch;
    }

    /**
     * @param array<string, array{ok: bool, chain: string, avail: float, result: NairaSizingResult, skip?: bool}> $attempts
     */
    private function autoPickFailureMessage(
        string $asset,
        float $targetNgn,
        string $fiat,
        string $sym,
        array $attempts
    ): string {
        $balanceCodes = ['insufficient_balance', 'no_balance'];
        $allBalanceIssues = true;
        $balanceLines = [];

        foreach (['stellar', 'arc', 'aptos'] as $chain) {
            $attempt = $attempts[$chain] ?? null;
            if ($attempt === null || !empty($attempt['skip'])) {
                continue;
            }
            $code = (string) ($attempt['result']->errorCode ?? '');
            if (!in_array($code, $balanceCodes, true)) {
                $allBalanceIssues = false;
            }
            $label = match ($chain) {
                'stellar' => 'Stellar',
                'arc' => 'Arc',
                default => 'Aptos',
            };
            $balanceLines[] = "{$label}: *" . number_format((float) $attempt['avail'], 2) . "* {$asset}";
        }

        if ($allBalanceIssues && $balanceLines !== []) {
            return '❌ Your balance isn’t enough for *≈ ' . $sym . number_format($targetNgn, 0, '.', ',') . "*.\n" .
                implode(' · ', $balanceLines) . '. Try a smaller amount.';
        }

        // Prefer Aptos error (last tried) when both failed for non-balance reasons; else first available.
        foreach (['aptos', 'arc', 'stellar'] as $chain) {
            $attempt = $attempts[$chain] ?? null;
            if ($attempt === null || !empty($attempt['skip'])) {
                continue;
            }
            $msg = $attempt['result']->userMessage ?? null;
            if (is_string($msg) && $msg !== '') {
                return $msg;
            }
        }

        foreach (['stellar', 'aptos'] as $chain) {
            $attempt = $attempts[$chain] ?? null;
            if ($attempt === null) {
                continue;
            }
            $msg = $attempt['result']->userMessage ?? null;
            if (is_string($msg) && $msg !== '') {
                return $msg;
            }
        }

        return '❌ Could not get a rate right now. Try again.';
    }
}
