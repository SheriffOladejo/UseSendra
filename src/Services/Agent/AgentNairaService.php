<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Services\SendraCentiivRampService;
use App\Services\SendraKycService;
use AptosV2\Services\NairaSizing;
use AptosV2\Support\StellarAddress;
use AptosV2\Support\StellarBalanceService;
use AptosV2\Support\StellarStable;
use PDO;

/**
 * Quote and verify a Nigerian naira bank payout for an agent intent.
 * No WhatsApp side effects.
 */
final class AgentNairaService
{
    public function __construct(
        private PDO $db,
        private StellarBalanceService $balances = new StellarBalanceService(),
    ) {
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public function quote(array $user, string $amountNgn, string $account, string $bankGuess, string $asset = 'USDC'): array
    {
        $account = preg_replace('/\D+/', '', $account) ?? '';
        if (!preg_match('/^\d{10}$/', $account)) {
            throw new \InvalidArgumentException('account must be a 10-digit Nigerian account number');
        }
        $bankGuess = trim($bankGuess);
        if ($bankGuess === '') {
            throw new \InvalidArgumentException('bank is required');
        }

        $asset = StellarStable::display($asset);
        if (!in_array($asset, ['USDC', 'USDT'], true)) {
            throw new \InvalidArgumentException('currency must be USDC or USDT');
        }

        $this->assertKyc($user, (float) $amountNgn);
        $bank = $this->resolveAndVerify($account, $bankGuess);

        $sender = StellarAddress::activeFromUser($user);
        if ($sender === null || $sender === '') {
            throw new \InvalidArgumentException('Owner has no Stellar wallet');
        }
        $balanceMap = $this->balances->fetch($sender);
        if ($balanceMap === null) {
            throw new \InvalidArgumentException('Could not read the owner Stellar balance');
        }
        $avail = (float) str_replace(',', '', (string) ($balanceMap[$asset] ?? '0'));

        $agg = new SendraCentiivRampService();
        $sized = NairaSizing::solveStellarDirect(
            $asset,
            $avail,
            (float) $amountNgn,
            $agg,
            NairaSizing::toleranceNgn(),
            'NGN'
        );
        if (!$sized->success) {
            $code = (string) ($sized->errorCode ?? 'rate_failed');
            $msg = trim((string) ($sized->userMessage ?? 'Could not price this naira payout'));
            $msg = trim(preg_replace('/^❌\s*/u', '', $msg) ?? $msg);
            $msg = str_replace('*', '', $msg);
            $msg = preg_replace("/\n+/", ' ', $msg) ?? $msg;
            if ($code === 'insufficient_balance') {
                throw new AgentPolicyException('insufficient_owner_balance', $msg);
            }
            throw new \InvalidArgumentException($msg !== '' ? $msg : 'Could not price this naira payout');
        }

        $data = NairaSizing::applyIntermediarySendNairaDisplay((float) $amountNgn, $sized->data, 'NGN');
        $crypto = AgentAmount::normalize($data['crypto_amount'] ?? null);
        if ($crypto === null) {
            throw new \InvalidArgumentException('Quoted crypto amount is invalid');
        }

        return [
            'amount_ngn' => $amountNgn,
            'account' => $account,
            'bank_guess' => $bankGuess,
            'bank_code' => $bank['bank_code'],
            'bank_name' => $bank['bank_name'],
            'account_name' => $bank['account_name'],
            'verify' => $bank['verify'],
            'banks_raw_row' => $bank['banks_raw_row'],
            'asset' => $asset,
            'crypto_amount' => $crypto,
            'available' => AgentAmount::display($avail),
            'sender' => $sender,
            'receive_ngn_display' => (string) ($data['receive_ngn_display'] ?? $amountNgn),
            'rate_hint' => $data['rate_hint'] ?? null,
            'fee_hint' => $data['fee_hint'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $user
     */
    private function assertKyc(array $user, float $amountNgn): void
    {
        $phone = (string) ($user['phone_number'] ?? '');
        $kyc = new SendraKycService();
        $spent = $phone !== '' ? $kyc->dailyNgnVolume($this->db, $phone) : 0.0;
        if ($kyc->canTransactNgn($user, $amountNgn, $spent)) {
            return;
        }

        throw new AgentPolicyException(
            'kyc_required',
            'This naira payout needs a higher KYC tier on the Sendra WhatsApp account'
        );
    }

    /**
     * @return array{
     *   bank_code: string,
     *   bank_name: string,
     *   account_name: string,
     *   verify: array<string, mixed>|null,
     *   banks_raw_row: array<string, mixed>|null
     * }
     */
    private function resolveAndVerify(string $account, string $bankGuess): array
    {
        $agg = new SendraCentiivRampService();
        $banksRes = $agg->getBanks();
        if (empty($banksRes['success'])) {
            throw new \InvalidArgumentException('Could not load bank list. Try again shortly.');
        }
        $banks = SendraCentiivRampService::normalizeBankList($banksRes['data'] ?? []);
        $code = SendraCentiivRampService::resolveBankCode($bankGuess, $banks);
        if ($code === null || $code === '') {
            throw new \InvalidArgumentException('Could not match bank ' . $bankGuess);
        }

        $verify = $agg->verifyBankAccount($code, $account);
        if (empty($verify['success'])) {
            $err = trim((string) ($verify['error'] ?? 'Bank verify failed'));
            throw new \InvalidArgumentException($err !== '' ? $err : 'Bank verify failed');
        }
        $vdata = is_array($verify['data'] ?? null) ? $verify['data'] : [];
        $accountName = $this->pickAccountName($vdata);
        if ($accountName === null || $accountName === '') {
            throw new \InvalidArgumentException('Could not resolve the account name');
        }

        $resolved = SendraCentiivRampService::resolvedBankFromVerifyEnvelope($vdata);
        if (is_array($resolved) && ($resolved['code'] ?? '') !== '') {
            $code = (string) $resolved['code'];
        }
        $bankName = is_array($resolved) && !empty($resolved['name'])
            ? (string) $resolved['name']
            : $bankGuess;
        $raw = SendraCentiivRampService::findRawBankRowInBanksResponse($banksRes['data'] ?? [], $code);

        return [
            'bank_code' => $code,
            'bank_name' => $bankName,
            'account_name' => $accountName,
            'verify' => $vdata,
            'banks_raw_row' => is_array($raw) ? $raw : null,
        ];
    }

    /**
     * @param array<string, mixed> $vdata
     */
    private function pickAccountName(array $vdata): ?string
    {
        $d = $vdata['data'] ?? $vdata;
        if (!is_array($d)) {
            $d = $vdata;
        }
        foreach (['accountName', 'account_name', 'accountHolderName', 'name'] as $k) {
            if (!empty($d[$k]) && is_string($d[$k])) {
                return $d[$k];
            }
        }

        return null;
    }
}
