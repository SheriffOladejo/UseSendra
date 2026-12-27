<?php

declare(strict_types=1);

namespace AptosV2\Support;

/**
 * Nigerian / international phone normalization (ported from legacy MessageController).
 */
final class PhoneNormalizer
{
    public static function normalize(string $phone): string
    {
        // Drop WhatsApp/iOS bidi marks before digit extraction.
        $phone = preg_replace(
            '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}\x{00A0}]/u',
            '',
            $phone
        ) ?? $phone;
        $digits = preg_replace('/\D/', '', $phone);

        if (strlen($digits) === 11 && $digits[0] === '0') {
            $digits = '234' . substr($digits, 1);
        } elseif (strlen($digits) === 10 && $digits[0] === '0') {
            $digits = '254' . substr($digits, 1);
        }

        return $digits;
    }

    public static function resolveFiat(string $phone): string
    {
        $norm = self::normalize($phone);
        if (str_starts_with($norm, '254')) {
            return 'KES';
        }
        if (str_starts_with($norm, '233')) {
            return 'GHS';
        }
        if (str_starts_with($norm, '255')) {
            return 'TZS';
        }
        if (str_starts_with($norm, '20')) {
            return 'EGP';
        }
        // BoundlessPay-supported XOF MoMo countries only (BJ/TG/CI/SN/ML).
        if (XofCorridorCatalog::isSupportedDial($norm)) {
            return 'XOF';
        }

        return 'NGN';
    }
}
