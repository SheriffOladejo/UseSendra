<?php

declare(strict_types=1);

namespace App\Services;

use AptosV2\Persistence\PendingTransactionRepository;
use AptosV2\Support\XofCorridorCatalog;

/**
 * After NGN lands on BoundlessPay (Centiiv→BP wallet, or legacy checkout VA), create XOF MoMo.
 */
final class SendraBoundlessPayOrchestrator
{
    /**
     * Create XOF MoMo after BoundlessPay NGN float is funded.
     *
     * @param array<string, mixed> $pendingMeta
     * @param array<string, mixed> $fundingObject Deposit / checkout / Centiiv order object (optional)
     * @return array{success: bool, transfer_id?: string, reference?: string, error?: string, already?: bool, status?: string, destination_amount?: string}
     */
    public static function triggerXofPayoutAfterVaFunding(
        \PDO $db,
        string $pendingId,
        array $pendingMeta,
        array $fundingObject = [],
        ?float $receivedNgn = null
    ): array {
        if (!SendraBoundlessPayRampService::isConfigured() || !SendraBoundlessPayRampService::isXofRail()) {
            return ['success' => false, 'error' => 'BoundlessPay XOF rail not configured'];
        }

        $existingId = trim((string) ($pendingMeta['boundlesspay_transfer_id'] ?? ''));
        if ($existingId !== '') {
            return [
                'success' => true,
                'already' => true,
                'transfer_id' => $existingId,
                'reference' => (string) ($pendingMeta['boundlesspay_reference'] ?? ''),
            ];
        }

        $sellCtx = isset($pendingMeta['sell_ctx']) && is_array($pendingMeta['sell_ctx'])
            ? $pendingMeta['sell_ctx']
            : [];

        $phone = self::resolveMomoPhone($pendingMeta, $sellCtx);
        $country = self::resolveCountry($pendingMeta, $sellCtx, $phone);
        $institution = self::resolveInstitution($pendingMeta, $sellCtx, $country);
        $name = trim((string) (
            $pendingMeta['account_name']
            ?? $sellCtx['account_name']
            ?? $pendingMeta['sendra_user_account_name']
            ?? 'MoMo User'
        ));
        if ($name === '') {
            $name = 'MoMo User';
        }

        if ($phone === '' || $country === '' || $institution === '') {
            return [
                'success' => false,
                'error' => "Missing MoMo destination (phone={$phone} country={$country} institution={$institution})",
            ];
        }

        $quotedNgn = self::resolveQuotedNgn($pendingMeta, $sellCtx);
        $fundingRail = strtolower(trim((string) (
            $pendingMeta['funding_rail']
            ?? $sellCtx['funding_rail']
            ?? ''
        )));
        // Centiiv VA path: spend the NGN we just floated onto BoundlessPay (not user pay-in).
        if ($fundingRail === 'centiiv_va' || $fundingRail === 'centiiv') {
            if ($receivedNgn === null || $receivedNgn <= 0) {
                $receivedNgn = $quotedNgn;
            }
        } else {
            if ($receivedNgn === null || $receivedNgn <= 0) {
                $receivedNgn = self::resolveReceivedNgn($fundingObject);
            }
            if ($receivedNgn === null || $receivedNgn <= 0) {
                $receivedNgn = $quotedNgn;
            }
        }
        $ngnAmount = $receivedNgn > 0 ? $receivedNgn : $quotedNgn;
        if ($ngnAmount < 100) {
            return ['success' => false, 'error' => 'NGN amount too low for BoundlessPay transfer: ' . $ngnAmount];
        }

        $method = 'MobileMoney:XOF';
        $countryMeta = XofCorridorCatalog::countries()[$country] ?? null;
        if (is_array($countryMeta) && !empty($countryMeta['transfer_method'])) {
            $method = (string) $countryMeta['transfer_method'];
        }

        $quote = SendraBoundlessPayRampService::quoteXofTransfer(
            'NGN',
            $country,
            SendraBoundlessPayRampService::decimalAmount($ngnAmount),
            $method
        );
        if (empty($quote['success'])) {
            return ['success' => false, 'error' => (string) ($quote['error'] ?? 'BoundlessPay quote failed')];
        }

        $quoteId = (string) ($quote['quote_id'] ?? '');
        $idem = 'sendra-bp-xof-' . preg_replace('/[^a-zA-Z0-9_-]/', '', $pendingId);
        $created = SendraBoundlessPayRampService::createXofTransfer(
            'NGN',
            SendraBoundlessPayRampService::decimalAmount($ngnAmount),
            [
                'country' => $country,
                'phone' => $phone,
                'name' => $name,
                'institution' => $institution,
                'transfer_method' => $method,
            ],
            $quoteId !== '' ? $quoteId : null,
            $idem
        );

        if (empty($created['success'])) {
            return ['success' => false, 'error' => (string) ($created['error'] ?? 'BoundlessPay transfer failed'), 'raw' => $created['raw'] ?? null];
        }

        $transferId = (string) ($created['transfer_id'] ?? '');
        $reference = (string) ($created['reference'] ?? '');
        $resolvedFunding = $fundingRail !== '' ? $fundingRail : 'boundlesspay_va';
        $patch = array_filter([
            'payout_rail' => 'boundlesspay',
            'funding_rail' => $resolvedFunding,
            'awaiting_boundlesspay_deposit' => false,
            'awaiting_centiiv_va_deposit' => false,
            'boundlesspay_deposit_settled' => true,
            'boundlesspay_transfer_id' => $transferId !== '' ? $transferId : null,
            'boundlesspay_reference' => $reference !== '' ? $reference : null,
            'boundlesspay_status' => (string) ($created['status'] ?? 'created'),
            'boundlesspay_quote_id' => $quoteId !== '' ? $quoteId : null,
            'boundlesspay_ngn_amount' => $ngnAmount,
            'boundlesspay_xof_amount' => isset($created['destination_amount'])
                ? (float) $created['destination_amount']
                : (isset($quote['destination_amount']) ? (float) $quote['destination_amount'] : null),
            'boundlesspay_fee_ngn' => isset($created['fee']) ? (float) $created['fee'] : (isset($quote['fee']) ? (float) $quote['fee'] : null),
            'boundlesspay_rate' => isset($created['rate']) ? (float) $created['rate'] : (isset($quote['rate']) ? (float) $quote['rate'] : null),
            'boundlesspay_destination_currency' => 'XOF',
            'xof_country' => $country,
            'boundlesspay_triggered_at' => gmdate('c'),
            'boundlesspay_pending_id' => $pendingId,
            'boundlesspay_funding_deposit_id' => self::firstString($fundingObject, ['id', 'deposit_id']),
            'boundlesspay_funding_checkout_id' => self::firstString($fundingObject, ['checkout_id', 'checkout_session_id'])
                ?: (str_starts_with((string) ($fundingObject['id'] ?? ''), 'chk_') ? (string) $fundingObject['id'] : null),
        ], static fn ($v) => $v !== null && $v !== '');

        (new PendingTransactionRepository($db))->mergeMeta($pendingId, $patch);

        error_log(
            'BOUNDLESSPAY orchestrator: created transfer=' . $transferId
            . ' ref=' . $reference
            . ' pending=' . $pendingId
            . ' ngn=' . $ngnAmount
            . ' country=' . $country
            . ' funding=' . $resolvedFunding
        );

        return [
            'success' => true,
            'transfer_id' => $transferId,
            'reference' => $reference,
            'status' => (string) ($created['status'] ?? ''),
            'destination_amount' => (string) ($created['destination_amount'] ?? $quote['destination_amount'] ?? ''),
        ];
    }

