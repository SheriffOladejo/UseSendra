<?php

declare(strict_types=1);

namespace AptosV2\Steps\Sell;

use App\Models\User;
use App\Services\SendraBoundlessPayRampService;
use App\Services\SendraBoundlessPayWebhookService;
use App\Services\SendraCentiivRampService;
use App\Services\SendraKoraRampService;
use AptosV2\Support\KoraCorridorCatalog;
use AptosV2\Support\PayoutRailResolver;
use AptosV2\Support\XofCorridorCatalog;
use App\Services\SendraOfframpBridge;
use App\Services\SendraOneClickService;
use App\Services\WhatsAppService;
use AptosV2\Core\StepContext;
use AptosV2\Core\StepResult;
use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Steps\Kyc\Gate as KycGate;
use AptosV2\Support\AptosAddress;
use AptosV2\Support\AptosPasskeyUrls;
use AptosV2\Support\WalletChoice;
use AptosV2\Support\ArcAddress;
use AptosV2\Support\ArcGasFee;
use AptosV2\Support\ArcPasskeyUrls;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarPasskeyUrls;
use AptosV2\Support\CustodialMigration;
use AptosV2\Support\V2PinConfirmUrls;

/**
 * Bank verify → quote → 1Click dry quote → PIN queue (USDC Phase 1).
 */
final class ExecutionService
{
    public function __construct(
        private WhatsAppService $whatsapp,
        private User $userModel,
        private PendingTransactionRepository $pendingTx,
        private BankService $bankService,
        private QuoteService $quoteService,
    ) {
    }

    public function finalizeBankAndQueuePin(
        StepContext $ctx,
        string $accountNumber,
        string $bankNameGuess
    ): StepResult {
        $from = $ctx->from;
        $userRow = $ctx->user;
        $sellCtx = $this->stateToSellCtx($ctx);
        $chain = strtolower((string) ($sellCtx['wallet_chain'] ?? 'aptos'));

        // Destination dial decides MoMo rail (Kora vs BoundlessPay) — never guess from "MoMo" text.
        $railRouted = $this->routeSellBankMomoFromDial($ctx, $sellCtx, $accountNumber, $bankNameGuess);
        if ($railRouted !== null) {
            return $railRouted;
        }

        // BoundlessPay XOF: MoMo destination is not a Nigerian bank — skip Centiiv verify.
        if (SendraBoundlessPayWebhookService::isBoundlessPayXofRail($sellCtx)
            || (strtoupper((string) ($sellCtx['fiat'] ?? '')) === 'XOF' && SendraBoundlessPayRampService::isXofRail())
        ) {
            $sellCtx['account_number'] = $accountNumber;
            $sellCtx['preset_account'] = $accountNumber;
            $sellCtx['bank_name'] = $bankNameGuess !== '' ? $bankNameGuess : (string) ($sellCtx['bank_name'] ?? 'MoMo');
            $sellCtx['preset_bank_guess'] = $sellCtx['bank_name'];
            $sellCtx['account_name'] = (string) ($sellCtx['account_name'] ?? 'MoMo User');
            if ((float) ($sellCtx['crypto_amount'] ?? 0) >= 0.01) {
                return $this->finalizeBoundlessPayWalletPayout($ctx, $sellCtx);
            }

            return $this->finalizeBoundlessPayXofVaFunding($ctx, $sellCtx);
        }

        if ($chain !== 'stellar' && $chain !== 'arc' && \App\Services\SendraAptosRamp::aptosOneClickPaused()) {
            $this->whatsapp->sendMessage($from, \App\Services\SendraAptosRamp::oneClickPauseMessage());

            return StepResult::complete(['action' => 'sell_aptos_oneclick_paused']);
        }

        if ($chain !== 'stellar' && !\App\Services\SendraAptosRamp::usesDayaForAptos()) {
            if ($missing = Guard::completeIfOneclickMissing($ctx, $this->whatsapp)) {
                return $missing;
            }
        }

        $agg = new SendraCentiivRampService();

        if (!$this->bankService->verifyAndPopulate($from, $sellCtx, $accountNumber, $bankNameGuess, $agg)) {
            return StepResult::stay(['action' => 'sell_bank_verify_failed']);
        }

        if (empty($sellCtx['send_naira_quick']) && empty($sellCtx['receive_ngn_display'])) {
            $this->whatsapp->sendMessage($from, '⏳ Getting a rate…');
            if (!$this->quoteService->applyDirectQuote($from, $userRow, $sellCtx, $agg)) {
                return StepResult::stay(['action' => 'sell_quote_failed']);
            }
        }

        $receiveNgn = self::receiveNgnFromSellCtx($sellCtx);
        if ($receiveNgn > 0) {
            $resume = array_merge($this->stateToSellCtx($ctx), $sellCtx);
            $resume['flow'] = 'sell';
            $resume['step'] = 'bank';
            if ($kycBlock = KycGate::blockIfNeeded($ctx, $receiveNgn, $resume)) {
                return $kycBlock;
            }
        }

        if ($chain === 'arc') {
            return $this->queueArcPin($from, $userRow, $sellCtx);
        }

        if ($chain === 'stellar') {
            return $this->queueStellarPin($from, $userRow, $sellCtx);
        }

        if (\App\Services\SendraAptosRamp::usesDayaForAptos()) {
            $this->attachDayaBankCode($sellCtx);

            return $this->queueDayaPin($from, $userRow, $sellCtx);
        }

        if (\App\Services\SendraAptosRamp::aptosOneClickPaused()) {
            $this->whatsapp->sendMessage($from, \App\Services\SendraAptosRamp::oneClickPauseMessage());

            return StepResult::complete(['action' => 'sell_aptos_oneclick_paused']);
        }

        return $this->queueOneClickPin($from, $userRow, $sellCtx);
    }

    /**
     * Sell → bank reply with an international MoMo dial: route by destination country code
     * (Kora vs BoundlessPay). Returns null when the account is not a known MoMo corridor.
     *
     * @param array<string, mixed> $sellCtx
     */
    private function routeSellBankMomoFromDial(
        StepContext $ctx,
        array $sellCtx,
        string $accountNumber,
        string $bankNameGuess
    ): ?StepResult {
        $digits = preg_replace('/\D/', '', $accountNumber) ?? '';
        if ($digits === '') {
            return null;
        }

        $railInfo = PayoutRailResolver::resolveFromPhone($digits);
        if ($railInfo === null) {
            return null;
        }

        $rail = (string) $railInfo['rail'];
        $country = (string) $railInfo['country'];
        $fiat = (string) $railInfo['fiat'];
        $flag = (string) $railInfo['flag'];
        $countryLabel = (string) $railInfo['name'];
        $isKora = $rail === PayoutRailResolver::RAIL_KORA;

        $matchedNet = $isKora
            ? KoraCorridorCatalog::resolveNetworkCode($country, $bankNameGuess)
            : XofCorridorCatalog::resolveNetworkCode($country, $bankNameGuess);

        $cryptoAmount = (string) ($sellCtx['crypto_amount'] ?? '');
        $asset = (string) ($sellCtx['asset'] ?? '');
        $walletChain = (string) ($sellCtx['wallet_chain'] ?? '');
        $targetNgn = (float) ($sellCtx['target_receive_ngn'] ?? 0);

        $baseState = [
            'fiat' => $fiat,
            'preset_account' => $digits,
            'account_number' => $digits,
            'xof_country' => $country,
            'dest_country' => $country,
            'payout_rail' => $rail,
            'funding_rail' => $isKora
                ? 'kora_wallet'
                : (($cryptoAmount !== '' && $asset !== '') ? 'boundlesspay_wallet' : 'boundlesspay_va'),
            'crypto_amount' => $cryptoAmount !== '' ? $cryptoAmount : null,
            'asset' => $asset !== '' ? $asset : null,
            'wallet_chain' => $walletChain !== '' ? $walletChain : null,
            'target_receive_ngn' => $targetNgn > 0 ? $targetNgn : null,
            'xof_mode' => ($cryptoAmount !== '' && $asset !== '') ? 'crypto_to_momo' : '',
        ];
        $baseState = array_filter($baseState, static fn ($v) => $v !== null && $v !== '');

        if ($matchedNet === null) {
            $btnLabels = $isKora
                ? KoraCorridorCatalog::networkButtons($country)
                : XofCorridorCatalog::networkButtons($country);
            $this->whatsapp->sendButtonMessage(
                $ctx->from,
                "{$flag} *{$fiat} MoMo payout* — {$countryLabel}\n\n"
                . "Which MoMo network is *{$digits}* on?\n\nType *cancel* to stop.",
                $btnLabels
            );

            return StepResult::transition('sell', 'network', $baseState, [
                'action' => 'sell_bank_momo_network_prompt',
            ]);
        }

        $netLabel = $isKora
            ? KoraCorridorCatalog::networkDisplayName($matchedNet)
            : XofCorridorCatalog::networkDisplayName($matchedNet);
        $bankDisplay = $netLabel . ' MoMo';
        $slug = $isKora ? (KoraCorridorCatalog::operatorSlug($country, $matchedNet) ?? '') : '';

        $next = array_filter(array_merge($baseState, [
            'preset_bank_guess' => $bankDisplay,
            'bank_code' => $matchedNet,
            'bank_name' => $bankDisplay,
            'kora_operator_slug' => $slug !== '' ? $slug : null,
            'kora_dest_currency' => $fiat,
        ]), static fn ($v) => $v !== null && $v !== '');

        $this->whatsapp->sendMessage($ctx->from, ReceiverNameStep::promptCopy($digits, $bankDisplay));

        return StepResult::transition('sell', 'receiver_name', $next, [
            'action' => 'sell_bank_momo_receiver_prompt',
        ]);
    }

    /**
     * Send-naira: sized ctx from {@see NairaSizingService} → bank verify → PIN (1Click + Centiiv).
     *
     * @param array<string, mixed> $sellCtx
     */
    public function finalizeSendNairaAfterSizing(StepContext $ctx, array $sellCtx): StepResult
    {
        $from = $ctx->from;
        if (PayoutRailResolver::isKoraRail($sellCtx)) {
            return $this->finalizeKoraMomoPayout($ctx, $sellCtx);
        }
        if (SendraBoundlessPayWebhookService::isBoundlessPayXofRail($sellCtx)
            || (strtoupper((string) ($sellCtx['fiat'] ?? '')) === 'XOF' && SendraBoundlessPayRampService::isXofRail())
        ) {
            return $this->finalizeBoundlessPayWalletPayout($ctx, $sellCtx);
        }

        if ($prompt = $this->requireExplicitWalletChain($ctx, $sellCtx, 'send_naira')) {
            return $prompt;
        }
        $sendChain = strtolower(trim((string) ($sellCtx['wallet_chain'] ?? '')));
        if ($sendChain !== 'stellar' && $sendChain !== 'arc' && \App\Services\SendraAptosRamp::aptosOneClickPaused()) {
            $this->whatsapp->sendMessage($ctx->from, \App\Services\SendraAptosRamp::oneClickPauseMessage());

            return StepResult::complete(['action' => 'sell_aptos_oneclick_paused']);
        }

        if (!\App\Services\SendraAptosRamp::usesDayaForAptos()) {
            if ($missing = Guard::completeIfOneclickMissing($ctx, $this->whatsapp)) {
                return $missing;
            }
        }

        $account = trim((string) ($sellCtx['preset_account'] ?? ''));
        $bankGuess = trim((string) ($sellCtx['preset_bank_guess'] ?? ''));
        if ($account === '' || $bankGuess === '') {
            $this->whatsapp->sendMessage($from, '❌ Bank details missing. Type *cancel* and try again.');

            return StepResult::stay(['action' => 'sell_send_naira_bank_missing']);
        }

        $agg = new SendraCentiivRampService();
        if (!$this->bankService->verifyAndPopulate($from, $sellCtx, $account, $bankGuess, $agg)) {
            return StepResult::stay(['action' => 'sell_send_naira_bank_failed']);
        }

        $receiveNgn = self::receiveNgnFromSellCtx($sellCtx);
        if ($receiveNgn > 0) {
            $resume = $sellCtx;
            $resume['flow'] = 'sell';
            $resume['step'] = 'asset';
            if ($kycBlock = KycGate::blockIfNeeded($ctx, $receiveNgn, $resume)) {
                return $kycBlock;
            }
        }

        $chain = strtolower(trim((string) ($sellCtx['wallet_chain'] ?? '')));
        if ($chain === 'arc') {
            return $this->queueArcPin($from, $ctx->user, $sellCtx);
        }

        if ($chain === 'stellar') {
            return $this->queueStellarPin($from, $ctx->user, $sellCtx);
        }

        if (\App\Services\SendraAptosRamp::usesDayaForAptos()) {
            $this->attachDayaBankCode($sellCtx);

            return $this->queueDayaPin($from, $ctx->user, $sellCtx);
        }

        if (\App\Services\SendraAptosRamp::aptosOneClickPaused()) {
            $this->whatsapp->sendMessage($from, \App\Services\SendraAptosRamp::oneClickPauseMessage());

            return StepResult::complete(['action' => 'sell_aptos_oneclick_paused']);
        }

        return $this->queueOneClickPin($from, $ctx->user, $sellCtx);
    }

