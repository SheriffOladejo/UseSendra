<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Sendra NGN ramp KYC tiers and transaction limits.
 *
 * Tier caps are both per-transaction and cumulative per calendar day (Africa/Lagos):
 * Tier 0 (free): below ₦50,000
 * Tier 1: ₦50,000 – ₦200,000 (NIN + full name)
 * Tier 2: ₦201,000 – ₦2,000,000 (Tier 1 + BVN + liveness)
 * Tier 3: ₦2,000,001 – ₦50,000,000 (Tier 2 + proof of address)
 */
final class SendraKycService
{
    public const TIER_FREE = 0;
    public const TIER_BVN = 1;
    public const TIER_NIN = 2;
    public const TIER_ADDRESS = 3;

    /** @var array<int, float> Max NGN per transaction / per day by tier. */
    private const TIER_MAX_NGN = [
        self::TIER_FREE => 49_999.0,
        self::TIER_BVN => 200_000.0,
        self::TIER_NIN => 2_000_000.0,
        self::TIER_ADDRESS => 50_000_000.0,
    ];

    /** @var array<int, float> Min NGN requiring that tier (inclusive). */
    private const TIER_MIN_NGN = [
        self::TIER_BVN => 50_000.0,
        self::TIER_NIN => 201_000.0,
        self::TIER_ADDRESS => 2_000_001.0,
    ];

    /**
     * @param array<string, mixed> $userRow
     */
    public function getUserTier(array $userRow): int
    {
        $explicit = isset($userRow['kyc_tier']) ? (int) $userRow['kyc_tier'] : null;
        if ($explicit !== null && $explicit >= self::TIER_ADDRESS) {
            return self::TIER_ADDRESS;
        }

        if ($this->hasTier3($userRow)) {
            return self::TIER_ADDRESS;
        }
        if ($this->hasTier2($userRow)) {
            return self::TIER_NIN;
        }
        if ($this->hasTier1($userRow)) {
            return self::TIER_BVN;
        }

        return self::TIER_FREE;
    }

    public function maxNgnForTier(int $tier): float
    {
        $tier = max(self::TIER_FREE, min(self::TIER_ADDRESS, $tier));

        return self::TIER_MAX_NGN[$tier];
    }

    public function requiredTierForAmount(float $ngnAmount): int
    {
        if ($ngnAmount >= self::TIER_MIN_NGN[self::TIER_ADDRESS]) {
            return self::TIER_ADDRESS;
        }
        if ($ngnAmount >= self::TIER_MIN_NGN[self::TIER_NIN]) {
            return self::TIER_NIN;
        }
        if ($ngnAmount >= self::TIER_MIN_NGN[self::TIER_BVN]) {
            return self::TIER_BVN;
        }

        return self::TIER_FREE;
    }

    /**
     * Confirmed + in-flight NGN buy/sell volume since midnight Africa/Lagos.
     */
    public function dailyNgnVolume(PDO $db, string $phone): float
    {
        $phone = preg_replace('/\D+/', '', trim($phone)) ?? '';
        if ($phone === '') {
            return 0.0;
        }

        $start = (new \DateTimeImmutable('now', new \DateTimeZone('Africa/Lagos')))
            ->setTime(0, 0, 0)
            ->setTimezone(new \DateTimeZone(date_default_timezone_get() ?: 'UTC'))
            ->format('Y-m-d H:i:s');

        try {
            $stmt = $db->prepare(
                "SELECT human_description, amount, currency, tx_type
                 FROM pending_transactions
                 WHERE user_phone = :phone
                   AND status IN ('pending', 'confirmed')
                   AND created_at >= :start
                   AND tx_type NOT LIKE 'transfer%'
                   AND tx_type NOT LIKE 'wallet_migration%'
                   AND (
                        tx_type LIKE '%onramp%'
                     OR tx_type LIKE '%offramp%'
                     OR tx_type LIKE '%deposit%'
                     OR tx_type LIKE '%ramp%'
                   )"
            );
            $stmt->execute(['phone' => $phone, 'start' => $start]);
        } catch (\Throwable $e) {
            error_log('SendraKyc dailyNgnVolume failed: ' . $e->getMessage());

            return 0.0;
        }

        $total = 0.0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $total += $this->ngnAmountFromPendingRow($row);
        }