    /**
     * After Centiiv VA deposit + Centiiv→BoundlessPay wallet float, create XOF MoMo.
     *
     * @param array<string, mixed> $pendingMeta
     * @param array<string, mixed> $centiivOrderData
     * @return array{success: bool, transfer_id?: string, reference?: string, error?: string, already?: bool, status?: string, destination_amount?: string}
     */
    public static function triggerXofPayoutAfterCentiivNgn(
        \PDO $db,
        string $pendingId,
        array $pendingMeta,
        array $centiivOrderData,
        ?float $receivedNgn = null
    ): array {
        $pendingMeta['funding_rail'] = 'centiiv_va';

        return self::triggerXofPayoutAfterVaFunding($db, $pendingId, $pendingMeta, $centiivOrderData, $receivedNgn);
    }

    /**
     * @param array<string, mixed> $obj
     */
    private static function resolveReceivedNgn(array $obj): ?float
    {
        foreach ([
            $obj['amount_paid'] ?? null,
            $obj['amount'] ?? null,
            $obj['settled_amount'] ?? null,
            $obj['credited_amount'] ?? null,
            $obj['paid_amount'] ?? null,
        ] as $cand) {
            if ($cand !== null && $cand !== '' && is_numeric($cand) && (float) $cand > 0) {
                return (float) $cand;
            }
        }
        // Checkout minor units (kobo) if present and amount string missing.
        if (isset($obj['paid_amount_minor']) && is_numeric($obj['paid_amount_minor'])) {
            $minor = (float) $obj['paid_amount_minor'];
            if ($minor > 0) {
                return round($minor / 100, 2);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $obj
     * @param list<string> $keys
     */
    private static function firstString(array $obj, array $keys): ?string
    {
        foreach ($keys as $k) {
            $v = trim((string) ($obj[$k] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $sellCtx
     */
    private static function resolveMomoPhone(array $meta, array $sellCtx): string
    {
        $raw = (string) (
            $meta['account_number']
            ?? $sellCtx['account_number']
            ?? $meta['sendra_user_account_number']
            ?? ''
        );
        $digits = preg_replace('/\D/', '', $raw) ?? '';
        if ($digits === '') {
            return '';
        }

        // Normalize trunk-zero after dial code (e.g. 2290197… → +229197…).
        foreach (XofCorridorCatalog::dialCodes() as $dial) {
            if (str_starts_with($digits, $dial)) {
                $national = substr($digits, strlen($dial));
                $national = ltrim($national, '0');
                if ($national !== '') {
                    return '+' . $dial . $national;
                }
            }
        }

        return '+' . ltrim($digits, '0');
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $sellCtx
     */
    private static function resolveCountry(array $meta, array $sellCtx, string $phone): string
    {
        $country = strtoupper(trim((string) ($meta['xof_country'] ?? $sellCtx['xof_country'] ?? '')));
        if ($country !== '') {
            return $country;
        }
        $fromPhone = XofCorridorCatalog::countryCodeFromPhone($phone);

        return $fromPhone !== null ? strtoupper($fromPhone) : '';
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $sellCtx
     */
    private static function resolveInstitution(array $meta, array $sellCtx, string $country): string
    {
        $code = strtoupper(trim((string) (
            $meta['bank_code']
            ?? $sellCtx['bank_code']
            ?? $meta['sendra_user_bank_code']
            ?? ''
        )));
        if ($code !== '') {
            $resolved = XofCorridorCatalog::resolveNetworkCode($country, $code);
            if ($resolved !== null) {
                return $resolved;
            }

            return $code;
        }
        $name = (string) ($meta['bank_name'] ?? $sellCtx['bank_name'] ?? '');
        if ($name !== '') {
            $resolved = XofCorridorCatalog::resolveNetworkCode($country, $name);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $sellCtx
     */
    private static function resolveQuotedNgn(array $meta, array $sellCtx): float
    {
        foreach ([
            $meta['boundlesspay_ngn_amount'] ?? null,
            $sellCtx['boundlesspay_ngn_amount'] ?? null,
            $meta['boundlesspay_transfer_ngn'] ?? null,
            $sellCtx['boundlesspay_transfer_ngn'] ?? null,
            $meta['centiiv_ngn_leg'] ?? null,
            $sellCtx['centiiv_ngn_leg'] ?? null,
            $meta['sendra_requested_ngn'] ?? null,
        ] as $cand) {
            if ($cand !== null && $cand !== '' && is_numeric($cand) && (float) $cand > 0) {
                return (float) $cand;
            }
        }

        return 0.0;
    }
}