    /**
     * Kora MoMo: quote dest fiat, then queue crypto→NGN (Centiiv) with payout_rail=kora.
     * After Centiiv settles NGN to Sendra pool, webhook converts on Kora + disburses MoMo.
     *
     * @param array<string, mixed> $sellCtx
     */
    public function finalizeKoraMomoPayout(StepContext $ctx, array $sellCtx): StepResult
    {
        $from = $ctx->from;
        $userRow = $ctx->user;
        $sellCtx['payout_rail'] = PayoutRailResolver::RAIL_KORA;
        $sellCtx['funding_rail'] = 'kora_wallet';

        $isBank = strtolower((string) ($sellCtx['kora_payout_type'] ?? '')) === 'bank_account';

        $acct = trim((string) ($sellCtx['account_number'] ?? $sellCtx['preset_account'] ?? ''));
        if ($acct === '') {
            $this->whatsapp->sendMessage(
                $from,
                $isBank
                    ? '❌ Bank account missing. Type *cancel* and try again.'
                    : '❌ MoMo number missing. Type *cancel* and try again.'
            );

            return StepResult::stay(['action' => 'sell_kora_momo_missing']);
        }
        $sellCtx['account_number'] = $acct;
        $sellCtx['preset_account'] = $acct;
        if (trim((string) ($sellCtx['account_name'] ?? '')) === '') {
            $sellCtx['account_name'] = $isBank ? 'Bank User' : 'MoMo User';
        }

        $country = strtoupper((string) ($sellCtx['dest_country'] ?? $sellCtx['xof_country'] ?? ''));
        if ($country === '' && !$isBank) {
            $country = (string) (KoraCorridorCatalog::countryCodeFromPhone($acct) ?? '');
        }
        $destCcy = strtoupper((string) ($sellCtx['kora_dest_currency'] ?? $sellCtx['fiat'] ?? ''));
        if ($isBank) {
            if ($country === '' && $destCcy !== '') {
                $country = (string) (\AptosV2\Support\KoraBankCatalog::countryFromCurrency($destCcy) ?? '');
            }
            if ($destCcy === '' || $destCcy === 'NGN') {
                $destCcy = (string) (\AptosV2\Support\KoraBankCatalog::currencyForCountry($country) ?? 'ZAR');
            }
        } elseif ($destCcy === '' || $destCcy === 'NGN') {
            $meta = $country !== '' ? KoraCorridorCatalog::countryMeta($country) : null;
            $destCcy = (string) ($meta['currency'] ?? 'GHS');
        }
        $sellCtx['dest_country'] = $country;
        $sellCtx['xof_country'] = $country;
        $sellCtx['fiat'] = $destCcy;
        $sellCtx['kora_dest_currency'] = $destCcy;

        if ($isBank) {
            $sellCtx['kora_payout_type'] = 'bank_account';
            $bankCode = trim((string) ($sellCtx['kora_bank_code'] ?? $sellCtx['bank_code'] ?? ''));
            if ($bankCode === '') {
                $this->whatsapp->sendMessage($from, '❌ Bank missing. Type *cancel* and include the bank name.');

                return StepResult::stay(['action' => 'sell_kora_bank_missing']);
            }
            $sellCtx['kora_bank_code'] = $bankCode;
            $sellCtx['bank_code'] = $bankCode;
            $sellCtx['kora_operator_slug'] = '';
        } else {
            $bankCode = strtoupper((string) ($sellCtx['bank_code'] ?? ''));
            $slug = trim((string) ($sellCtx['kora_operator_slug'] ?? ''));
            if ($slug === '' && $bankCode !== '' && $country !== '') {
                $slug = (string) (KoraCorridorCatalog::operatorSlug($country, $bankCode) ?? '');
            }
            if ($slug === '') {
                $this->whatsapp->sendMessage($from, '❌ MoMo network missing. Type *cancel* and pick the network again.');

                return StepResult::stay(['action' => 'sell_kora_network_missing']);
            }
            $sellCtx['kora_operator_slug'] = $slug;
        }

        $cryptoAmount = (float) ($sellCtx['crypto_amount'] ?? 0);
        $targetDest = (float) ($sellCtx['target_receive_ngn'] ?? 0);
        $payoutType = $isBank ? 'bank_account' : 'mobile_money';
        $sym = KoraCorridorCatalog::currencySymbol($destCcy);
        $label = $isBank ? ($destCcy . ' bank') : 'MoMo';

        $this->whatsapp->sendMessage($from, '⏳ Getting a rate…');

        if ($targetDest >= 0.5) {
            // Fiat-first / exact recipient amount: gross up Kora+Centiiv+Sendra fees into funding.
            $quote = SendraKoraRampService::buildUserPayQuote($destCcy, $targetDest, $payoutType);
            if (empty($quote['success'])) {
                $err = (string) ($quote['error'] ?? 'Kora rate failed');
                $this->whatsapp->sendMessage($from, "❌ Could not price this {$label} payout right now.\n\n{$err}");

                return StepResult::stay(['action' => 'sell_kora_rate_failed']);
            }
            $this->applyKoraUserPayQuoteToSellCtx($sellCtx, $quote, $targetDest, $isBank);

            if ($cryptoAmount < 0.01) {
                $this->whatsapp->sendMessage(
                    $from,
                    $isBank
                        ? "Tap *USDT* or *USDC* to fund this {$destCcy} payout from your Sendra wallet."
                        : 'Tap *USDT* or *USDC* to fund this MoMo payout from your Sendra wallet.'
                );

                return StepResult::transition('sell', 'asset', array_merge($sellCtx, [
                    'target_receive_ngn' => $targetDest,
                ]), ['action' => 'sell_kora_need_asset']);
            }
        } elseif ($cryptoAmount >= 0.01) {
            // Crypto-first: FX preview, then net out Kora payout fee so recipient quote is exact.
            $indicativeNgn = SendraBoundlessPayRampService::indicativeUsdcToNgn($cryptoAmount);
            if ($indicativeNgn === null || $indicativeNgn < 100) {
                $agg = new SendraCentiivRampService();
                if (!$this->quoteService->applyDirectQuote($from, $userRow, $sellCtx, $agg)) {
                    return StepResult::stay(['action' => 'sell_kora_quote_failed']);
                }
                $indicativeNgn = (float) ($sellCtx['sendra_quoted_receive_ngn'] ?? 0);
            }
            if ($indicativeNgn < 100) {
                $tmp = $sellCtx;
                $tmp['fiat'] = 'NGN';
                $agg = new SendraCentiivRampService();
                if (!$this->quoteService->applyDirectQuote($from, $userRow, $tmp, $agg)) {
                    return StepResult::stay(['action' => 'sell_kora_quote_failed']);
                }
                $indicativeNgn = (float) ($tmp['sendra_quoted_receive_ngn'] ?? 0);
                $sellCtx['rate_display'] = $tmp['rate_display'] ?? null;
                $sellCtx['fee_hint'] = $tmp['fee_hint'] ?? null;
            }
            // Haircut indicative NGN before FX so crypto-first GHS promises survive Daya under-settle.
            $indicativeNgn = SendraKoraRampService::applyInternationalHaircut($indicativeNgn);
            if ($indicativeNgn < 100) {
                $this->whatsapp->sendMessage(
                    $from,
                    "❌ Amount too small after {$label} fees. Try a larger crypto amount."
                );

                return StepResult::stay(['action' => 'sell_kora_net_too_small']);
            }
            $koraQ = SendraKoraRampService::quoteNgnToDest($destCcy, $indicativeNgn);
            if (empty($koraQ['success'])) {
                $err = (string) ($koraQ['error'] ?? 'Kora rate failed');
                $this->whatsapp->sendMessage($from, "❌ Could not price this {$label} payout right now.\n\n{$err}");

                return StepResult::stay(['action' => 'sell_kora_rate_failed']);
            }
            $grossDest = (float) ($koraQ['dest_amount'] ?? 0);
            $payoutFee = SendraKoraRampService::payoutFeeDest($destCcy, $payoutType, $grossDest);
            // Refine percent fees against net recipient amount once.
            $netDest = round(max(0.0, $grossDest - $payoutFee), 2);
            $payoutFee = SendraKoraRampService::payoutFeeDest($destCcy, $payoutType, $netDest);
            $netDest = round(max(0.0, $grossDest - $payoutFee), 2);
            if ($netDest < 0.5) {
                $this->whatsapp->sendMessage(
                    $from,
                    "❌ Amount too small after {$label} fees. Try a larger crypto amount."
                );

                return StepResult::stay(['action' => 'sell_kora_net_too_small']);
            }
            $sellCtx['kora_ngn_amount'] = (float) ($koraQ['ngn_amount'] ?? $indicativeNgn);
            $sellCtx['kora_dest_amount'] = $netDest;
            $sellCtx['kora_dest_gross'] = $grossDest;
            $sellCtx['kora_payout_fee_dest'] = $payoutFee;
            $sellCtx['kora_rate'] = (float) ($koraQ['rate'] ?? 0);
            $sellCtx['kora_rate_reference'] = (string) ($koraQ['rate_reference'] ?? '');
            $sellCtx['kora_exact_dest_target'] = $netDest;
            $sellCtx['target_receive_ngn'] = $netDest;
            $sellCtx['sendra_quoted_receive_ngn'] = $netDest;
            $sellCtx['receive_ngn_display'] = number_format($netDest, $isBank ? 2 : 0, '.', ',');
            $sellCtx['sendra_requested_ngn'] = (string) round((float) $sellCtx['kora_ngn_amount'], 2);
            $sellCtx['sendra_intermediary_payout'] = '1';
            $sellCtx['international_settle_buffer_bps'] = SendraKoraRampService::internationalSettleBufferBps();
            $feeDisp = number_format($payoutFee, $isBank ? 2 : 0, '.', ',');
            $sellCtx['fee_hint'] = trim((string) ($sellCtx['fee_hint'] ?? '') . " · {$sym}{$feeDisp} {$label} fee included");
        } else {
            $this->whatsapp->sendMessage($from, '⚠️ Amount missing. Type *cancel* and try again.');

            return StepResult::stay(['action' => 'sell_kora_amount_missing']);
        }

        if (empty($sellCtx['rate_display']) && (float) ($sellCtx['kora_dest_amount'] ?? 0) > 0 && $cryptoAmount > 0) {
            $sellCtx['rate_display'] = $sym . number_format((float) $sellCtx['kora_dest_amount'] / $cryptoAmount, 2, '.', ',')
                . ' / ' . strtoupper((string) ($sellCtx['asset'] ?? 'USDC'));
        }

        $kycNgn = (float) ($sellCtx['kora_ngn_amount'] ?? 0);
        if ($kycNgn > 0) {
            $resume = array_merge($sellCtx, ['flow' => 'sell', 'step' => 'network']);
            if ($kycBlock = KycGate::blockIfNeeded($ctx, $kycNgn, $resume)) {
                return $kycBlock;
            }
        }

        // MoMo is not a Nigerian bank — skip Centiiv name enquiry; queue crypto pin.
        if ($prompt = $this->requireExplicitWalletChain($ctx, $sellCtx, 'kora_momo')) {
            return $prompt;
        }
        $chain = strtolower(trim((string) ($sellCtx['wallet_chain'] ?? '')));
        if ($chain === 'arc') {
            return $this->queueArcPin($from, $userRow, $sellCtx);
        }
        if ($chain === 'stellar') {
            return $this->queueStellarPin($from, $userRow, $sellCtx);
        }
        if (\App\Services\SendraAptosRamp::usesDayaForAptos()) {
            return $this->queueDayaPin($from, $userRow, $sellCtx);
        }
        if (\App\Services\SendraAptosRamp::aptosOneClickPaused()) {
            $this->whatsapp->sendMessage($from, \App\Services\SendraAptosRamp::oneClickPauseMessage());

            return StepResult::complete(['action' => 'sell_aptos_oneclick_paused']);
        }
        if ($missing = Guard::completeIfOneclickMissing($ctx, $this->whatsapp)) {
            return $missing;
        }

        return $this->queueOneClickPin($from, $userRow, $sellCtx);
    }