        return round($total, 2);
    }

    /**
     * @param array<string, mixed> $userRow
     */
    public function canTransactNgn(array $userRow, float $ngnAmount, float $alreadySpentToday = 0.0): bool
    {
        if ($ngnAmount <= 0) {
            return true;
        }

        $max = $this->maxNgnForTier($this->getUserTier($userRow));
        $spent = max(0.0, $alreadySpentToday);

        return ($spent + $ngnAmount) <= $max;
    }

    /**
     * @param array<string, mixed> $userRow
     */
    public function nextTierToVerify(array $userRow): int
    {
        $current = $this->getUserTier($userRow);

        return min(self::TIER_ADDRESS, $current + 1);
    }

    public function tierLabel(int $tier): string
    {
        return match ($tier) {
            self::TIER_BVN => 'Tier 1',
            self::TIER_NIN => 'Tier 2',
            self::TIER_ADDRESS => 'Tier 3',
            default => 'Tier 0',
        };
    }

    public function tierUpgradePrompt(int $requiredTier): string
    {
        $tierName = $this->tierLabel($requiredTier);
        $maxAfter = number_format($this->maxNgnForTier($requiredTier), 0, '.', ',');

        $body = "To sell or buy above your current limit, you need to upgrade your tier by completing your KYC. "
            . "This allows us to provide you with the best service while remaining compliant.\n\n";

        $body .= "*{$tierName}*\n";
        $body .= 'Requirements: ' . $this->tierRequirementsText($requiredTier) . "\n";
        $body .= $this->tierBenefitsText($requiredTier);
        $body .= "\n\nWe only use your information for verification; we do not store your full BVN or NIN (last 4 digits only).\n";
        $body .= "For Tier 1, your NIN phone should match your Sendra WhatsApp number (or complete a live selfie if it does not).\n";
        $body .= "Would you like to start verification now?\n\n";
        $body .= "_After *{$tierName}* is approved you can transact up to ₦{$maxAfter} per day._";

        return $body;
    }

    public function tierApprovedMessage(int $tier): string
    {
        $label = $this->tierLabel($tier);
        $max = number_format($this->maxNgnForTier($tier), 0, '.', ',');

        return "━━━━━━━━━━━━━━━━━━━━\n"
            . "✅ Your *{$label}* verification is complete! You can now transact up to *₦{$max}* per day.";
    }

    public function tierRequirementsText(int $tier): string
    {
        return match ($tier) {
            self::TIER_BVN => 'NIN + Full Name',
            self::TIER_NIN => 'Tier 1 + BVN (+ liveness if not done at Tier 1)',
            self::TIER_ADDRESS => 'Tier 2 + Proof of Address',
            default => 'Wallet setup',
        };
    }

    private function tierBenefitsText(int $tier): string
    {
        $max = number_format($this->maxNgnForTier($tier), 0, '.', ',');
        $min = match ($tier) {
            self::TIER_BVN => '₦50,000',
            self::TIER_NIN => '₦201,000',
            self::TIER_ADDRESS => '₦2,000,001',
            default => '₦0',
        };

        return "- Naira deposits/withdrawals from {$min} to ₦{$max} per day (total).\n"
            . "- Unlimited USDC/USDT deposits/withdrawals\n"
            . '- Unlimited account balance.';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function ngnAmountFromPendingRow(array $row): float
    {
        $meta = [];
        $raw = $row['human_description'] ?? null;
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }

        $fiat = strtoupper(trim((string) ($meta['fiat'] ?? '')));
        $candidates = [
            $this->metaNumber($meta, 'pay_ngn'),
            $this->metaNumber($meta, 'instruct_ngn'),
            $this->metaNumber($meta, 'centiiv_va_pay_ngn'),
            $this->metaNumber($meta, 'boundlesspay_ngn_amount'),
            $this->metaNumber($meta, 'sendra_quoted_receive_ngn'),
            $this->metaNumber($meta, 'amount_ngn'),
        ];

        // target_receive_ngn is destination fiat for MoMo rails (GHS/XOF/…); only count when NGN.
        if ($fiat === '' || $fiat === 'NGN') {
            $candidates[] = $this->metaNumber($meta, 'target_receive_ngn');
        }

        if (strtoupper((string) ($row['currency'] ?? '')) === 'NGN') {
            $candidates[] = (float) ($row['amount'] ?? 0);
        }

        $ngn = 0.0;
        foreach ($candidates as $value) {
            if ($value > $ngn) {
                $ngn = $value;
            }
        }

        return $ngn > 0 ? $ngn : 0.0;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function metaNumber(array $meta, string $key): float
    {
        if (!isset($meta[$key]) || !is_numeric($meta[$key])) {
            return 0.0;
        }

        return max(0.0, (float) $meta[$key]);
    }

    /**
     * @param array<string, mixed> $userRow
     */
    private function hasTier1(array $userRow): bool
    {
        $tier = (int) ($userRow['kyc_tier'] ?? 0);
        if ($tier >= self::TIER_BVN) {
            return true;
        }

        $fullName = trim((string) ($userRow['kyc_full_name'] ?? ''));
        if ($fullName === '') {
            return !empty($userRow['kyc_verified']);
        }

        if (!empty($userRow['nin_last4']) || !empty($userRow['nin'])) {
            return true;
        }

        // Legacy: Tier 1 was BVN-only before liveness.
        return !empty($userRow['bvn_last4']) || !empty($userRow['bvn']);
    }

    /**
     * @param array<string, mixed> $userRow
     */
    private function hasTier2(array $userRow): bool
    {
        $tier = (int) ($userRow['kyc_tier'] ?? 0);
        if ($tier >= self::TIER_NIN) {
            return true;
        }

        if (empty($userRow['liveness_verified'])) {
            return false;
        }

        if (!$this->hasTier1($userRow)) {
            return false;
        }

        $hasNin = !empty($userRow['nin_last4']) || !empty($userRow['nin']);
        $hasBvn = !empty($userRow['bvn_last4']) || !empty($userRow['bvn']);

        return $hasNin && $hasBvn;
    }

    /**
     * @param array<string, mixed> $userRow
     */
    private function hasTier3(array $userRow): bool
    {
        $tier = (int) ($userRow['kyc_tier'] ?? 0);
        if ($tier >= self::TIER_ADDRESS) {
            return true;
        }

        return (!empty($userRow['address_verified']) || !empty($userRow['smiled_verified']))
            && $this->hasTier2($userRow);
    }
}
