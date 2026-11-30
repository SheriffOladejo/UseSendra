<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Which rail handles custodial Aptos buy/sell.
 * 1Click + Centiiv stay intact; set SENDRA_APTOS_RAMP=oneclick to switch back.
 */
final class SendraAptosRamp
{
    public const DAYA = 'daya';
    public const ONECLICK = 'oneclick';

    public static function mode(): string
    {
        $raw = strtolower(trim((string) ($_ENV['SENDRA_APTOS_RAMP'] ?? getenv('SENDRA_APTOS_RAMP') ?: self::DAYA)));
        if (in_array($raw, ['oneclick', '1click', 'centiiv'], true)) {
            return self::ONECLICK;
        }

        return self::DAYA;
    }

    public static function dayaConfigured(): bool
    {
        return (new SendraDayaRampService())->isConfigured();
    }

    public static function usesDayaForAptos(): bool
    {
        return self::mode() === self::DAYA && self::dayaConfigured();
    }

    /**
     * Temporary pause for Aptos swaps that would call 1Click.
     * Daya Aptos and Centiiv Stellar/Arc are unaffected.
     */
    public static function oneClickMaintenanceActive(): bool
    {
        $raw = $_ENV['SENDRA_ONECLICK_MAINTENANCE'] ?? getenv('SENDRA_ONECLICK_MAINTENANCE');
        $v = is_string($raw) ? strtolower(trim($raw)) : '';

        return in_array($v, ['1', 'true', 'yes', 'on'], true);
    }

    public static function aptosOneClickPaused(): bool
    {
        return self::oneClickMaintenanceActive() && !self::usesDayaForAptos();
    }

    public static function oneClickPauseMessage(): string
    {
        return "🛠️ *Aptos buy and sell is paused*\n\n"
            . "1Click is in scheduled maintenance, so new Aptos swaps are paused for now.\n"
            . "Stellar and Arc still work.\n"
            . 'Please try Aptos again shortly.';
    }
}