    /**
     * Kora MoMo (fiat-first): Centiiv NGN VA → webhook → Centiiv funds Kora reserved → convert+MoMo.
     *
     * @param array<string, mixed> $sellCtx
     */
    public function finalizeKoraCentiivVaFunding(StepContext $ctx, array $sellCtx): StepResult
    {
        $from = $ctx->from;
        $userRow = $ctx->user;
        $sellCtx['payout_rail'] = PayoutRailResolver::RAIL_KORA;
        $sellCtx['funding_rail'] = 'centiiv_va';

        $isBank = strtolower((string) ($sellCtx['kora_payout_type'] ?? '')) === 'bank_account';

        $acct = trim((string) ($sellCtx['account_number'] ?? $sellCtx['preset_account'] ?? ''));
        if ($acct === '') {
            $this->whatsapp->sendMessage(
                $from,
                $isBank
                    ? '❌ Bank account missing. Type *cancel* and try again.'
                    : '❌ MoMo number missing. Type *cancel* and try again.'
            );

            return StepResult::stay(['action' => 'sell_kora_va_momo_missing']);
        }
        $sellCtx['account_number'] = $acct;
        $sellCtx['preset_account'] = $acct;
        if (trim((string) ($sellCtx['account_name'] ?? '')) === '') {
            $sellCtx['account_name'] = $isBank ? 'Bank User' : 'MoMo User';
        }

        $country = strtoupper((string) ($sellCtx['dest_country'] ?? $sellCtx['xof_country'] ?? ''));
        if ($country === '' && !$isBank) {
            $country = (string) (KoraCorridorCatalog::countryCodeFromPhone($acct) ?? '');
        }
        $destCcy = strtoupper((string) ($sellCtx['kora_dest_currency'] ?? $sellCtx['fiat'] ?? ''));
        if ($isBank) {
            if ($country === '' && $destCcy !== '') {
                $country = (string) (\AptosV2\Support\KoraBankCatalog::countryFromCurrency($destCcy) ?? '');
            }
            if ($destCcy === '' || $destCcy === 'NGN') {
                $destCcy = (string) (\AptosV2\Support\KoraBankCatalog::currencyForCountry($country) ?? 'ZAR');
            }
        } elseif ($destCcy === '' || $destCcy === 'NGN') {
            $meta = $country !== '' ? KoraCorridorCatalog::countryMeta($country) : null;
            $destCcy = (string) ($meta['currency'] ?? 'GHS');
        }
        $sellCtx['dest_country'] = $country;
        $sellCtx['xof_country'] = $country;
        $sellCtx['fiat'] = $destCcy;
        $sellCtx['kora_dest_currency'] = $destCcy;

        if ($isBank) {
            $sellCtx['kora_payout_type'] = 'bank_account';
            $bankCode = trim((string) ($sellCtx['kora_bank_code'] ?? $sellCtx['bank_code'] ?? ''));
            if ($bankCode === '') {
                $this->whatsapp->sendMessage($from, '❌ Bank missing. Type *cancel* and include the bank name.');

                return StepResult::stay(['action' => 'sell_kora_va_bank_missing']);
            }
            $sellCtx['kora_bank_code'] = $bankCode;
            $sellCtx['bank_code'] = $bankCode;
            $sellCtx['kora_operator_slug'] = '';
        } else {
            $bankCode = strtoupper((string) ($sellCtx['bank_code'] ?? ''));
            $slug = trim((string) ($sellCtx['kora_operator_slug'] ?? ''));
            if ($slug === '' && $bankCode !== '' && $country !== '') {
                $slug = (string) (KoraCorridorCatalog::operatorSlug($country, $bankCode) ?? '');
            }
            if ($slug === '') {
                $this->whatsapp->sendMessage($from, '❌ MoMo network missing. Type *cancel* and pick the network again.');

                return StepResult::stay(['action' => 'sell_kora_va_network_missing']);
            }
            $sellCtx['kora_operator_slug'] = $slug;
        }

        $targetDest = (float) ($sellCtx['target_receive_ngn'] ?? $sellCtx['kora_dest_amount'] ?? 0);
        if ($targetDest < 0.5) {
            $this->whatsapp->sendMessage($from, '⚠️ Amount missing. Type *cancel* and try again.');

            return StepResult::stay(['action' => 'sell_kora_va_amount_missing']);
        }

        $this->whatsapp->sendMessage($from, '⏳ Getting a rate…');
        $quote = SendraKoraRampService::buildUserPayQuote(
            $destCcy,
            $targetDest,
            $isBank ? 'bank_account' : 'mobile_money'
        );
        if (empty($quote['success'])) {
            $err = (string) ($quote['error'] ?? 'Kora rate failed');
            $label = $isBank ? ($destCcy . ' bank') : 'MoMo';
            $sym = KoraCorridorCatalog::currencySymbol($destCcy);
            $hint = '';
            if (stripos($err, 'too small') !== false || stripos($err, '3000') !== false) {
                $minHint = $destCcy === 'TZS' ? '10,000' : 'try a larger amount';
                $hint = $destCcy === 'TZS'
                    ? "\n\nMinimum for Tanzania MoMo is about *{$sym}{$minHint}* right now."
                    : "\n\nTry a larger amount.";
            }
            $this->whatsapp->sendMessage(
                $from,
                "❌ Could not price this {$label} payout right now.\n\n{$err}{$hint}"
            );

            return StepResult::stay(['action' => 'sell_kora_va_quote_failed']);
        }

        $this->applyKoraUserPayQuoteToSellCtx($sellCtx, $quote, $targetDest, $isBank);
        $sellCtx['centiiv_va_pay_ngn'] = (float) ($quote['user_pay_ngn'] ?? 0);

        $kycNgn = (float) ($sellCtx['centiiv_va_pay_ngn'] ?? 0);
        if ($kycNgn > 0) {
            $resume = array_merge($sellCtx, ['flow' => 'sell', 'step' => $isBank ? 'receiver_name' : 'network']);
            if ($kycBlock = KycGate::blockIfNeeded($ctx, $kycNgn, $resume)) {
                return $kycBlock;
            }
        }

        return $this->queueKoraCentiivVaFunding($from, $userRow, $sellCtx);
    }

    /**
     * @param array<string, mixed> $userRow
     * @param array<string, mixed> $ctx
     */
    private function queueKoraCentiivVaFunding(string $from, array $userRow, array $ctx): StepResult
    {
        if ($this->requireMigrationIfNeeded($from, $userRow)) {
            return StepResult::complete(['action' => 'migration_required']);
        }

        $payNgn = (float) ($ctx['centiiv_va_pay_ngn'] ?? 0);
        $destAmt = (float) ($ctx['kora_dest_amount'] ?? $ctx['target_receive_ngn'] ?? 0);
        $destCcy = strtoupper((string) ($ctx['kora_dest_currency'] ?? $ctx['fiat'] ?? 'GHS'));
        $isBank = strtolower((string) ($ctx['kora_payout_type'] ?? '')) === 'bank_account';
        $name = (string) ($ctx['account_name'] ?? ($isBank ? 'Bank User' : 'MoMo User'));
        $acct = (string) ($ctx['account_number'] ?? $ctx['preset_account'] ?? '');
        $bankDisplay = (string) ($ctx['bank_name'] ?? $ctx['preset_bank_guess'] ?? ($isBank ? 'Bank' : 'MoMo'));

        if ($payNgn < 100 || $acct === '') {
            $this->whatsapp->sendMessage(
                $from,
                $isBank
                    ? "❌ Could not open Naira funding for this {$destCcy} payout. Type *sell* to try again."
                    : '❌ Could not open Naira funding for this MoMo payout. Type *sell* to try again.'
            );

            return StepResult::complete(['action' => 'sell_kora_va_invalid']);
        }

        $sellCtx = $this->sellCtxSnapshot($ctx);
        $pendingId = $this->pendingTx->create([
            'user_phone' => $from,
            'tx_type' => 'offramp_kora_centiiv_va',
            'amount' => (string) round($payNgn, 2),
            'currency' => 'NGN',
            'recipient_address' => $acct,
            'human_description' => json_encode(array_merge([
                'kind' => 'kora_centiiv_va_funding',
                'aptos_v2' => true,
                'origin_whatsapp_phone_id' => $this->whatsapp->getPhoneNumberId(),
                'fiat' => $destCcy,
                'funding_rail' => 'centiiv_va',
                'payout_rail' => 'kora',
                'account_name' => $name,
                'account_number' => $acct,
                'bank_name' => $bankDisplay,
                'bank_code' => (string) ($ctx['bank_code'] ?? ''),
                'dest_country' => (string) ($ctx['dest_country'] ?? $ctx['xof_country'] ?? ''),
                'xof_country' => (string) ($ctx['xof_country'] ?? $ctx['dest_country'] ?? ''),
                'target_receive_ngn' => $destAmt,
                'receive_ngn_display' => $ctx['receive_ngn_display'] ?? null,
                'sendra_quoted_receive_ngn' => $destAmt,
                'centiiv_va_pay_ngn' => $payNgn,
                'kora_transfer_ngn' => (float) ($ctx['kora_transfer_ngn'] ?? 0),
                'kora_dest_gross' => (float) ($ctx['kora_dest_gross'] ?? 0),
                'kora_payout_fee_dest' => (float) ($ctx['kora_payout_fee_dest'] ?? 0),
                'kora_deposit_fee_ngn' => (float) ($ctx['kora_deposit_fee_ngn'] ?? 0),
                'kora_sendra_fee_ngn' => (float) ($ctx['kora_sendra_fee_ngn'] ?? 0),
                'kora_centiiv_disburse_fee_ngn' => (float) ($ctx['kora_centiiv_disburse_fee_ngn'] ?? 0),
                'awaiting_centiiv_va_deposit' => true,
                'sell_ctx' => $sellCtx,
            ], $this->koraPendingFields(array_merge($ctx, ['funding_rail' => 'centiiv_va']))), JSON_UNESCAPED_UNICODE),
            'expires_at' => date('Y-m-d H:i:s', time() + 60 * 60),
        ]);
        $this->userModel->setPendingTransaction($from, $pendingId);

        $created = SendraKoraRampService::createCentiivVaFundingOrder($from, $payNgn, [
            'sendra_pending_id' => $pendingId,
            'payout_rail' => 'kora',
            'funding_rail' => 'centiiv_va',
            'account_name' => $name,
            'account_number' => $acct,
            'bank_code' => (string) ($ctx['bank_code'] ?? ''),
            'kora_operator_slug' => (string) ($ctx['kora_operator_slug'] ?? ''),
            'kora_payout_type' => $isBank ? 'bank_account' : 'mobile_money',
            'kora_bank_code' => (string) ($ctx['kora_bank_code'] ?? $ctx['bank_code'] ?? ''),
            'kora_dest_currency' => $destCcy,
            'kora_dest_amount' => $destAmt,
            'kora_dest_gross' => (float) ($ctx['kora_dest_gross'] ?? 0),
            'kora_payout_fee_dest' => (float) ($ctx['kora_payout_fee_dest'] ?? 0),
            'kora_ngn_amount' => (float) ($ctx['kora_ngn_amount'] ?? 0),
            'kora_transfer_ngn' => (float) ($ctx['kora_transfer_ngn'] ?? 0),
            'dest_country' => (string) ($ctx['dest_country'] ?? ''),
        ]);

        if (empty($created['success'])) {
            $err = (string) ($created['error'] ?? 'VA create failed');
            error_log("Kora Centiiv VA create failed wa={$from} pending={$pendingId}: {$err}");
            $this->pendingTx->mergeMeta($pendingId, ['centiiv_va_error' => $err]);
            $this->whatsapp->sendMessage(
                $from,
                "❌ Could not open a Naira virtual account for this payout.\n\n{$err}\n\nTry again shortly or contact support@usesendra.com"
            );

            return StepResult::complete(['action' => 'sell_kora_va_checkout_failed', 'pending_id' => $pendingId]);
        }

        $orderId = (string) ($created['centiiv_order_id'] ?? '');
        $bank = is_array($created['bank'] ?? null) ? $created['bank'] : null;
        $this->pendingTx->mergeMeta($pendingId, array_merge([
            'centiiv_order_id' => $orderId,
            'centiiv_va_pay_ngn' => $payNgn,
            'awaiting_centiiv_va_deposit' => true,
            'virtual_bank' => $bank,
        ], is_array($created['meta'] ?? null) ? $created['meta'] : []));

        $sym = KoraCorridorCatalog::currencySymbol($destCcy);
        $payFmt = number_format($payNgn, 2, '.', ',');
        $destFmt = number_format($destAmt, $isBank ? 2 : 0, '.', ',');
        $destLabel = $isBank ? "{$bankDisplay} `{$acct}`" : "MoMo `{$acct}`";
        $title = $isBank ? "{$destCcy} bank funding order opened" : 'MoMo funding order opened';
        if (!is_array($bank) || trim((string) ($bank['account_number'] ?? '')) === '') {
            $this->whatsapp->sendMessage(
                $from,
                "✅ *{$title}*\n\n"
                . "Order `{$orderId}`\n"
                . "Transfer *exactly ₦{$payFmt}* when bank details arrive.\n"
                . "After payment clears, we'll send *≈ {$sym}{$destFmt}* to {$destLabel}.\n\n"
                . 'Type *cancel* to abort (unpaid sessions expire).'
            );

            return StepResult::complete([
                'action' => 'sell_kora_va_opened_no_bank',
                'pending_id' => $pendingId,
                'centiiv_order_id' => $orderId,
            ]);
        }

        $bankName = self::userFacingFundingBankName((string) ($bank['bank_name'] ?? ''));
        $acctName = trim((string) ($bank['account_name'] ?? ''));
        if ($acctName === '' || stripos($acctName, 'centiiv') !== false) {
            $acctName = 'UseSendra LTD';
        }
        $fundTitle = $isBank ? "Fund {$destCcy} bank payout" : 'Fund MoMo payout';
        $msg = "✅ *{$fundTitle}*\n\n"
            . "Transfer *exactly ₦{$payFmt}* to this Sendra account:\n\n"
            . "Bank: *{$bankName}*\n"
            . 'Account: `' . (string) ($bank['account_number'] ?? '—') . "`\n"
            . "Name: *{$acctName}*\n\n"
            . "After payment clears, we'll send *≈ {$sym}{$destFmt}* to {$destLabel}"
            . ($bankDisplay !== '' && !$isBank ? " (*{$bankDisplay}*)" : '') . ".\n\n"
            . 'Type *cancel* to abort (unpaid sessions expire).';
        $this->whatsapp->sendMessage($from, $msg);

        return StepResult::complete([
            'action' => 'sell_kora_va_funding_opened',
            'pending_id' => $pendingId,
            'centiiv_order_id' => $orderId,
        ]);
    }

