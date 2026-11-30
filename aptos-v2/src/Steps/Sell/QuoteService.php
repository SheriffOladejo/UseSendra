<?php

declare(strict_types=1);

namespace AptosV2\Steps\Sell;

use App\Services\SendraBoundlessPayRampService;
use App\Services\SendraCentiivRampService;
use App\Services\SendraOfframpBridge;
use App\Services\SendraOneClickService;
use App\Services\WhatsAppService;

/**
 * Live Centiiv quote for crypto-first USDC/USDT sells.
 */
final class QuoteService
{
    public function __construct(private WhatsAppService $whatsapp)
    {
    }

    /**
     * @param array<string, mixed> $userRow
     * @param array<string, mixed> $ctx
     */
    public function applyDirectQuote(
        string $from,
        array $userRow,
        array &$ctx,
        SendraCentiivRampService $agg
    ): bool {
        $asset = (string) ($ctx['asset'] ?? '');
        $chain = strtolower((string) ($ctx['wallet_chain'] ?? 'aptos'));
        $fiat = strtoupper((string) ($ctx['fiat'] ?? 'NGN'));

        // XOF via BoundlessPay: Centiiv USDC/USDT→NGN, then BoundlessPay NGN→XOF MoMo.
        if ($fiat === 'XOF' && SendraBoundlessPayRampService::isXofRail()) {
            return $this->applyBoundlessPayXofCompositeQuote($from, $userRow, $ctx, $agg);
        }

        if ($chain === 'arc') {
            return $this->applyArcDirectQuote($from, $ctx, $agg);
        }

        if ($chain === 'stellar') {
            return $this->applyStellarDirectQuote($from, $ctx, $agg);
        }

        if (\App\Services\SendraAptosRamp::usesDayaForAptos()) {
            return $this->applyDayaQuote($from, $ctx);
        }

        if ($asset === 'USDC') {
            return $this->applyDirectUsdcQuote($from, $ctx, $agg);
        }
        if ($asset === 'USDT') {
            return $this->applyDirectUsdtQuote($from, $userRow, $ctx, $agg);
        }

        $this->whatsapp->sendMessage($from, '⚠️ Something went wrong with your order. Type *sell* to start again.');

        return false;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function applyDirectUsdcQuote(string $from, array &$ctx, SendraCentiivRampService $agg): bool
    {
        $amountStr = (string) ($ctx['crypto_amount'] ?? '');
        $amount = (float) $amountStr;

        if ($amount < 0.01) {
            $this->whatsapp->sendMessage($from, '⚠️ Something went wrong with your order. Type *sell* to start again.');

            return false;
        }

        $toFiat = strtoupper((string) ($ctx['fiat'] ?? 'NGN'));
        $quote = $agg->getQuote([
            'fromAsset' => 'USDC',
            'toAsset' => $toFiat,
            'amount' => $amount,
        ]);

        if (!$this->handleQuoteFailure($from, $quote, $agg, $toFiat)) {
            return false;
        }

        $summary = SendraCentiivRampService::summarizeQuoteFiat($quote['data'], $toFiat, $amount);
        $grossFiat = (float) ($summary['receive_fiat'] ?? 0);
        if ($grossFiat <= 0) {
            $this->whatsapp->sendMessage($from, "❌ No rate available right now.\n\nTry again shortly.");

            return false;
        }

        $rate = $amount > 0 ? $grossFiat / $amount : 0.0;
        $sym = SendraCentiivRampService::currencySymbol($toFiat);
        $ctx['is_direct_payout'] = true;
        $ctx['receive_ngn_display'] = $summary['receive_fiat_display'];
        $ctx['sendra_quoted_receive_ngn'] = $grossFiat;
        $ctx['rate_ngn_per_usdc'] = $rate;
        $ctx['rate_display'] = $rate > 0 ? ($sym . number_format($rate, 2, '.', ',') . ' / USDC') : '';

        return true;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function applyDayaQuote(string $from, array &$ctx): bool
    {
        $amountStr = (string) ($ctx['crypto_amount'] ?? '');
        $amount = (float) $amountStr;
        $asset = strtoupper((string) ($ctx['asset'] ?? 'USDC'));
        if ($amount < 0.01) {
            $this->whatsapp->sendMessage($from, '⚠️ Something went wrong with your order. Type *sell* to start again.');

            return false;
        }
        $svc = new \App\Services\SendraDayaAptosService();
        $quoted = $svc->quoteSell($amount, $asset);
        if (empty($quoted['success'])) {
            $this->whatsapp->sendMessage(
                $from,
                (string) ($quoted['user_message'] ?? "❌ No rate available right now.\n\nTry again shortly.")
            );

            return false;
        }
        $recv = (float) ($quoted['receive_ngn'] ?? 0);
        $ctx['is_direct_payout'] = true;
        $ctx['receive_ngn_display'] = (string) ($quoted['receive_ngn_display'] ?? number_format($recv, 0, '.', ','));
        $ctx['sendra_quoted_receive_ngn'] = $recv;
        $ctx['rate_ngn_per_usdc'] = (float) ($quoted['rate'] ?? 0);
        $ctx['rate_display'] = (string) ($quoted['rate_hint'] ?? '');
        $ctx['fee_hint'] = (string) ($quoted['fee_hint'] ?? '');
        $ctx['daya_rate_id'] = (string) ($quoted['rate_id'] ?? '');
        $ctx['daya_rate'] = (float) ($quoted['rate'] ?? 0);
        $ctx['ramp'] = 'daya';

        return true;
    }

    /**
     * Native Stellar USDC / USDT0 → NGN (no 1Click).
     *
     * @param array<string, mixed> $ctx
     */
    private function applyStellarDirectQuote(string $from, array &$ctx, SendraCentiivRampService $agg): bool
    {
        $amountStr = (string) ($ctx['crypto_amount'] ?? '');
        $amount = (float) $amountStr;
        $asset = (string) ($ctx['asset'] ?? 'USDC');
        $fromAsset = \AptosV2\Support\StellarStable::centiivAsset($asset);

        if ($amount < 0.01) {
            $this->whatsapp->sendMessage($from, '⚠️ Something went wrong with your order. Type *sell* to start again.');

            return false;
        }

        $toFiat = strtoupper((string) ($ctx['fiat'] ?? 'NGN'));
        $quote = $agg->getQuote([
            'fromAsset' => $fromAsset,
            'toAsset' => $toFiat,
            'amount' => $amount,
            'network' => 'STELLAR',
        ]);

        if (!$this->handleQuoteFailure($from, $quote, $agg, $toFiat)) {
            return false;
        }

        $summary = SendraCentiivRampService::summarizeQuoteFiat($quote['data'], $toFiat, $amount);
        $grossFiat = (float) ($summary['receive_fiat'] ?? 0);
        if ($grossFiat <= 0) {
            $this->whatsapp->sendMessage($from, "❌ No rate available right now.\n\nTry again shortly.");

            return false;
        }

        $rate = $amount > 0 ? $grossFiat / $amount : 0.0;
        $sym = SendraCentiivRampService::currencySymbol($toFiat);
        $label = \AptosV2\Support\StellarStable::display($asset);
        $ctx['is_direct_payout'] = true;
        $ctx['receive_ngn_display'] = $summary['receive_fiat_display'];
        $ctx['sendra_quoted_receive_ngn'] = $grossFiat;
        $ctx['rate_ngn_per_usdc'] = $rate;
        $ctx['rate_display'] = $rate > 0 ? ($sym . number_format($rate, 2, '.', ',') . ' / ' . $label) : '';

        return true;
    }

    /**
     * Native Arc USDC → NGN (no 1Click).
     *
     * @param array<string, mixed> $ctx
     */
    private function applyArcDirectQuote(string $from, array &$ctx, SendraCentiivRampService $agg): bool
    {
        $amount = (float) ($ctx['crypto_amount'] ?? 0);
        if (strtoupper((string) ($ctx['asset'] ?? 'USDC')) !== 'USDC' || $amount < 0.01) {
            $this->whatsapp->sendMessage($from, '⚠️ Arc cash-out is USDC only. Type *sell* to start again.');

            return false;
        }

        $toFiat = strtoupper((string) ($ctx['fiat'] ?? 'NGN'));
        $quote = $agg->getQuote([
            'fromAsset' => 'USDC',
            'toAsset' => $toFiat,
            'amount' => $amount,
            'network' => 'ARC',
        ]);

        if (!$this->handleQuoteFailure($from, $quote, $agg, $toFiat)) {
            return false;
        }

        $summary = SendraCentiivRampService::summarizeQuoteFiat($quote['data'], $toFiat, $amount);
        $grossFiat = (float) ($summary['receive_fiat'] ?? 0);
        if ($grossFiat <= 0) {
            $this->whatsapp->sendMessage($from, "❌ No rate available right now.\n\nTry again shortly.");

            return false;
        }

        $rate = $amount > 0 ? $grossFiat / $amount : 0.0;
        $sym = SendraCentiivRampService::currencySymbol($toFiat);
        $ctx['is_direct_payout'] = true;
        $ctx['receive_ngn_display'] = $summary['receive_fiat_display'];
        $ctx['sendra_quoted_receive_ngn'] = $grossFiat;
        $ctx['rate_ngn_per_usdc'] = $rate;
        $ctx['rate_display'] = $rate > 0 ? ($sym . number_format($rate, 2, '.', ',') . ' / USDC') : '';

        return true;
    }

    /**
     * @param array<string, mixed> $userRow
     * @param array<string, mixed> $ctx
     */
    private function applyDirectUsdtQuote(
        string $from,
        array $userRow,
        array &$ctx,
        SendraCentiivRampService $agg
    ): bool {
        $amountStr = (string) ($ctx['crypto_amount'] ?? '');
        $amount = (float) $amountStr;

        if ($amount < 0.01 || !Guard::oneclickCentiivRampConfigured()) {
            $this->whatsapp->sendMessage($from, '⚠️ Something went wrong with your order. Type *sell* to start again.');

            return false;
        }

        $refundAptos = (string) (\AptosV2\Support\AptosAddress::activeFromUser($userRow) ?? '');
        if ($refundAptos === '') {
            $this->whatsapp->sendMessage($from, '❌ Missing Aptos address. Contact support.');

            return false;
        }

        $centiivFromAsset = 'USDC';
        $originUsdt = trim((string) ($_ENV['SENDRA_ONECLICK_APTOS_USDT_ASSET_ID'] ?? getenv('SENDRA_ONECLICK_APTOS_USDT_ASSET_ID') ?: 'nep141:aptos-88cb7619440a914fe6400149a12b443c3ac21d59.omft.near'));
        $deadlineIso = gmdate('Y-m-d\TH:i:s\Z', time() + 50 * 60);
        $amountSmallest = SendraOneClickService::cryptoAmountToSmallestUnits($amountStr, 6);
        $oneClick = new SendraOneClickService();
        $dryBody = SendraOneClickService::buildAptosToOfframpUsdcQuoteBody(
            $originUsdt,
            $amountSmallest,
            SendraOfframpBridge::dryRecipient(),
            $refundAptos,
            $deadlineIso,
            true
        );
        $dryRes = $oneClick->requestQuote($dryBody);
        if (!$dryRes['success']) {
            $err = (string) ($dryRes['error'] ?? 'bridge quote failed');
            error_log("Sendra sell v2: USDT bridge quote failed {$from}: {$err}");
            $this->whatsapp->sendMessage(
                $from,
                '❌ Could not get a rate right now. Try again in a few minutes.'
            );

            return false;
        }
        $parsedDry = SendraOneClickService::parseQuoteResponse($dryRes['data']);
        $estUsdc = (float) ($parsedDry['amount_out_formatted'] ?? 0);
        if ($estUsdc < 0.01) {
            $this->whatsapp->sendMessage($from, '❌ Bridge estimate too small for a rate quote. Try a larger amount.');

            return false;
        }
        $ctx['oneclick_dry_quote_data'] = $dryRes['data'];
        $centiivQuoteAmount = $estUsdc;

        $toFiat = strtoupper((string) ($ctx['fiat'] ?? 'NGN'));
        $quote = $agg->getQuote([
            'fromAsset' => $centiivFromAsset,
            'toAsset' => $toFiat,
            'amount' => $centiivQuoteAmount,
        ]);

        if (!$this->handleQuoteFailure($from, $quote, $agg, $toFiat)) {
            return false;
        }

        $summary = SendraCentiivRampService::summarizeQuoteFiat($quote['data'], $toFiat, $centiivQuoteAmount);
        $grossFiat = (float) ($summary['receive_fiat'] ?? 0);
        if ($grossFiat <= 0) {
            $this->whatsapp->sendMessage($from, "❌ No rate available right now.\n\nTry again shortly.");

            return false;
        }

        $rate = $centiivQuoteAmount > 0 ? $grossFiat / $centiivQuoteAmount : 0.0;
        $sym = SendraCentiivRampService::currencySymbol($toFiat);
        $ctx['is_direct_payout'] = true;
        $ctx['receive_ngn_display'] = $summary['receive_fiat_display'];
        $ctx['sendra_quoted_receive_ngn'] = $grossFiat;
        $ctx['rate_ngn_per_usdc'] = $rate;
        $ctx['rate_display'] = $rate > 0 ? ($sym . number_format($rate, 2, '.', ',') . ' / USDC') : '';

        return true;
    }

    /**
     * Composite XOF quote: Centiiv crypto→NGN, then BoundlessPay NGN→XOF MoMo.
     *
     * @param array<string, mixed> $userRow
     * @param array<string, mixed> $ctx
     */
    /**
     * BoundlessPay XOF: size NGN to fund via temporary VA checkout (no Centiiv).
     * - Fixed XOF target → reverse-quote NGN
     * - Crypto amount hint → indicative USDC→NGN, then NGN→XOF quote
     */
    private function applyBoundlessPayXofCompositeQuote(
        string $from,
        array $userRow,
        array &$ctx,
        SendraCentiivRampService $agg
    ): bool {
        unset($userRow, $agg); // Centiiv onramp VA is opened later; quote is BoundlessPay-priced.
        $country = strtoupper((string) ($ctx['xof_country'] ?? ''));
        if ($country === '') {
            $acct = preg_replace('/\D/', '', (string) ($ctx['preset_account'] ?? $ctx['account_number'] ?? '')) ?? '';
            $country = (string) (\AptosV2\Support\XofCorridorCatalog::countryCodeFromPhone($acct) ?? 'TG');
        }

        $targetXof = (float) ($ctx['target_receive_ngn'] ?? 0); // misnamed: XOF target when fiat=XOF
        $cryptoAmount = (float) ($ctx['crypto_amount'] ?? 0);
        $asset = strtoupper((string) ($ctx['asset'] ?? 'USDC'));
        $ngnGross = 0.0;

        if ($targetXof >= 1) {
            $sized = SendraBoundlessPayRampService::estimateNgnForXofPayout($country, $targetXof, 'MobileMoney:XOF');
            if (empty($sized['success'])) {
                $err = (string) ($sized['error'] ?? 'Could not size NGN for XOF');
                error_log("BoundlessPay XOF size failed for {$from} {$country}: {$err}");
                $this->whatsapp->sendMessage($from, "❌ Could not price this XOF MoMo payout right now.\n\n{$err}\n\nTry again shortly.");

                return false;
            }
            $ngnGross = (float) ($sized['ngn_amount'] ?? 0);
            $xofOut = (float) ($sized['xof_amount'] ?? $targetXof);
            $bpFee = (float) ($sized['fee'] ?? 0);
            $bpRate = (float) ($sized['rate'] ?? 0);
            $quoteId = (string) ($sized['quote_id'] ?? '');
        } else {
            if ($cryptoAmount < 0.01) {
                $this->whatsapp->sendMessage($from, '⚠️ Something went wrong with your order. Type *sell* to start again.');

                return false;
            }
            $indicative = SendraBoundlessPayRampService::indicativeUsdcToNgn($cryptoAmount);
            if ($indicative === null || $indicative < 100) {
                $this->whatsapp->sendMessage($from, "❌ No NGN rate available right now.\n\nTry again shortly.");

                return false;
            }
            $ngnGross = $indicative;
            $bpQuote = SendraBoundlessPayRampService::quoteXofTransfer(
                'NGN',
                $country,
                SendraBoundlessPayRampService::decimalAmount($ngnGross),
                'MobileMoney:XOF'
            );
            if (empty($bpQuote['success'])) {
                $err = (string) ($bpQuote['error'] ?? 'BoundlessPay quote failed');
                error_log("BoundlessPay XOF quote failed for {$from} {$country}: {$err}");
                $this->whatsapp->sendMessage($from, "❌ Could not price this XOF MoMo payout right now.\n\n{$err}\n\nTry again shortly.");

                return false;
            }
            $xofOut = (float) ($bpQuote['destination_amount'] ?? 0);
            $bpFee = (float) ($bpQuote['fee'] ?? 0);
            $bpRate = (float) ($bpQuote['rate'] ?? 0);
            $quoteId = (string) ($bpQuote['quote_id'] ?? '');
        }

        if ($ngnGross < 100 || $xofOut <= 0) {
            $this->whatsapp->sendMessage($from, "❌ No XOF payout rate available right now.\n\nTry again shortly.");

            return false;
        }

        $payStack = SendraBoundlessPayRampService::buildCentiivVaUserPayQuote($ngnGross);
        if (empty($payStack['success'])) {
            $err = (string) ($payStack['error'] ?? 'Could not size Naira funding');
            $this->whatsapp->sendMessage($from, "❌ Could not price this XOF MoMo payout right now.\n\n{$err}\n\nTry again shortly.");

            return false;
        }

        $sym = SendraCentiivRampService::currencySymbol('XOF');
        $ctx['is_direct_payout'] = true;
        $ctx['payout_rail'] = 'boundlesspay';
        // Prefer wallet funding when crypto is already chosen; VA otherwise.
        $ctx['funding_rail'] = ((float) ($ctx['crypto_amount'] ?? 0) >= 0.01)
            ? 'boundlesspay_wallet'
            : 'centiiv_va';
        $ctx['xof_country'] = $country;
        $ctx['receive_ngn_display'] = number_format($xofOut, 0, '.', ',');
        $ctx['sendra_quoted_receive_ngn'] = $xofOut; // destination XOF
        $ctx['boundlesspay_quote_id'] = $quoteId;
        $ctx['boundlesspay_ngn_amount'] = $ngnGross;
        $ctx['boundlesspay_transfer_ngn'] = (float) ($payStack['transfer_to_boundlesspay_ngn'] ?? $ngnGross);
        $ctx['boundlesspay_fee_ngn'] = $bpFee;
        $ctx['boundlesspay_rate'] = $bpRate;
        $ctx['boundlesspay_xof_amount'] = $xofOut;
        $ctx['centiiv_va_pay_ngn'] = (float) ($payStack['user_pay_ngn'] ?? $ngnGross);
        $ctx['boundlesspay_deposit_fee_ngn'] = (float) ($payStack['deposit_fee_ngn'] ?? 0);
        $ctx['boundlesspay_sendra_fee_ngn'] = (float) ($payStack['sendra_fee_ngn'] ?? 0);
        $ctx['boundlesspay_centiiv_disburse_fee_ngn'] = (float) ($payStack['centiiv_disburse_fee_ngn'] ?? 0);
        $ctx['boundlesspay_transfer_fee_ngn'] = (float) ($payStack['bp_transfer_fee_ngn'] ?? 0);
        $ctx['sendra_requested_ngn'] = (string) round($ngnGross, 2);
        $ctx['sendra_intermediary_payout'] = '1';
        $rateUsdc = $cryptoAmount > 0 ? $xofOut / $cryptoAmount : 0.0;
        $ctx['rate_ngn_per_usdc'] = $rateUsdc;
        $ctx['rate_display'] = $rateUsdc > 0
            ? ($sym . number_format($rateUsdc, 2, '.', ',') . ' / ' . $asset)
            : ('₦' . number_format($ngnGross / max($xofOut, 1e-9), 2, '.', ',') . ' / XOF');
        $feeBits = [];
        if ($bpFee > 0) {
            $feeBits[] = 'Payout fee ≈ ₦' . number_format($bpFee, 2, '.', ',');
        }
        $sendraFee = (float) ($payStack['sendra_fee_ngn'] ?? 0);
        $centiivFee = (float) ($payStack['centiiv_disburse_fee_ngn'] ?? 0);
        if ($sendraFee > 0) {
            $feeBits[] = 'Sendra ' . number_format((float) ($payStack['sendra_fee_bps'] ?? 0) / 100, 2, '.', ',') . '%';
        }
        if ($centiivFee > 0) {
            $feeBits[] = 'Centiiv ₦' . number_format($centiivFee, 0, '.', ',');
        }
        $ctx['fee_hint'] = $feeBits !== [] ? implode(' · ', $feeBits) : '';

        return true;
    }

    /**
     * @param array<string, mixed> $quote
     */
    private function handleQuoteFailure(string $from, array $quote, SendraCentiivRampService $agg, string $fiat = 'NGN'): bool
    {
        if ($quote['success']) {
            return true;
        }

        $err = (string) ($quote['error'] ?? 'Quote failed');
        error_log("Centiiv quote failed for {$from}: {$err} " . json_encode($quote['data'] ?? null));
        $this->whatsapp->sendMessage($from, $agg->quoteFailureUserMessage($err, $fiat));

        return false;
    }
}