    /**
     * BoundlessPay XOF MoMo from wallet USDC/USDT (like Kora crypto MoMo):
     * quote XOF → size crypto → PIN → Centiiv USDC→NGN pool → fund BP wallet → MoMo.
     *
     * @param array<string, mixed> $sellCtx
     */
    public function finalizeBoundlessPayWalletPayout(StepContext $ctx, array $sellCtx): StepResult
    {
        $from = $ctx->from;
        $userRow = $ctx->user;
        $sellCtx['payout_rail'] = 'boundlesspay';
        $sellCtx['funding_rail'] = 'boundlesspay_wallet';
        $sellCtx['fiat'] = 'XOF';

        $acct = trim((string) ($sellCtx['account_number'] ?? $sellCtx['preset_account'] ?? ''));
        if ($acct === '') {
            $this->whatsapp->sendMessage($from, '❌ MoMo number missing. Type *cancel* and try again.');

            return StepResult::stay(['action' => 'sell_bp_momo_missing']);
        }
        $sellCtx['account_number'] = $acct;
        if (trim((string) ($sellCtx['account_name'] ?? '')) === '') {
            $sellCtx['account_name'] = 'MoMo User';
        }

        $country = strtoupper((string) ($sellCtx['xof_country'] ?? $sellCtx['dest_country'] ?? ''));
        if ($country === '') {
            $country = (string) (\AptosV2\Support\XofCorridorCatalog::countryCodeFromPhone($acct) ?? '');
        }
        $sellCtx['xof_country'] = $country;
        $sellCtx['dest_country'] = $country;

        $cryptoAmount = (float) ($sellCtx['crypto_amount'] ?? 0);
        $targetXof = (float) ($sellCtx['target_receive_ngn'] ?? $sellCtx['boundlesspay_xof_amount'] ?? 0);

        $this->whatsapp->sendMessage($from, '⏳ Getting a rate…');

        if ($cryptoAmount < 0.01) {
            if ($targetXof < 1) {
                $this->whatsapp->sendMessage($from, '⚠️ Amount missing. Type *cancel* and try again.');

                return StepResult::stay(['action' => 'sell_bp_amount_missing']);
            }
            $this->whatsapp->sendMessage(
                $from,
                'Tap *USDT* or *USDC* to fund this MoMo payout from your Sendra wallet.'
            );

            return StepResult::transition('sell', 'asset', array_merge($sellCtx, [
                'target_receive_ngn' => $targetXof,
                'funding_rail' => 'boundlesspay_wallet',
            ]), ['action' => 'sell_bp_need_asset']);
        }

        if (empty($sellCtx['boundlesspay_ngn_amount']) || (float) $sellCtx['boundlesspay_ngn_amount'] < 100) {
            if ($targetXof >= 1) {
                $sized = SendraBoundlessPayRampService::estimateNgnForXofPayout($country !== '' ? $country : 'BJ', $targetXof);
                if (empty($sized['success'])) {
                    $err = (string) ($sized['error'] ?? 'BoundlessPay rate failed');
                    $this->whatsapp->sendMessage($from, "❌ Could not price this XOF MoMo payout right now.\n\n{$err}");

                    return StepResult::stay(['action' => 'sell_bp_quote_failed']);
                }
                $ngnOnBp = (float) ($sized['ngn_amount'] ?? 0);
                $payStack = SendraBoundlessPayRampService::buildCentiivVaUserPayQuote($ngnOnBp);
                $sellCtx['boundlesspay_ngn_amount'] = $ngnOnBp;
                $sellCtx['boundlesspay_transfer_ngn'] = (float) ($payStack['transfer_to_boundlesspay_ngn'] ?? $ngnOnBp);
                $sellCtx['boundlesspay_xof_amount'] = (float) ($sized['xof_amount'] ?? $targetXof);
                $sellCtx['boundlesspay_fee_ngn'] = (float) ($sized['fee'] ?? 0);
                $sellCtx['boundlesspay_rate'] = (float) ($sized['rate'] ?? 0);
                $sellCtx['boundlesspay_quote_id'] = (string) ($sized['quote_id'] ?? '');
                $sellCtx['boundlesspay_deposit_fee_ngn'] = (float) ($payStack['deposit_fee_ngn'] ?? 0);
                $sellCtx['boundlesspay_sendra_fee_ngn'] = (float) ($payStack['sendra_fee_ngn'] ?? 0);
                $sellCtx['boundlesspay_centiiv_disburse_fee_ngn'] = (float) ($payStack['centiiv_disburse_fee_ngn'] ?? 0);
                $sellCtx['boundlesspay_transfer_fee_ngn'] = (float) ($payStack['bp_transfer_fee_ngn'] ?? 0);
                $sellCtx['centiiv_va_pay_ngn'] = (float) ($payStack['user_pay_ngn'] ?? $ngnOnBp);
            } else {
                $agg = new SendraCentiivRampService();
                if (!$this->quoteService->applyDirectQuote($from, $userRow, $sellCtx, $agg)) {
                    return StepResult::stay(['action' => 'sell_bp_quote_failed']);
                }
            }
        }

        $ngnNeed = (float) ($sellCtx['boundlesspay_ngn_amount'] ?? 0);
        if ($ngnNeed < 100) {
            $this->whatsapp->sendMessage($from, '❌ Amount too small after conversion. Try a larger payout.');

            return StepResult::stay(['action' => 'sell_bp_amount_too_small']);
        }

        $xofOut = (float) ($sellCtx['boundlesspay_xof_amount'] ?? $targetXof);
        $sellCtx['sendra_quoted_receive_ngn'] = $xofOut;
        $sellCtx['receive_ngn_display'] = number_format($xofOut, 0, '.', ',');
        $sellCtx['sendra_requested_ngn'] = (string) round($ngnNeed, 2);
        $sellCtx['sendra_intermediary_payout'] = '1';
        $sellCtx['boundlesspay_transfer_ngn'] = (float) ($sellCtx['boundlesspay_transfer_ngn'] ?? $ngnNeed);

        if (empty($sellCtx['rate_display']) && $xofOut > 0 && $cryptoAmount > 0) {
            $sellCtx['rate_display'] = 'CFA ' . number_format($xofOut / $cryptoAmount, 2, '.', ',')
                . ' / ' . strtoupper((string) ($sellCtx['asset'] ?? 'USDC'));
        }

        $kycNgn = $ngnNeed;
        if ($kycNgn > 0) {
            $resume = array_merge($sellCtx, ['flow' => 'sell', 'step' => 'network']);
            if ($kycBlock = KycGate::blockIfNeeded($ctx, $kycNgn, $resume)) {
                return $kycBlock;
            }
        }

        if ($prompt = $this->requireExplicitWalletChain($ctx, $sellCtx, 'boundlesspay')) {
            return $prompt;
        }
        $chain = strtolower(trim((string) ($sellCtx['wallet_chain'] ?? '')));
        if ($chain === 'arc') {
            return $this->queueArcPin($from, $userRow, $sellCtx);
        }
        if ($chain === 'stellar') {
            return $this->queueStellarPin($from, $userRow, $sellCtx);
        }
        if (\App\Services\SendraAptosRamp::usesDayaForAptos()) {
            return $this->queueDayaPin($from, $userRow, $sellCtx);
        }
        if (\App\Services\SendraAptosRamp::aptosOneClickPaused()) {
            $this->whatsapp->sendMessage($from, \App\Services\SendraAptosRamp::oneClickPauseMessage());

            return StepResult::complete(['action' => 'sell_aptos_oneclick_paused']);
        }
        if ($missing = Guard::completeIfOneclickMissing($ctx, $this->whatsapp)) {
            return $missing;
        }

        return $this->queueOneClickPin($from, $userRow, $sellCtx);
    }

    /**
     * Wallet must be chosen in WhatsApp (Aptos / Stellar / Arc). Never guess from balances.
     *
     * @param array<string, mixed> $sellCtx
     */
    private function requireExplicitWalletChain(StepContext $ctx, array $sellCtx, string $resume): ?StepResult
    {
        $chain = strtolower(trim((string) ($sellCtx['wallet_chain'] ?? '')));
        if (in_array($chain, ['aptos', 'stellar', 'arc'], true)) {
            return null;
        }

        $amount = (string) ($sellCtx['crypto_amount'] ?? '');
        $asset = strtoupper((string) ($sellCtx['asset'] ?? 'USDC'));
        WalletChoice::prompt(
            $ctx,
            "Cash out *{$amount} {$asset}* from which wallet?"
        );

        $state = $sellCtx;
        $state['sell_wallet_resume'] = $resume;
        unset($state['wallet_chain']);

        return StepResult::transition('sell', 'wallet', $state, ['action' => 'sell_wallet_prompt']);
    }

    /**
     * BoundlessPay XOF MoMo: Centiiv NGN VA → webhook → Centiiv funds BoundlessPay wallet → MoMo.
     * Fiat-bank funding fallback when wallet USDC path is not used.
     *
     * @param array<string, mixed> $sellCtx
     */
    public function finalizeBoundlessPayXofVaFunding(StepContext $ctx, array $sellCtx): StepResult
    {
        $from = $ctx->from;
        $userRow = $ctx->user;
        $sellCtx['payout_rail'] = 'boundlesspay';
        $sellCtx['funding_rail'] = 'centiiv_va';
        $sellCtx['fiat'] = 'XOF';

        if (empty($sellCtx['boundlesspay_ngn_amount']) || (float) $sellCtx['boundlesspay_ngn_amount'] < 100
            || empty($sellCtx['centiiv_va_pay_ngn']) || (float) $sellCtx['centiiv_va_pay_ngn'] < 100
        ) {
            $this->whatsapp->sendMessage($from, '⏳ Getting a rate…');
            $agg = new SendraCentiivRampService();
            if (!$this->quoteService->applyDirectQuote($from, $userRow, $sellCtx, $agg)) {
                return StepResult::stay(['action' => 'sell_bp_quote_failed']);
            }
        }

        $acct = trim((string) ($sellCtx['account_number'] ?? $sellCtx['preset_account'] ?? ''));
        if ($acct === '') {
            $this->whatsapp->sendMessage($from, '❌ MoMo number missing. Type *cancel* and try again.');

            return StepResult::stay(['action' => 'sell_bp_momo_missing']);
        }
        $sellCtx['account_number'] = $acct;
        if (trim((string) ($sellCtx['account_name'] ?? '')) === '') {
            $sellCtx['account_name'] = 'MoMo User';
        }

        $kycNgn = (float) ($sellCtx['centiiv_va_pay_ngn'] ?? $sellCtx['boundlesspay_ngn_amount'] ?? 0);
        if ($kycNgn > 0) {
            $resume = array_merge($sellCtx, ['flow' => 'sell', 'step' => 'network']);
            if ($kycBlock = KycGate::blockIfNeeded($ctx, $kycNgn, $resume)) {
                return $kycBlock;
            }
        }

        return $this->queueBoundlessPayCentiivVaFunding($from, $userRow, $sellCtx);
    }

    /**
     * @param array<string, mixed> $userRow
     * @param array<string, mixed> $ctx
     */
    private function queueBoundlessPayCentiivVaFunding(string $from, array $userRow, array $ctx): StepResult
    {
        if ($this->requireMigrationIfNeeded($from, $userRow)) {
            return StepResult::complete(['action' => 'migration_required']);
        }

        $payNgn = (float) ($ctx['centiiv_va_pay_ngn'] ?? 0);
        $ngnOnBp = (float) ($ctx['boundlesspay_ngn_amount'] ?? 0);
        $transferNgn = (float) ($ctx['boundlesspay_transfer_ngn'] ?? $ngnOnBp);
        $xof = (float) ($ctx['boundlesspay_xof_amount'] ?? $ctx['sendra_quoted_receive_ngn'] ?? 0);
        $name = (string) ($ctx['account_name'] ?? 'MoMo User');
        $acct = (string) ($ctx['account_number'] ?? $ctx['preset_account'] ?? '');
        $bankDisplay = (string) ($ctx['bank_name'] ?? $ctx['preset_bank_guess'] ?? 'MoMo');
        $country = strtoupper((string) ($ctx['xof_country'] ?? ''));

        if ($payNgn < 100 || $ngnOnBp < 100 || $acct === '') {
            $this->whatsapp->sendMessage($from, '❌ Could not open Naira funding for this MoMo payout. Type *sell* to try again.');

            return StepResult::complete(['action' => 'sell_bp_va_invalid']);
        }

        $sellCtx = $this->sellCtxSnapshot(array_merge($ctx, [
            'payout_rail' => 'boundlesspay',
            'funding_rail' => 'centiiv_va',
        ]));
        $pendingId = $this->pendingTx->create([
            'user_phone' => $from,
            'tx_type' => 'offramp_boundlesspay_centiiv_va',
            'amount' => (string) round($payNgn, 2),
            'currency' => 'NGN',
            'recipient_address' => $acct,
            'human_description' => json_encode(array_merge([
                'kind' => 'boundlesspay_centiiv_va_funding',
                'aptos_v2' => true,
                'origin_whatsapp_phone_id' => $this->whatsapp->getPhoneNumberId(),
                'fiat' => 'XOF',
                'funding_rail' => 'centiiv_va',
                'payout_rail' => 'boundlesspay',
                'account_name' => $name,
                'account_number' => $acct,
                'bank_name' => $bankDisplay,
                'bank_code' => (string) ($ctx['bank_code'] ?? ''),
                'xof_country' => $country,
                'target_receive_ngn' => (float) ($ctx['target_receive_ngn'] ?? 0),
                'receive_ngn_display' => $ctx['receive_ngn_display'] ?? null,
                'sendra_quoted_receive_ngn' => $xof,
                'centiiv_va_pay_ngn' => $payNgn,
                'boundlesspay_transfer_ngn' => $transferNgn,
                'boundlesspay_deposit_fee_ngn' => (float) ($ctx['boundlesspay_deposit_fee_ngn'] ?? 0),
                'boundlesspay_sendra_fee_ngn' => (float) ($ctx['boundlesspay_sendra_fee_ngn'] ?? 0),
                'boundlesspay_centiiv_disburse_fee_ngn' => (float) ($ctx['boundlesspay_centiiv_disburse_fee_ngn'] ?? 0),
                'awaiting_centiiv_va_deposit' => true,
                'sell_ctx' => $sellCtx,
            ], $this->boundlessPayPendingFields(array_merge($ctx, ['funding_rail' => 'centiiv_va']))), JSON_UNESCAPED_UNICODE),
            'expires_at' => date('Y-m-d H:i:s', time() + 60 * 60),
        ]);
        $this->userModel->setPendingTransaction($from, $pendingId);

        $created = SendraBoundlessPayRampService::createCentiivVaFundingOrder($from, $payNgn, [
            'sendra_pending_id' => $pendingId,
            'payout_rail' => 'boundlesspay',
            'funding_rail' => 'centiiv_va',
            'account_name' => $name,
            'account_number' => $acct,
            'bank_code' => (string) ($ctx['bank_code'] ?? ''),
            'xof_country' => $country,
            'boundlesspay_ngn_amount' => $ngnOnBp,
            'boundlesspay_transfer_ngn' => $transferNgn,
            'boundlesspay_xof_amount' => $xof,
        ]);

        if (empty($created['success'])) {
            $err = (string) ($created['error'] ?? 'VA create failed');
            error_log("BoundlessPay Centiiv VA create failed wa={$from} pending={$pendingId}: {$err}");
            $this->pendingTx->mergeMeta($pendingId, ['centiiv_va_error' => $err]);
            $this->whatsapp->sendMessage(
                $from,
                "❌ Could not open a Naira virtual account for this payout.\n\n{$err}\n\nTry again shortly or contact support@usesendra.com"
            );

            return StepResult::complete(['action' => 'sell_bp_va_checkout_failed', 'pending_id' => $pendingId]);
        }

        $orderId = (string) ($created['centiiv_order_id'] ?? '');
        $bank = is_array($created['bank'] ?? null) ? $created['bank'] : null;
        $this->pendingTx->mergeMeta($pendingId, array_merge([
            'centiiv_order_id' => $orderId,
            'centiiv_va_pay_ngn' => $payNgn,
            'boundlesspay_ngn_amount' => $ngnOnBp,
            'boundlesspay_transfer_ngn' => $transferNgn,
            'boundlesspay_xof_amount' => $xof,
            'awaiting_centiiv_va_deposit' => true,
            'virtual_bank' => $bank,
        ], is_array($created['meta'] ?? null) ? $created['meta'] : []));

        $payFmt = number_format($payNgn, 2, '.', ',');
        $xofFmt = number_format($xof, 0, '.', ',');
        if (!is_array($bank) || trim((string) ($bank['account_number'] ?? '')) === '') {
            $this->whatsapp->sendMessage(
                $from,
                "✅ *MoMo funding order opened*\n\n"
                . "Order `{$orderId}`\n"
                . "Transfer *exactly ₦{$payFmt}* when bank details arrive.\n"
                . "After payment clears, we'll send *≈ {$xofFmt} XOF* to MoMo `{$acct}`.\n\n"
                . 'Type *cancel* to abort (unpaid sessions expire).'
            );

            return StepResult::complete([
                'action' => 'sell_bp_va_opened_no_bank',
                'pending_id' => $pendingId,
                'centiiv_order_id' => $orderId,
            ]);
        }

        $bankName = self::userFacingFundingBankName((string) ($bank['bank_name'] ?? ''));
        $acctName = trim((string) ($bank['account_name'] ?? ''));
        if ($acctName === '' || stripos($acctName, 'centiiv') !== false || stripos($acctName, 'boundless') !== false) {
            $acctName = 'UseSendra LTD';
        }
        $msg = "✅ *Fund MoMo payout*\n\n"
            . "Transfer *exactly ₦{$payFmt}* to this Sendra account:\n\n"
            . "Bank: *{$bankName}*\n"
            . 'Account: `' . (string) ($bank['account_number'] ?? '—') . "`\n"
            . "Name: *{$acctName}*\n\n"
            . "After payment clears, we'll send *≈ {$xofFmt} XOF* to MoMo `{$acct}`"
            . ($bankDisplay !== '' ? " (*{$bankDisplay}*)" : '') . ".\n\n"
            . 'Type *cancel* to abort (unpaid sessions expire).';
        $this->whatsapp->sendMessage($from, $msg);

        return StepResult::complete([
            'action' => 'sell_bp_va_funding_opened',
            'pending_id' => $pendingId,
            'centiiv_order_id' => $orderId,
        ]);
    }

    /**
     * @param array<string, mixed> $userRow
     * @param array<string, mixed> $ctx
     */
    private function queueOneClickPin(string $from, array $userRow, array $ctx): StepResult
    {
        if ($this->requireMigrationIfNeeded($from, $userRow)) {
            return StepResult::complete(['action' => 'migration_required']);
        }

        $asset = (string) ($ctx['asset'] ?? '');
        $amountStr = (string) ($ctx['crypto_amount'] ?? '');
        $acct = (string) ($ctx['account_number'] ?? '');
        $name = (string) ($ctx['account_name'] ?? '');
        $bankDisplay = (string) ($ctx['bank_name'] ?? '');

        $originUsdt = trim((string) ($_ENV['SENDRA_ONECLICK_APTOS_USDT_ASSET_ID'] ?? getenv('SENDRA_ONECLICK_APTOS_USDT_ASSET_ID') ?: 'nep141:aptos-88cb7619440a914fe6400149a12b443c3ac21d59.omft.near'));
        $originUsdc = trim((string) ($_ENV['SENDRA_ONECLICK_APTOS_USDC_ASSET_ID'] ?? getenv('SENDRA_ONECLICK_APTOS_USDC_ASSET_ID') ?: 'nep141:aptos-34ee497f210c5a511e8d5b53bc56d75b63612bb5.omft.near'));

        $usePasskey = AptosPasskeyUrls::shouldUsePasskeyForAptos($userRow);
        $refundAptos = (string) (AptosAddress::activeFromUser($userRow) ?? '');
        if ($refundAptos === '') {
            $this->whatsapp->sendMessage($from, '❌ Missing Aptos address on your account. Contact support.');

            return StepResult::complete(['action' => 'sell_no_wallet']);
        }

        $originAsset = $asset === 'USDC' ? $originUsdc : $originUsdt;
        $deadlineIso = gmdate('Y-m-d\TH:i:s\Z', time() + 50 * 60);
        $amountSmallest = SendraOneClickService::cryptoAmountToSmallestUnits($amountStr, 6);
        $oneClick = new SendraOneClickService();

        $prefetched = null;
        if (isset($ctx['oneclick_live_quote_data']) && is_array($ctx['oneclick_live_quote_data'])) {
            $prefetched = $ctx['oneclick_live_quote_data'];
        } elseif (isset($ctx['oneclick_dry_quote_data']) && is_array($ctx['oneclick_dry_quote_data'])) {
            $prefetched = $ctx['oneclick_dry_quote_data'];
        }

        if ($prefetched !== null) {
            $quoteDryRaw = $prefetched;
            $parsedDry = SendraOneClickService::parseQuoteResponse($quoteDryRaw);
        } else {
            $quoteBodyDry = SendraOneClickService::buildAptosToOfframpUsdcQuoteBody(
                $originAsset,
                $amountSmallest,
                SendraOfframpBridge::dryRecipient(),
                $refundAptos,
                $deadlineIso,
                true
            );
            $quoteDryRes = $oneClick->requestQuote($quoteBodyDry);
            if (!$quoteDryRes['success']) {
                $err = $quoteDryRes['error'] ?? '1Click dry quote failed';
                error_log("Sendra sell v2: 1Click dry quote failed {$from}: {$err} " . json_encode($quoteDryRes['data'] ?? null));
                $this->whatsapp->sendMessage(
                    $from,
                    "❌ Could not get a quote right now.\n\nTry again in a minute or contact support@usesendra.com"
                );

                return StepResult::stay(['action' => 'sell_oneclick_quote_failed']);
            }
            $quoteDryRaw = $quoteDryRes['data'];
            $parsedDry = SendraOneClickService::parseQuoteResponse($quoteDryRaw);
        }
        if ($parsedDry['correlation_id'] === null) {
            error_log('Sendra sell v2: 1Click dry quote missing correlation: ' . json_encode($quoteDryRaw));
            $this->whatsapp->sendMessage($from, '❌ Quote response incomplete. Please try again.');

            return StepResult::stay(['action' => 'sell_oneclick_quote_incomplete']);
        }

        $usdcDrySmallest = $parsedDry['amount_out'] ?? '0';
        $centiivUsdcAmount = SendraOfframpBridge::quotedUsdcOut($parsedDry);
        if ($centiivUsdcAmount <= 0) {
            $this->whatsapp->sendMessage($from, '❌ Invalid quoted USDC amount. Please try a different size.');

            return StepResult::stay(['action' => 'sell_oneclick_usdc_invalid']);
        }

        $pendingId = $this->pendingTx->create([
            'user_phone' => $from,
            'tx_type' => 'offramp_oneclick_centiiv',
            'amount' => $amountStr,
            'currency' => $asset,
            'recipient_address' => $refundAptos,
            'human_description' => json_encode(array_merge([
                'kind' => 'oneclick_centiiv_offramp',
                'aptos_v2' => true,
                'chain' => 'aptos',
                'origin_whatsapp_phone_id' => $this->whatsapp->getPhoneNumberId(),
                'centiiv_order_deferred' => true,
                'oneclick_correlation_id_dry' => $parsedDry['correlation_id'],
                'oneclick_dry_quote_data' => $quoteDryRaw,
                'centiiv_usdc_amount' => $centiivUsdcAmount,
                'usdc_dry_smallest' => $usdcDrySmallest,
                'fiat' => $ctx['fiat'] ?? 'NGN',
                'target_receive_ngn' => (float) ($ctx['target_receive_ngn'] ?? 0),
                'receive_ngn_display' => $ctx['receive_ngn_display'] ?? null,
                'sendra_quoted_receive_ngn' => (float) ($ctx['sendra_quoted_receive_ngn'] ?? 0),
                'account_name' => $name,
                'account_number' => $acct,
                'bank_name' => $ctx['bank_name'] ?? '',
                'bank_code' => $ctx['bank_code'] ?? '',
                'sell_ctx' => $this->sellCtxSnapshot($ctx),
                'need_oneclick_poll' => false,
                'needs_aptos_passkey_sign' => $usePasskey,
                'aptos_passkey_sign_kind' => $usePasskey ? 'offramp' : null,
                'aptos_sender_address' => $refundAptos,
            ], $this->boundlessPayPendingFields($ctx), $this->koraPendingFields($ctx)), JSON_UNESCAPED_UNICODE),
            'expires_at' => date('Y-m-d H:i:s', time() + 30 * 60),
        ]);

        $this->userModel->setPendingTransaction($from, $pendingId);

        $body = $this->buildPayoutConfirmBody($ctx, $name, $acct, $bankDisplay, $amountStr, $asset);
        if ($usePasskey) {
            error_log("Sendra sell v2: 1Click off-ramp passkey queued wa={$from} asset={$asset} amount={$amountStr}");

            return $this->sendAptosPasskeyConfirmPrompt(
                $from,
                $pendingId,
                $body,
                'sell_passkey_queued_oneclick'
            );
        }

        error_log("Sendra sell v2: 1Click off-ramp PIN queued wa={$from} asset={$asset} amount={$amountStr}");
        $this->sendPinConfirmPrompt($from, $pendingId, $body);

        return StepResult::complete([
            'action' => 'sell_pin_queued_oneclick',
            'pending_id' => $pendingId,
        ]);
    }

    /**
     * @param array<string, mixed> $userRow
     * @param array<string, mixed> $ctx
     */
    private function queueStellarPin(string $from, array $userRow, array $ctx): StepResult
    {
        if ($this->requireMigrationIfNeeded($from, $userRow)) {
            return StepResult::complete(['action' => 'migration_required']);
        }

        $amountStr = (string) ($ctx['crypto_amount'] ?? '');
        $asset = strtoupper((string) ($ctx['asset'] ?? 'USDC'));
        $name = (string) ($ctx['account_name'] ?? '');
        $acct = (string) ($ctx['account_number'] ?? '');
        $bankDisplay = (string) ($ctx['bank_name'] ?? '');
        $usePasskey = StellarPasskeyUrls::shouldUsePasskeyForStellar($userRow);
        $senderAddr = (string) (StellarAddress::activeFromUser($userRow) ?? '');
        $sellCtx = $this->sellCtxSnapshot($ctx);
        $usePool = SendraCentiivRampService::isExactNgnIntermediarySell([], $sellCtx);
        $target = (float) ($ctx['target_receive_ngn'] ?? 0);

        $pendingId = $this->pendingTx->create([
            'user_phone' => $from,
            'tx_type' => 'offramp_stellar_centiiv',
            'amount' => $amountStr,
            'currency' => $asset,
            'recipient_address' => $senderAddr,
            'human_description' => json_encode(array_merge([
                'kind' => 'stellar_centiiv_offramp',
                'aptos_v2' => true,
                'chain' => 'stellar',
                'origin_whatsapp_phone_id' => $this->whatsapp->getPhoneNumberId(),
                'fiat' => $ctx['fiat'] ?? 'NGN',
                'asset' => $asset,
                'crypto_amount' => $amountStr,
                'sendra_ledger_asset' => $asset,
                'sendra_ledger_amount' => $amountStr,
                'target_receive_ngn' => $target,
                'receive_ngn_display' => $ctx['receive_ngn_display'] ?? null,
                'sendra_quoted_receive_ngn' => (float) ($ctx['sendra_quoted_receive_ngn'] ?? 0),
                'sendra_intermediary_payout' => ($usePool || in_array((string) ($sellCtx['payout_rail'] ?? ''), ['boundlesspay', 'kora', 'korapay'], true)) ? '1' : '0',
                'sendra_requested_ngn' => $usePool
                    ? (string) round($target, 2)
                    : (string) ($sellCtx['kora_ngn_amount'] ?? $sellCtx['boundlesspay_ngn_amount'] ?? $sellCtx['sendra_requested_ngn'] ?? ''),
                'account_name' => $name,
                'account_number' => $acct,
                'bank_name' => $bankDisplay,
                'bank_code' => $ctx['bank_code'] ?? '',
                'sell_ctx' => $sellCtx,
                'needs_stellar_passkey_sign' => $usePasskey,
                'stellar_passkey_sign_kind' => $usePasskey ? 'offramp' : null,
                'stellar_sender_address' => $senderAddr,
            ], $this->boundlessPayPendingFields($ctx), $this->koraPendingFields($ctx)), JSON_UNESCAPED_UNICODE),
            'expires_at' => date('Y-m-d H:i:s', time() + 30 * 60),
        ]);

        $this->userModel->setPendingTransaction($from, $pendingId);

        $body = $this->buildPayoutConfirmBody($ctx, $name, $acct, $bankDisplay, $amountStr, $asset);
        if ($usePasskey) {
            $row = $this->pendingTx->findById($pendingId);
            $expiresAt = $row ? strtotime((string) $row['expires_at']) : false;
            if ($expiresAt === false || $expiresAt <= 0) {
                $expiresAt = time() + 300;
            }
            $url = StellarPasskeyUrls::buildConfirmUrl($pendingId, $from, (int) $expiresAt);
            $this->whatsapp->sendCTAUrlButton(
                $from,
                $body . "\n\n" .
                    'Type *cancel* to abort.',
                'Authenticate',
                $url
            );

            return StepResult::complete([
                'action' => 'sell_passkey_queued_stellar',
                'pending_id' => $pendingId,
            ]);
        }

        $this->sendPinConfirmPrompt($from, $pendingId, $body);

        return StepResult::complete([
            'action' => 'sell_pin_queued_stellar',
            'pending_id' => $pendingId,
        ]);
    }

    /**
     * @param array<string, mixed> $userRow
     * @param array<string, mixed> $ctx
     */
    private function queueArcPin(string $from, array $userRow, array $ctx): StepResult
    {
        if ($this->requireMigrationIfNeeded($from, $userRow)) {
            return StepResult::complete(['action' => 'migration_required']);
        }

        $amountStr = (string) ($ctx['crypto_amount'] ?? '');
        $asset = 'USDC';
        $name = (string) ($ctx['account_name'] ?? '');
        $acct = (string) ($ctx['account_number'] ?? '');
        $bankDisplay = (string) ($ctx['bank_name'] ?? '');
        $usePasskey = ArcPasskeyUrls::shouldUsePasskeyForArc($userRow);
        $senderAddr = (string) (ArcAddress::activeFromUser($userRow) ?? '');
        $sellCtx = $this->sellCtxSnapshot($ctx);
        $usePool = SendraCentiivRampService::isExactNgnIntermediarySell([], $sellCtx);
        $target = (float) ($ctx['target_receive_ngn'] ?? 0);

        $afford = ArcGasFee::assertCanSend($userRow, $amountStr, null);
        $arcFeeEstimate = is_array($afford['estimate'] ?? null) ? $afford['estimate'] : null;
        if (empty($afford['ok'])) {
            $this->whatsapp->sendMessage(
                $from,
                '⚠️ ' . (string) ($afford['error'] ?? 'Not enough Arc USDC for amount + network fee.')
            );

            return StepResult::complete(['action' => 'sell_arc_insufficient_for_fee']);
        }
        $arcFeeLine = ArcGasFee::whatsappLine($arcFeeEstimate);

        $pendingId = $this->pendingTx->create([
            'user_phone' => $from,
            'tx_type' => 'offramp_arc_centiiv',
            'amount' => $amountStr,
            'currency' => $asset,
            'recipient_address' => $senderAddr,
            'human_description' => json_encode(array_merge([
                'kind' => 'arc_centiiv_offramp',
                'aptos_v2' => true,
                'chain' => 'arc',
                'origin_whatsapp_phone_id' => $this->whatsapp->getPhoneNumberId(),
                'fiat' => $ctx['fiat'] ?? 'NGN',
                'asset' => $asset,
                'crypto_amount' => $amountStr,
                'sendra_ledger_asset' => $asset,
                'sendra_ledger_amount' => $amountStr,
                'target_receive_ngn' => $target,
                'receive_ngn_display' => $ctx['receive_ngn_display'] ?? null,
                'sendra_quoted_receive_ngn' => (float) ($ctx['sendra_quoted_receive_ngn'] ?? 0),
                'sendra_intermediary_payout' => ($usePool || in_array((string) ($sellCtx['payout_rail'] ?? ''), ['boundlesspay', 'kora', 'korapay'], true)) ? '1' : '0',
                'sendra_requested_ngn' => $usePool
                    ? (string) round($target, 2)
                    : (string) ($sellCtx['kora_ngn_amount'] ?? $sellCtx['boundlesspay_ngn_amount'] ?? $sellCtx['sendra_requested_ngn'] ?? ''),
                'account_name' => $name,
                'account_number' => $acct,
                'bank_name' => $bankDisplay,
                'bank_code' => $ctx['bank_code'] ?? '',
                'sell_ctx' => $sellCtx,
                'needs_arc_passkey_sign' => $usePasskey,
                'arc_passkey_sign_kind' => $usePasskey ? 'offramp' : null,
                'arc_sender_address' => $senderAddr,
                'arc_fee_estimate_usdc' => $arcFeeEstimate['estimated_usdc'] ?? null,
                'arc_fee_prefund_usdc' => $arcFeeEstimate['prefund_usdc'] ?? null,
                'arc_fee_first_send' => !empty($arcFeeEstimate['first_send']),
            ], $this->boundlessPayPendingFields($ctx), $this->koraPendingFields($ctx)), JSON_UNESCAPED_UNICODE),
            'expires_at' => date('Y-m-d H:i:s', time() + 30 * 60),
        ]);

        $this->userModel->setPendingTransaction($from, $pendingId);

        $body = $this->buildPayoutConfirmBody($ctx, $name, $acct, $bankDisplay, $amountStr, $asset);
        if ($arcFeeLine !== '') {
            $body .= "\n" . $arcFeeLine;
        }
        if ($usePasskey) {
            $row = $this->pendingTx->findById($pendingId);
            $expiresAt = $row ? strtotime((string) $row['expires_at']) : false;
            if ($expiresAt === false || $expiresAt <= 0) {
                $expiresAt = time() + 300;
            }
            $url = ArcPasskeyUrls::buildConfirmUrl($pendingId, $from, (int) $expiresAt);
            $this->whatsapp->sendCTAUrlButton(
                $from,
                $body . "\n\n" .
                    'Type *cancel* to abort.',
                'Authenticate',
                $url
            );

            return StepResult::complete([
                'action' => 'sell_passkey_queued_arc',
                'pending_id' => $pendingId,
            ]);
        }

        $this->sendPinConfirmPrompt($from, $pendingId, $body);

        return StepResult::complete([
            'action' => 'sell_pin_queued_arc',
            'pending_id' => $pendingId,
        ]);
    }

    /**
     * @param array<string, mixed> $userRow
     * @param array<string, mixed> $ctx
     */
    private function queueDayaPin(string $from, array $userRow, array $ctx): StepResult
    {
        if ($this->requireMigrationIfNeeded($from, $userRow)) {
            return StepResult::complete(['action' => 'migration_required']);
        }

        $amountStr = (string) ($ctx['crypto_amount'] ?? '');
        $asset = strtoupper((string) ($ctx['asset'] ?? 'USDC'));
        $name = (string) ($ctx['account_name'] ?? '');
        $acct = (string) ($ctx['account_number'] ?? '');
        $bankDisplay = (string) ($ctx['bank_name'] ?? '');
        $sellCtx = $this->sellCtxSnapshot($ctx);
        $rail = strtolower(trim((string) ($sellCtx['payout_rail'] ?? $ctx['payout_rail'] ?? '')));
        $isCorridor = in_array($rail, ['boundlesspay', 'kora', 'korapay'], true);
        $target = (float) ($ctx['target_receive_ngn'] ?? 0);
        // Kora/BoundlessPay MoMo must settle NGN to Sendra pool (not map MoMo as a Nigerian bank).
        $requestedNgn = (float) ($ctx['sendra_requested_ngn'] ?? $sellCtx['sendra_requested_ngn'] ?? 0);
        if ($requestedNgn <= 0) {
            $requestedNgn = (float) ($ctx['kora_ngn_amount'] ?? $sellCtx['kora_ngn_amount']
                ?? $ctx['boundlesspay_ngn_amount'] ?? $sellCtx['boundlesspay_ngn_amount'] ?? 0);
        }
        if ($requestedNgn <= 0 && !$isCorridor && $target > 0) {
            $requestedNgn = $target;
        }
        $usePool = SendraCentiivRampService::isIntermediaryNgnPayoutEnabled()
            && ($isCorridor || $requestedNgn > 0);
        $usePasskey = AptosPasskeyUrls::shouldUsePasskeyForAptos($userRow);
        $senderAddr = (string) (AptosAddress::activeFromUser($userRow) ?? '');

        $pendingId = $this->pendingTx->create([
            'user_phone' => $from,
            'tx_type' => 'offramp_daya_aptos',
            'amount' => $amountStr,
            'currency' => $asset,
            'recipient_address' => $senderAddr,
            'human_description' => json_encode(array_merge([
                'kind' => 'daya_aptos_offramp',
                'aptos_v2' => true,
                'chain' => 'aptos',
                'origin_whatsapp_phone_id' => $this->whatsapp->getPhoneNumberId(),
                'fiat' => $ctx['fiat'] ?? 'NGN',
                'asset' => $asset,
                'crypto_amount' => $amountStr,
                'target_receive_ngn' => $target,
                'receive_ngn_display' => $ctx['receive_ngn_display'] ?? null,
                'sendra_quoted_receive_ngn' => (float) ($ctx['sendra_quoted_receive_ngn'] ?? 0),
                'sendra_intermediary_payout' => $usePool ? '1' : '0',
                'sendra_requested_ngn' => $usePool && $requestedNgn > 0
                    ? (string) round($requestedNgn, 2)
                    : ($usePool ? (string) round($target, 2) : ''),
                'account_name' => $name,
                'account_number' => $acct,
                'bank_name' => $bankDisplay,
                'bank_code' => (string) ($ctx['bank_code'] ?? ''),
                'daya_bank_code' => (string) ($ctx['daya_bank_code'] ?? ''),
                'sendra_user_account_number' => $acct,
                'sendra_user_bank_code' => (string) ($ctx['bank_code'] ?? ''),
                'sendra_user_account_name' => $name,
                'sendra_user_bank_name' => $bankDisplay,
                'sendra_ledger_asset' => $asset,
                'sendra_ledger_amount' => $amountStr,
                'sell_ctx' => $sellCtx,
                'needs_aptos_passkey_sign' => $usePasskey,
                'aptos_passkey_sign_kind' => $usePasskey ? 'offramp' : null,
                'aptos_sender_address' => $senderAddr,
            ], $this->boundlessPayPendingFields($ctx), $this->koraPendingFields($ctx)), JSON_UNESCAPED_UNICODE),
            'expires_at' => date('Y-m-d H:i:s', time() + 30 * 60),
        ]);

        $this->userModel->setPendingTransaction($from, $pendingId);
        $body = $this->buildPayoutConfirmBody($ctx, $name, $acct, $bankDisplay, $amountStr, $asset);
        if ($usePasskey) {
            return $this->sendAptosPasskeyConfirmPrompt(
                $from,
                $pendingId,
                $body,
                'sell_passkey_queued_daya'
            );
        }

        $this->sendPinConfirmPrompt($from, $pendingId, $body);

        return StepResult::complete([
            'action' => 'sell_pin_queued_daya',
            'pending_id' => $pendingId,
        ]);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function attachDayaBankCode(array &$ctx): void
    {
        if (!empty($ctx['daya_bank_code'])) {
            return;
        }
        $name = trim((string) ($ctx['bank_name'] ?? ''));
        if ($name === '') {
            return;
        }
        $code = (new \App\Services\SendraDayaAptosService())->mapNameToDayaCode($name);
        if ($code !== null) {
            $ctx['daya_bank_code'] = $code;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function stateToSellCtx(StepContext $ctx): array
    {
        return [
            'fiat' => (string) $ctx->stateValue('fiat', 'NGN'),
            'crypto_amount' => (string) $ctx->stateValue('crypto_amount', ''),
            'asset' => (string) $ctx->stateValue('asset', ''),
            'wallet_chain' => (string) $ctx->stateValue('wallet_chain', 'aptos'),
            'bank_code' => (string) $ctx->stateValue('bank_code', ''),
            'bank_name' => (string) $ctx->stateValue('bank_name', ''),
            'preset_account' => (string) $ctx->stateValue('preset_account', ''),
            'preset_bank_guess' => (string) $ctx->stateValue('preset_bank_guess', ''),
            'xof_country' => (string) $ctx->stateValue('xof_country', ''),
            'xof_mode' => (string) $ctx->stateValue('xof_mode', ''),
            'payout_rail' => (string) $ctx->stateValue('payout_rail', ''),
            'target_receive_ngn' => (float) $ctx->stateValue('target_receive_ngn', 0),
        ];
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private function sellCtxSnapshot(array $ctx): array
    {
        $snapshot = [
            'fiat' => (string) ($ctx['fiat'] ?? 'NGN'),
            'account_number' => (string) ($ctx['account_number'] ?? ''),
            'bank_code' => (string) ($ctx['bank_code'] ?? ''),
            'account_name' => (string) ($ctx['account_name'] ?? ''),
            'bank_name' => (string) ($ctx['bank_name'] ?? ''),
            'centiiv_verify_data' => isset($ctx['centiiv_verify_data']) && is_array($ctx['centiiv_verify_data'])
                ? $ctx['centiiv_verify_data'] : null,
            'centiiv_banks_raw_row' => isset($ctx['centiiv_banks_raw_row']) && is_array($ctx['centiiv_banks_raw_row'])
                ? $ctx['centiiv_banks_raw_row'] : null,
            'target_receive_ngn' => (float) ($ctx['target_receive_ngn'] ?? 0),
            'receive_ngn_display' => (string) ($ctx['receive_ngn_display'] ?? ''),
            'sendra_quoted_receive_ngn' => (float) ($ctx['sendra_quoted_receive_ngn'] ?? 0),
            'send_naira_quick' => !empty($ctx['send_naira_quick']),
            'asset' => (string) ($ctx['asset'] ?? ''),
            'crypto_amount' => (string) ($ctx['crypto_amount'] ?? ''),
            'wallet_chain' => (string) ($ctx['wallet_chain'] ?? 'aptos'),
            'daya_bank_code' => (string) ($ctx['daya_bank_code'] ?? ''),
            'ramp' => (string) ($ctx['ramp'] ?? ''),
            'xof_country' => (string) ($ctx['xof_country'] ?? ''),
            'dest_country' => (string) ($ctx['dest_country'] ?? $ctx['xof_country'] ?? ''),
            'xof_mode' => (string) ($ctx['xof_mode'] ?? ''),
            'payout_rail' => (string) ($ctx['payout_rail'] ?? ''),
            'boundlesspay_quote_id' => (string) ($ctx['boundlesspay_quote_id'] ?? ''),
            'boundlesspay_ngn_amount' => (float) ($ctx['boundlesspay_ngn_amount'] ?? 0),
            'boundlesspay_transfer_ngn' => (float) ($ctx['boundlesspay_transfer_ngn'] ?? 0),
            'boundlesspay_fee_ngn' => (float) ($ctx['boundlesspay_fee_ngn'] ?? 0),
            'boundlesspay_rate' => (float) ($ctx['boundlesspay_rate'] ?? 0),
            'boundlesspay_xof_amount' => (float) ($ctx['boundlesspay_xof_amount'] ?? 0),
            'boundlesspay_deposit_fee_ngn' => (float) ($ctx['boundlesspay_deposit_fee_ngn'] ?? 0),
            'boundlesspay_sendra_fee_ngn' => (float) ($ctx['boundlesspay_sendra_fee_ngn'] ?? 0),
            'boundlesspay_centiiv_disburse_fee_ngn' => (float) ($ctx['boundlesspay_centiiv_disburse_fee_ngn'] ?? 0),
            'funding_rail' => (string) ($ctx['funding_rail'] ?? ''),
            'kora_operator_slug' => (string) ($ctx['kora_operator_slug'] ?? ''),
            'kora_dest_currency' => (string) ($ctx['kora_dest_currency'] ?? ''),
            'kora_payout_type' => (string) ($ctx['kora_payout_type'] ?? ''),
            'kora_bank_code' => (string) ($ctx['kora_bank_code'] ?? ''),
            'kora_bank_slug' => (string) ($ctx['kora_bank_slug'] ?? ''),
            'kora_ngn_amount' => (float) ($ctx['kora_ngn_amount'] ?? 0),
            'kora_transfer_ngn' => (float) ($ctx['kora_transfer_ngn'] ?? 0),
            'kora_dest_amount' => (float) ($ctx['kora_dest_amount'] ?? 0),
            'kora_rate' => (float) ($ctx['kora_rate'] ?? 0),
            'kora_rate_reference' => (string) ($ctx['kora_rate_reference'] ?? ''),
            'centiiv_va_pay_ngn' => (float) ($ctx['centiiv_va_pay_ngn'] ?? 0),
            'kora_deposit_fee_ngn' => (float) ($ctx['kora_deposit_fee_ngn'] ?? 0),
            'kora_sendra_fee_ngn' => (float) ($ctx['kora_sendra_fee_ngn'] ?? 0),
            'kora_centiiv_disburse_fee_ngn' => (float) ($ctx['kora_centiiv_disburse_fee_ngn'] ?? 0),
            'sendra_intermediary_payout' => (string) ($ctx['sendra_intermediary_payout'] ?? ''),
            'sendra_requested_ngn' => (string) ($ctx['sendra_requested_ngn'] ?? ''),
        ];
        // BoundlessPay XOF: wallet USDC→NGN pool or Centiiv VA → BoundlessPay NGN wallet.
        $boundlessXof = strtolower((string) ($snapshot['payout_rail'] ?? '')) === 'boundlesspay'
            || (
                strtoupper((string) ($snapshot['fiat'] ?? '')) === 'XOF'
                && SendraBoundlessPayRampService::isXofRail()
            );
        if ($boundlessXof) {
            $snapshot['payout_rail'] = 'boundlesspay';
            $funding = strtolower(trim((string) ($snapshot['funding_rail'] ?? '')));
            if ($funding !== 'centiiv_va' && $funding !== 'boundlesspay_wallet' && $funding !== 'boundlesspay_va') {
                $funding = ((float) ($snapshot['crypto_amount'] ?? 0) >= 0.01) ? 'boundlesspay_wallet' : 'centiiv_va';
            }
            $snapshot['funding_rail'] = $funding;
            $snapshot['sendra_intermediary_payout'] = '1';
        } elseif (SendraCentiivRampService::isExactNgnIntermediarySell([], $snapshot)) {
            $snapshot['sendra_intermediary_payout'] = '1';
            $snapshot['sendra_resolved_requested_ngn'] = SendraCentiivRampService::resolveIntermediaryRequestedNgnFromPendingMeta(
                [],
                $snapshot
            );
        } else {
            $snapshot['sendra_intermediary_payout'] = '0';
        }

        return $snapshot;
    }

    /**
     * Top-level pending meta keys for BoundlessPay XOF correlation / webhook lookup.
     *
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    /** Hide partner brand names in WhatsApp funding instructions. */
    private static function userFacingFundingBankName(string $bankName): string
    {
        $bankName = trim($bankName);
        if ($bankName === '' || stripos($bankName, 'boundless') !== false) {
            return 'Naira virtual account';
        }

        return $bankName;
    }

    private function boundlessPayPendingFields(array $ctx): array
    {
        $rail = strtolower(trim((string) ($ctx['payout_rail'] ?? '')));
        $fiat = strtoupper(trim((string) ($ctx['fiat'] ?? '')));
        if ($rail === 'kora' || $rail === 'korapay') {
            return [];
        }
        if ($rail !== 'boundlesspay' && !($fiat === 'XOF' && \App\Services\SendraBoundlessPayRampService::isXofRail())) {
            return [];
        }

        $funding = strtolower(trim((string) ($ctx['funding_rail'] ?? '')));
        if ($funding !== 'centiiv_va' && $funding !== 'boundlesspay_wallet' && $funding !== 'boundlesspay_va') {
            $funding = ((float) ($ctx['crypto_amount'] ?? 0) >= 0.01) ? 'boundlesspay_wallet' : 'centiiv_va';
        }

        return array_filter([
            'payout_rail' => 'boundlesspay',
            'funding_rail' => $funding,
            'xof_country' => (string) ($ctx['xof_country'] ?? ''),
            'boundlesspay_quote_id' => (string) ($ctx['boundlesspay_quote_id'] ?? ''),
            'boundlesspay_ngn_amount' => (float) ($ctx['boundlesspay_ngn_amount'] ?? 0) ?: null,
            'boundlesspay_transfer_ngn' => (float) ($ctx['boundlesspay_transfer_ngn'] ?? 0) ?: null,
            'centiiv_va_pay_ngn' => (float) ($ctx['centiiv_va_pay_ngn'] ?? 0) ?: null,
            'sendra_intermediary_payout' => '1',
            'sendra_requested_ngn' => (string) ($ctx['sendra_requested_ngn'] ?? '')
                ?: ((float) ($ctx['boundlesspay_ngn_amount'] ?? 0) > 0
                    ? (string) round((float) $ctx['boundlesspay_ngn_amount'], 2)
                    : null),
            'boundlesspay_fee_ngn' => (float) ($ctx['boundlesspay_fee_ngn'] ?? 0) ?: null,
            'boundlesspay_rate' => (float) ($ctx['boundlesspay_rate'] ?? 0) ?: null,
            'boundlesspay_xof_amount' => (float) ($ctx['boundlesspay_xof_amount'] ?? 0) ?: null,
        ], static fn ($v) => $v !== null && $v !== '' && $v !== 0 && $v !== 0.0);
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private function koraPendingFields(array $ctx): array
    {
        $rail = strtolower(trim((string) ($ctx['payout_rail'] ?? '')));
        if ($rail !== 'kora' && $rail !== 'korapay') {
            return [];
        }

        $funding = strtolower(trim((string) ($ctx['funding_rail'] ?? 'kora_wallet')));
        if ($funding !== 'centiiv_va' && $funding !== 'kora_wallet') {
            $funding = 'kora_wallet';
        }

        return array_filter([
            'payout_rail' => 'kora',
            'funding_rail' => $funding,
            'dest_country' => (string) ($ctx['dest_country'] ?? $ctx['xof_country'] ?? ''),
            'xof_country' => (string) ($ctx['xof_country'] ?? $ctx['dest_country'] ?? ''),
            'kora_operator_slug' => (string) ($ctx['kora_operator_slug'] ?? ''),
            'kora_dest_currency' => (string) ($ctx['kora_dest_currency'] ?? $ctx['fiat'] ?? ''),
            'kora_payout_type' => (string) ($ctx['kora_payout_type'] ?? '') ?: null,
            'kora_bank_code' => (string) ($ctx['kora_bank_code'] ?? $ctx['bank_code'] ?? '') ?: null,
            'kora_bank_slug' => (string) ($ctx['kora_bank_slug'] ?? '') ?: null,
            'kora_ngn_amount' => (float) ($ctx['kora_ngn_amount'] ?? 0) ?: null,
            'kora_transfer_ngn' => (float) ($ctx['kora_transfer_ngn'] ?? 0) ?: null,
            'kora_dest_amount' => (float) ($ctx['kora_dest_amount'] ?? 0) ?: null,
            'kora_dest_gross' => (float) ($ctx['kora_dest_gross'] ?? 0) ?: null,
            'kora_payout_fee_dest' => (float) ($ctx['kora_payout_fee_dest'] ?? 0) ?: null,
            'kora_rate' => (float) ($ctx['kora_rate'] ?? 0) ?: null,
            'kora_rate_reference' => (string) ($ctx['kora_rate_reference'] ?? '') ?: null,
            'kora_deposit_fee_ngn' => (float) ($ctx['kora_deposit_fee_ngn'] ?? 0) ?: null,
            'kora_sendra_fee_ngn' => (float) ($ctx['kora_sendra_fee_ngn'] ?? 0) ?: null,
            'kora_centiiv_disburse_fee_ngn' => (float) ($ctx['kora_centiiv_disburse_fee_ngn'] ?? 0) ?: null,
            'centiiv_va_pay_ngn' => (float) ($ctx['centiiv_va_pay_ngn'] ?? 0) ?: null,
            'sendra_intermediary_payout' => '1',
            'sendra_requested_ngn' => (string) ($ctx['sendra_requested_ngn'] ?? '')
                ?: ((float) ($ctx['kora_ngn_amount'] ?? 0) > 0 ? (string) round((float) $ctx['kora_ngn_amount'], 2) : null),
        ], static fn ($v) => $v !== null && $v !== '' && $v !== 0 && $v !== 0.0);
    }

    /**
     * Apply recipient-exact Kora quote fields onto sell context.
     *
     * @param array<string, mixed> $sellCtx
     * @param array<string, mixed> $quote from SendraKoraRampService::buildUserPayQuote
     */
    private function applyKoraUserPayQuoteToSellCtx(array &$sellCtx, array $quote, float $targetDest, bool $isBank): void
    {
        $destCcy = strtoupper((string) ($quote['dest_currency'] ?? $sellCtx['kora_dest_currency'] ?? $sellCtx['fiat'] ?? ''));
        $sym = KoraCorridorCatalog::currencySymbol($destCcy !== '' ? $destCcy : 'GHS');
        $payoutFee = (float) ($quote['kora_payout_fee_dest'] ?? 0);
        $label = $isBank ? ($destCcy . ' bank') : 'MoMo';

        $sellCtx['kora_ngn_amount'] = (float) ($quote['ngn_on_kora'] ?? 0);
        $sellCtx['kora_transfer_ngn'] = (float) ($quote['transfer_to_kora_ngn'] ?? 0);
        $sellCtx['kora_dest_amount'] = $targetDest;
        $sellCtx['kora_dest_gross'] = (float) ($quote['dest_gross'] ?? $targetDest);
        $sellCtx['kora_payout_fee_dest'] = $payoutFee;
        $sellCtx['kora_rate'] = (float) ($quote['rate'] ?? 0);
        $sellCtx['kora_rate_reference'] = (string) ($quote['rate_reference'] ?? '');
        $sellCtx['kora_deposit_fee_ngn'] = (float) ($quote['deposit_fee_ngn'] ?? 0);
        $sellCtx['kora_sendra_fee_ngn'] = (float) ($quote['sendra_fee_ngn'] ?? 0);
        $sellCtx['kora_centiiv_disburse_fee_ngn'] = (float) ($quote['centiiv_disburse_fee_ngn'] ?? 0);
        $sellCtx['target_receive_ngn'] = $targetDest;
        $sellCtx['sendra_quoted_receive_ngn'] = $targetDest;
        $sellCtx['receive_ngn_display'] = number_format($targetDest, $isBank ? 2 : 0, '.', ',');
        $sellCtx['sendra_requested_ngn'] = (string) round((float) $sellCtx['kora_ngn_amount'], 2);
        $sellCtx['sendra_intermediary_payout'] = '1';
        if ($payoutFee > 0) {
            $feeDisp = number_format($payoutFee, $isBank ? 2 : 0, '.', ',');
            $sellCtx['fee_hint'] = "Recipient gets {$sym}" . number_format($targetDest, $isBank ? 2 : 0, '.', ',')
                . " exact · {$sym}{$feeDisp} {$label} fee included in your pay-in";
        }
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function buildPayoutConfirmBody(
        array $ctx,
        string $name,
        string $acct,
        string $bankDisplay,
        string $amountStr,
        string $asset
    ): string {
        $fiat = strtoupper((string) ($ctx['fiat'] ?? 'NGN'));
        $sym = SendraCentiivRampService::currencySymbol($fiat);
        $rail = strtolower(trim((string) ($ctx['payout_rail'] ?? '')));
        $isKora = $rail === 'kora' || $rail === 'korapay';
        $feeLine = '';
        if ($isKora && (float) ($ctx['kora_payout_fee_dest'] ?? 0) > 0) {
            $feeDisp = number_format((float) $ctx['kora_payout_fee_dest'], strtoupper($fiat) === 'GHS' || strtoupper($fiat) === 'ZAR' ? 2 : 0, '.', ',');
            $feeLine = "\n_{$sym}{$feeDisp} payout fee included in what you fund_";
        }

        if (!empty($ctx['send_naira_quick']) || ((float) ($ctx['target_receive_ngn'] ?? 0)) >= 100 || $isKora) {
            $recvNgn = (string) ($ctx['receive_ngn_display'] ?? '—');
            $exact = $isKora ? '' : '≈ ';

            return "🔐 *Confirm payout*\n\n"
                . "*{$exact}{$sym}{$recvNgn}* to recipient:\n*{$name}*\n`{$acct}` · *{$bankDisplay}*{$feeLine}\n\n"
                . "Wallet debit: *{$amountStr} {$asset}*";
        }

        $rateLine = !empty($ctx['rate_display'])
            ? ("📊 *Official Sendra rate:* {$ctx['rate_display']}\n\n")
            : '';
        $est = (string) ($ctx['receive_ngn_display'] ?? '—');

        return "🔐 *Confirm payout*\n\n"
            . $rateLine
            . "Recipient gets *{$sym}{$est}*, paid directly to:\n"
            . "*{$name}*\n`{$acct}` · *{$bankDisplay}*{$feeLine}\n\n"
            . "Wallet debit: *{$amountStr} {$asset}*";
    }


    private function requireMigrationIfNeeded(string $from, array $user): bool
    {
        return CustodialMigration::interceptIfNeeded($this->whatsapp, $this->userModel, $this->pendingTx, $from, $user);
    }

    private function sendPinConfirmPrompt(string $from, string $pendingId, string $bodyText): void
    {
        $row = $this->pendingTx->findById($pendingId);
        $expiresAt = $row ? strtotime((string) $row['expires_at']) : false;
        if ($expiresAt === false || $expiresAt <= 0) {
            $expiresAt = time() + 300;
        }

        $url = V2PinConfirmUrls::buildConfirmUrl($pendingId, $from, (int) $expiresAt);

        $this->whatsapp->sendCTAUrlButton(
            $from,
            $bodyText . "\n\n" .
                "🔐 Tap *Enter PIN* below to confirm securely.\n\n" .
                'Type *cancel* to abort.',
            'Enter PIN',
            $url
        );
    }

    private function sendAptosPasskeyConfirmPrompt(
        string $from,
        string $pendingId,
        string $bodyText,
        string $action
    ): StepResult {
        $row = $this->pendingTx->findById($pendingId);
        $expiresAt = $row ? strtotime((string) $row['expires_at']) : false;
        if ($expiresAt === false || $expiresAt <= 0) {
            $expiresAt = time() + 300;
        }
        $url = AptosPasskeyUrls::buildConfirmUrl($pendingId, $from, (int) $expiresAt);
        $this->whatsapp->sendCTAUrlButton(
            $from,
            $bodyText . "\n\n" .
                'Type *cancel* to abort.',
            'Authenticate',
            $url
        );

        return StepResult::complete([
            'action' => $action,
            'pending_id' => $pendingId,
        ]);
    }

    /**
     * @param array<string, mixed> $sellCtx
     */
    private static function receiveNgnFromSellCtx(array $sellCtx): float
    {
        foreach (['sendra_quoted_receive_ngn', 'target_receive_ngn'] as $key) {
            $v = (float) ($sellCtx[$key] ?? 0);
            if ($v > 0) {
                return $v;
            }
        }

        $display = (string) ($sellCtx['receive_ngn_display'] ?? '');
        $digits = preg_replace('/[^\d.]/', '', str_replace(',', '', $display)) ?? '';

        return $digits !== '' ? (float) $digits : 0.0;
    }
}
