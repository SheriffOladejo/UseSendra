<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Renders Sendra withdrawal receipt PNGs for WhatsApp ({@see WhatsAppService::sendImage()}).
 * Layout matches the 432×844 mobile reference (Sendra × Centiiv payout).
 */
final class SendraPayoutReceiptImageService
{
    /** Reference artwork width (px). */
    private const WIDTH = 432;

    private const PAD = 20;

    private const LABEL_COL_W = 132;

    private const HERO_H = 118;

    private const HERO_RADIUS = 14;

    /** Brand / hero / value green (#0F3E2E). */
    private const BRAND_R = 15;
    private const BRAND_G = 62;
    private const BRAND_B = 46;

    private static function estimateHeight(string $ref, string $font, int $innerW): int
    {
        $contentW = max(80, $innerW);
        $refLines = count(self::wrapToWidth($ref, $font, 12, $contentW - self::LABEL_COL_W - 8));

        $yy = 0;
        $yy += 8;    // top pad
        $yy += 34;   // logo
        $yy += 24;   // after logo
        $yy += 90;   // hero (label + amount + crypto line)
        $yy += 28;   // after hero
        $yy += 40;   // type row + rules
        $yy += 28 + 36 * 2; // summary
        $yy += 28 + 36 * 3; // bank
        $yy += 20 + max(22, $refLines * 22) + 36; // ref + date
        $yy += 28 + 180; // verify card (QR + padding)
        $yy += 48;   // bottom pad so QR is not clipped

        return max(920, $yy);
    }

    /**
     * @param array<string, mixed> $model From {@see SendraCentiivPayoutReceiptFactory::build()}
     * @return string|null Absolute path to temp .png, or null on failure (caller should unlink)
     */
    public static function renderToTempFile(array $model): ?string
    {
        $isBuy = strtolower(trim((string) ($model['receipt_kind'] ?? ''))) === 'buy';

        if (!$isBuy && SendraPayoutReceiptHtmlRenderer::isEnabled()) {
            $htmlPath = SendraPayoutReceiptHtmlRenderer::renderToTempFile($model);
            if ($htmlPath !== null) {
                return $htmlPath;
            }
            error_log('SendraPayoutReceiptImageService: HTML renderer failed, falling back to GD');
        }

        return self::renderGdLayout($model, $isBuy ? 'buy' : 'sell');
    }

    /**
     * @param array<string, mixed> $model
     */
    private static function renderGdLayout(array $model, string $kind): ?string
    {
        $isBuy = $kind === 'buy';

        if (!extension_loaded('gd')) {
            error_log('SendraPayoutReceiptImageService: PHP GD extension required');

            return null;
        }

        $font = self::resolveFontPath();
        if ($font === null) {
            error_log('SendraPayoutReceiptImageService: no TTF font found (set SENDRA_RECEIPT_FONT_PATH)');

            return null;
        }
        $fontBold = self::resolveFontBoldPath($font) ?? $font;

        $bankName      = trim((string) ($model['bank_name'] ?? '')) ?: '—';
        $accountName   = trim((string) ($model['account_name'] ?? ($model['recipient'] ?? ''))) ?: '—';
        $accountNumber = trim((string) ($model['account_number'] ?? '')) ?: '—';

        $tx        = (string) ($model['transaction_id'] ?? '—');
        $when      = trim((string) ($model['completed_at'] ?? ''));
        $sessionId = trim((string) ($model['session_id'] ?? ''));
        $bridge    = trim((string) ($model['bridge_note'] ?? ''));

        $amt = $model['amount_ngn'] ?? null;
        $fiatCurrency = SendraCentiivPayoutReceiptFactory::receiptFiatCurrency($model);
        $amountStr = is_numeric($amt)
            ? SendraCentiivPayoutReceiptFactory::formatFiatReceiptAmount((float) $amt, $fiatCurrency)
            : '—';

        $cryptoAsset = strtoupper(trim((string) (
            $isBuy ? ($model['receive_asset'] ?? $model['withdraw_asset'] ?? 'USDC')
                   : ($model['withdraw_asset'] ?? 'USDC')
        )));
        if ($cryptoAsset === '') {
            $cryptoAsset = 'USDC';
        }
        $cryptoAmt = $isBuy
            ? ($model['receive_amount'] ?? $model['withdraw_amount'] ?? null)
            : ($model['withdraw_amount'] ?? null);
        $cryptoStr = is_numeric($cryptoAmt)
            ? self::formatCryptoAmount((float) $cryptoAmt, $cryptoAsset)
            : ('— ' . $cryptoAsset);

        $conversionRate = SendraReceiptVerificationService::rateWithAsset(
            trim((string) ($model['conversion_rate'] ?? '')),
            $cryptoAsset,
            $amt,
            $cryptoAmt,
            $fiatCurrency
        );

        $feeStr = SendraCentiivPayoutReceiptFactory::formatTransactionFeeDisplay($model);
        if ($feeStr === null || $feeStr === '') {
            $feeStr = 'Free';
        }

        $innerW = self::WIDTH - self::PAD * 2;
        $whenDisp = $when !== ''
            ? $when
            : SendraCentiivPayoutReceiptFactory::formatReceiptNow('j M Y, g:i A T');

        $refValue = trim((string) ($model['display_reference'] ?? ''));
        if ($refValue === '') {
            $refValue = $sessionId !== '' ? $sessionId : ($tx !== '' ? $tx : '—');
            if ($bridge !== '') {
                $refValue = preg_replace('/^Crypto bridge\s*\(1Click\):\s*/i', '', $bridge) ?: $bridge;
            }
        }
        $refValue = SendraCentiivPayoutReceiptFactory::sanitizePublicPayoutReference($refValue);

        $verifyModel = array_merge($model, [
            'display_reference' => $refValue,
            'completed_at' => $whenDisp,
            'conversion_rate' => $conversionRate,
            'withdraw_asset' => $cryptoAsset,
            'withdraw_amount' => $cryptoAmt,
            'receive_asset' => $cryptoAsset,
            'receive_amount' => $cryptoAmt,
            'bank_name' => $bankName,
            'account_name' => $accountName,
            'account_number' => $accountNumber,
        ]);
        $verify = SendraReceiptVerificationService::buildForReceiptModel($verifyModel, $isBuy ? 'buy' : 'sell');
        $qrPath = SendraReceiptVerificationService::renderQrToTempFile($verify['url'], 360);

        $height = self::estimateHeight($refValue, $font, $innerW);
        $im = imagecreatetruecolor(self::WIDTH, $height);
        if ($im === false) {
            if ($qrPath !== null) {
                @unlink($qrPath);
            }

            return null;
        }

        imagealphablending($im, true);
        imagesavealpha($im, true);

        $cBg      = self::color($im, 243, 244, 246);
        $cBrand   = self::color($im, self::BRAND_R, self::BRAND_G, self::BRAND_B);
        $cHeading = self::color($im, 18, 25, 35);
        $cLabel   = self::color($im, 139, 147, 161);
        $cValue   = self::color($im, 18, 25, 35);
        $cMuted   = self::color($im, 75, 85, 99);
        $cDivider = self::color($im, 229, 231, 235);
        $cVerify  = self::color($im, 235, 236, 238);
        $cLogoTeal = self::color($im, 46, 178, 140);
        $cBuyBg   = self::color($im, 232, 246, 238);
        $cBuyFg   = self::color($im, 26, 122, 69);
        $cSellBg  = self::color($im, 252, 232, 220);
        $cSellFg  = self::color($im, 196, 92, 40);

        imagefilledrectangle($im, 0, 0, self::WIDTH, $height, $cBg);
        self::drawReceiptNoiseTexture($im);

        $ix = self::PAD + 8;
        $iw = self::WIDTH - $ix * 2;
        $yy = 8.0;

        $markH = 34;
        $markW = self::sendraLogoWidthForHeight($markH);
        $logoX = (int) ((self::WIDTH - $markW) / 2);
        $logoTop = (int) $yy;
        if (self::drawSendraLogoImage($im, $logoX, $logoTop, $markH) === null) {
            self::drawSendraLogoMark($im, $logoX, $logoTop, 24, $cLogoTeal, $cBrand);
        }

        $heroLabel = $isBuy ? 'You paid' : 'You withdrew';
        $cryptoPrefix = $isBuy ? 'You received' : 'From';
        $bankSection = $isBuy ? 'Paid to (deposit account)' : 'Sent to (withdrawal account)';

        // Keep "You paid/withdrew" optically centered between logo and amount.
        // Logo PNG has transparent bottom padding, so use optical bottom (~logoTop+25).
        $logoOpticalBottom = $logoTop + 26;
        $heroSize = strlen($amountStr) > 13 ? 34 : 40;
        $labelBaseline = $logoOpticalBottom + 24; // more air under logo wordmark
        $amountBaseline = $labelBaseline + 48;    // clear gap under label before big amount
        self::ttfCenter($im, $font, 14, $cLabel, (int) (self::WIDTH / 2), $labelBaseline, $heroLabel);
        self::ttfCenter($im, $fontBold, (float) $heroSize, $cBrand, (int) (self::WIDTH / 2), $amountBaseline, $amountStr);
        $yy = (float) ($amountBaseline + 38);
        $yy = (float) self::drawCenteredCryptoLine(
            $im, $font, $fontBold, (int) $yy, $cryptoPrefix, $cryptoStr, $cryptoAsset, $cMuted, $cValue
        );
        $yy += 22;

        self::solidHLine($im, $ix, (int) $yy, $ix + $iw, $cDivider);
        $yy += 22;
        $yy = (float) self::kvRowWithBadge(
            $im, $font, $fontBold, $ix, (int) $yy, $iw,
            'Transaction type',
            $isBuy ? '✓ buy' : '✓ sell',
            $cLabel,
            $isBuy ? $cBuyBg : $cSellBg,
            $isBuy ? $cBuyFg : $cSellFg
        );
        $yy += 8;

        self::solidHLine($im, $ix, (int) $yy, $ix + $iw, $cDivider);
        $yy += 20;
        self::ttf($im, $fontBold, 13, $cHeading, $ix, (int) $yy, 'Transaction summary');
        $yy += 26;
        $yy = (float) self::kvRow($im, $font, $fontBold, $ix, (int) $yy, $iw, 'Rate', $conversionRate, $cLabel, $cValue);
        $yy = (float) self::kvRow($im, $font, $fontBold, $ix, (int) $yy, $iw, 'Transaction fee', $feeStr, $cLabel, $cValue);
        $yy += 6;

        self::solidHLine($im, $ix, (int) $yy, $ix + $iw, $cDivider);
        $yy += 20;
        self::ttf($im, $fontBold, 13, $cHeading, $ix, (int) $yy, $bankSection);
        $yy += 26;
        $yy = (float) self::kvRow($im, $font, $fontBold, $ix, (int) $yy, $iw, 'Bank', $bankName, $cLabel, $cValue);
        $yy = (float) self::kvRow($im, $font, $fontBold, $ix, (int) $yy, $iw, 'Account name', $accountName, $cLabel, $cValue);
        $yy = (float) self::kvRow($im, $font, $fontBold, $ix, (int) $yy, $iw, 'Account number', $accountNumber, $cLabel, $cValue);
        $yy += 6;

        self::solidHLine($im, $ix, (int) $yy, $ix + $iw, $cDivider);
        $yy += 20;
        $yy = (float) self::kvRowWrapped($im, $font, $fontBold, $ix, (int) $yy, $iw, 'Reference', $refValue, $cLabel, $cValue);
        $yy = (float) self::kvRow($im, $font, $fontBold, $ix, (int) $yy, $iw, 'Date', $whenDisp, $cLabel, $cValue);
        $yy += 18;

        self::drawVerifyCard(
            $im, $font, $fontBold, $ix, (int) $yy, $iw, $cVerify, $cHeading, $cMuted, $qrPath
        );

        if ($qrPath !== null) {
            @unlink($qrPath);
        }

        $path = sys_get_temp_dir() . '/sendra_payout_receipt_' . bin2hex(random_bytes(8)) . '.png';
        if (!imagepng($im, $path, 6)) {
            imagedestroy($im);

            return null;
        }
        imagedestroy($im);

        return $path;
    }

    /**
     * @param array<string, mixed> $model From {@see SendraCentiivBuyReceiptFactory::buildFromOnrampMeta()}
     */
    public static function renderBuyToTempFile(array $model): ?string
    {
        if (SendraPayoutReceiptHtmlRenderer::isEnabled()) {
            $htmlPath = SendraPayoutReceiptHtmlRenderer::renderBuyToTempFile($model);
            if ($htmlPath !== null) {
                return $htmlPath;
            }
            error_log('SendraPayoutReceiptImageService: buy HTML renderer failed, falling back to GD');
        }

        return self::renderGdLayout(array_merge($model, [
            'receipt_kind' => 'buy',
            'withdraw_asset' => $model['receive_asset'] ?? 'USDC',
            'withdraw_amount' => $model['receive_amount'] ?? null,
            'receive_asset' => $model['receive_asset'] ?? 'USDC',
            'receive_amount' => $model['receive_amount'] ?? null,
        ]), 'buy');
    }

    /**
     * @param array<string, mixed> $model From {@see SendraRateCardFactory::build()}
     */
    public static function renderRatesToTempFile(array $model): ?string
    {
        // Prefer GD on this host: snap Chromium cannot run as www-data (no /var/www/snap).
        // Opt into HTML only when SENDRA_RATE_CARD_USE_HTML=1 and Chromium is actually usable.
        $tryHtml = in_array(strtolower(trim((string) ($_ENV['SENDRA_RATE_CARD_USE_HTML'] ?? getenv('SENDRA_RATE_CARD_USE_HTML') ?: ''))), ['1', 'true', 'yes', 'on'], true);
        if ($tryHtml) {
            $htmlPath = SendraPayoutReceiptHtmlRenderer::renderRatesToTempFile($model);
            if ($htmlPath !== null) {
                return $htmlPath;
            }
            error_log('SendraPayoutReceiptImageService: rate card HTML renderer failed, falling back to GD');
        }

        return self::renderRatesGd($model);
    }

    /**
     * @param array<string, mixed> $model
     */
    private static function renderRatesGd(array $model): ?string
    {
        if (!extension_loaded('gd')) {
            error_log('SendraPayoutReceiptImageService: PHP GD extension required for rate card');

            return null;
        }
        $font = self::resolveFontPath();
        if ($font === null) {
            error_log('SendraPayoutReceiptImageService: no TTF font found for rate card');

            return null;
        }
        $fontBold = self::resolveFontBoldPath($font) ?? $font;
        $rows = $model['rows'] ?? [];
        if (!is_array($rows) || $rows === []) {
            return null;
        }

        $width = self::WIDTH;
        $pad = 22;
        $rowH = 58;
        $rowGap = 10;
        $headerH = 118;
        $colsH = 28;
        $footerH = 52;
        $height = $pad + $headerH + $colsH + (count($rows) * ($rowH + $rowGap)) + $footerH + 8;

        $im = imagecreatetruecolor($width, $height);
        if ($im === false) {
            return null;
        }
        imagealphablending($im, true);
        imagesavealpha($im, true);

        $cBg = self::color($im, 238, 241, 238);
        $cBrand = self::color($im, 22, 60, 50);
        $cAccent = self::color($im, 46, 178, 140);
        $cPill = self::color($im, 227, 232, 228);
        $cSpeck = self::color($im, 197, 205, 200);
        $cFooter = self::color($im, 110, 118, 128);

        imagefilledrectangle($im, 0, 0, $width, $height, $cBg);
        for ($y = 2; $y < $height; $y += 7) {
            for ($x = 2; $x < $width; $x += 7) {
                imagesetpixel($im, $x + (($y / 7) % 2 === 0 ? 0 : 3), $y, $cSpeck);
            }
        }

        $logoH = 22;
        if (self::drawSendraLogoImage($im, $pad, $pad + 4, $logoH) === null) {
            self::drawSendraLogoMark($im, $pad, $pad + 4, 20, $cAccent, $cBrand);
        }

        $titleY = $pad + $logoH + 38;
        self::ttf($im, $fontBold, 26, $cBrand, $pad, $titleY, 'Sendra');
        $rateW = self::textPixelWidth($fontBold, 26, 'Rate ');
        self::ttf($im, $fontBold, 26, $cBrand, $pad, $titleY + 34, 'Rate ');
        self::ttf($im, $fontBold, 26, $cAccent, $pad + $rateW, $titleY + 34, 'Card');

        $date = (string) ($model['date_label'] ?? '');
        $dateW = self::textPixelWidth($fontBold, 9, $date);
        self::ttf($im, $fontBold, 9, $cAccent, $width - $pad - $dateW, $pad + 22, $date);

        $yy = $pad + $headerH;
        $pairX = $pad + 16;
        $buyColR = $width - $pad - 108;
        $sellColR = $width - $pad - 16;
        self::ttf($im, $fontBold, 10, $cAccent, $pairX, $yy, 'PAIRS');
        $buyLabelW = self::textPixelWidth($fontBold, 10, 'BUY');
        $sellLabelW = self::textPixelWidth($fontBold, 10, 'SELL');
        self::ttf($im, $fontBold, 10, $cAccent, $buyColR - $buyLabelW, $yy, 'BUY');
        self::ttf($im, $fontBold, 10, $cAccent, $sellColR - $sellLabelW, $yy, 'SELL');
        $yy += 16;

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $y1 = (int) $yy;
            $y2 = $y1 + $rowH;
            self::filledRoundRect($im, $pad, $y1, $width - $pad, $y2, 18, $cPill);

            $cx1 = $pad + 22;
            $cx2 = $pad + 38;
            $cy = $y1 + (int) ($rowH / 2);
            $left = strtoupper((string) ($row['left'] ?? ''));
            $right = strtoupper((string) ($row['right'] ?? 'USDC'));
            $leftKind = (string) ($row['left_kind'] ?? 'flag');
            if ($leftKind === 'coin') {
                self::drawRateCoin($im, $cx1, $cy, 26, $left);
            } else {
                self::drawRateFlag($im, $cx1, $cy, 26, $left);
            }
            self::drawRateCoin($im, $cx2, $cy, 26, $right);

            $pair = (string) ($row['pair'] ?? '');
            self::ttf($im, $fontBold, 13, $cBrand, $pad + 56, $cy + 5, $pair);

            $buy = (string) ($row['buy_display'] ?? '—');
            $sell = (string) ($row['sell_display'] ?? '—');
            $buyW = self::textPixelWidth($fontBold, 13, $buy);
            $sellW = self::textPixelWidth($fontBold, 13, $sell);
            self::ttf($im, $fontBold, 13, $cBrand, $buyColR - $buyW, $cy + 5, $buy);
            self::ttf($im, $fontBold, 13, $cBrand, $sellColR - $sellW, $cy + 5, $sell);

            $yy += $rowH + $rowGap;
        }

        $footer = 'usesendra.com';
        $fw = self::textPixelWidth($font, 12, $footer);
        $fx = (int) (($width - $fw) / 2);
        $fy = $height - 28;
        self::ttf($im, $font, 12, $cFooter, $fx, $fy, $footer);
        imageline($im, $fx, $fy + 4, $fx + $fw, $fy + 4, $cFooter);

        $path = sys_get_temp_dir() . '/sendra_rate_card_' . bin2hex(random_bytes(8)) . '.png';
        if (!imagepng($im, $path, 6)) {
            imagedestroy($im);

            return null;
        }
        imagedestroy($im);

        return $path;
    }

    private static function drawRateFlag(\GdImage $im, int $cx, int $cy, int $d, string $code): void
    {
        $code = strtoupper($code);
        $palette = match ($code) {
            'NGN' => [[0, 135, 81], [255, 255, 255], [0, 135, 81]],
            'GHS' => [[206, 17, 38], [252, 209, 22], [0, 107, 63]],
            'KES' => [[0, 0, 0], [187, 0, 0], [0, 102, 0]],
            'ZAR' => [[0, 119, 73], [222, 56, 49], [0, 35, 149]],
            'XOF' => [[247, 127, 0], [255, 255, 255], [0, 158, 96]],
            'XAF' => [[0, 122, 94], [206, 17, 38], [252, 209, 22]],
            'ETB' => [[7, 137, 48], [252, 209, 22], [218, 18, 26]],
            'UGX' => [[0, 0, 0], [252, 220, 4], [217, 0, 0]],
            'EGP' => [[206, 17, 38], [255, 255, 255], [0, 0, 0]],
            // Tanzania: green / yellow / blue (simplified horizontal)
            'TZS' => [[30, 181, 58], [252, 209, 22], [0, 163, 224]],
            default => [[15, 62, 46], [46, 178, 140], [15, 62, 46]],
        };
        $tmp = imagecreatetruecolor($d, $d);
        if ($tmp === false) {
            return;
        }
        imagealphablending($tmp, false);
        imagesavealpha($tmp, true);
        $clear = imagecolorallocatealpha($tmp, 0, 0, 0, 127);
        imagefill($tmp, 0, 0, $clear);
        imagealphablending($tmp, true);
        $vertical = in_array($code, ['NGN', 'XOF', 'XAF'], true);
        $w = (int) ceil($d / 3);
        for ($i = 0; $i < 3; $i++) {
            $c = imagecolorallocate($tmp, $palette[$i][0], $palette[$i][1], $palette[$i][2]);
            if ($vertical) {
                imagefilledrectangle($tmp, $i * $w, 0, ($i === 2 ? $d : ($i + 1) * $w), $d, $c);
            } else {
                imagefilledrectangle($tmp, 0, $i * $w, $d, ($i === 2 ? $d : ($i + 1) * $w), $c);
            }
        }
        self::pasteCircle($im, $tmp, $cx - (int) ($d / 2), $cy - (int) ($d / 2), $d);
        imagedestroy($tmp);
    }

    private static function drawRateCoin(\GdImage $im, int $cx, int $cy, int $d, string $asset): void
    {
        $asset = strtoupper($asset);
        $file = $asset === 'USDT' || $asset === 'USDT0'
            ? dirname(__DIR__, 2) . '/assets/images/usdt.png'
            : dirname(__DIR__, 2) . '/assets/images/usdc.png';
        $src = is_readable($file) ? @imagecreatefrompng($file) : false;
        $tmp = imagecreatetruecolor($d, $d);
        if ($tmp === false) {
            return;
        }
        imagealphablending($tmp, false);
        imagesavealpha($tmp, true);
        $clear = imagecolorallocatealpha($tmp, 0, 0, 0, 127);
        imagefill($tmp, 0, 0, $clear);
        imagealphablending($tmp, true);
        if ($src !== false) {
            imagecopyresampled($tmp, $src, 0, 0, 0, 0, $d, $d, imagesx($src), imagesy($src));
            imagedestroy($src);
        } else {
            $fill = imagecolorallocate($tmp, $asset === 'USDT' ? 38 : 39, $asset === 'USDT' ? 161 : 117, $asset === 'USDT' ? 123 : 202);
            imagefilledellipse($tmp, (int) ($d / 2), (int) ($d / 2), $d, $d, $fill);
        }
        self::pasteCircle($im, $tmp, $cx - (int) ($d / 2), $cy - (int) ($d / 2), $d);
        imagedestroy($tmp);
    }

    private static function pasteCircle(\GdImage $dest, \GdImage $src, int $x, int $y, int $d): void
    {
        $mask = imagecreatetruecolor($d, $d);
        if ($mask === false) {
            imagecopy($dest, $src, $x, $y, 0, 0, $d, $d);

            return;
        }
        imagealphablending($mask, false);
        imagesavealpha($mask, true);
        $transparent = imagecolorallocatealpha($mask, 0, 0, 0, 127);
        $opaque = imagecolorallocatealpha($mask, 255, 255, 255, 0);
        imagefill($mask, 0, 0, $transparent);
        imagefilledellipse($mask, (int) ($d / 2), (int) ($d / 2), $d - 1, $d - 1, $opaque);
        for ($yy = 0; $yy < $d; $yy++) {
            for ($xx = 0; $xx < $d; $xx++) {
                $a = (imagecolorat($mask, $xx, $yy) >> 24) & 0x7F;
                if ($a > 60) {
                    continue;
                }
                $col = imagecolorat($src, $xx, $yy);
                imagesetpixel($dest, $x + $xx, $y + $yy, $col);
            }
        }
        imagedestroy($mask);
    }

    private static function kvRow(
        \GdImage $im,
        string $font,
        string $fontBold,
        int $x,
        int $yy,
        int $w,
        string $k,
        string $v,
        int $cK,
        int $cV
    ): int {
        $labelSize = 13;
        $valueSize = 13;
        $lineH     = 34;
        $valueW    = max(100, $w - self::LABEL_COL_W - 8);
        $lines     = self::wrapToWidth($v, $fontBold, $valueSize, $valueW);
        $blockH    = max($lineH, count($lines) * $lineH);

        self::ttf($im, $font, $labelSize, $cK, $x, $yy, $k);

        $vRightEdge = $x + $w;
        $yLine      = (float) $yy;
        foreach ($lines as $ln) {
            $tw = self::textPixelWidth($fontBold, $valueSize, $ln);
            self::ttf($im, $fontBold, $valueSize, $cV, (int) ($vRightEdge - $tw), (int) $yLine, $ln);
            $yLine += $lineH;
        }

        return $yy + $blockH + 12;
    }

    private static function kvRowWithIcon(
        \GdImage $im,
        string $font,
        string $fontBold,
        int $x,
        int $yy,
        int $w,
        string $k,
        string $v,
        int $cK,
        int $cV,
        string $asset
    ): int {
        $labelSize = 13;
        $valueSize = 13;
        $lineH     = 34;
        $iconR     = 9;
        $iconGap   = 6;
        $iconBlock = $iconR * 2 + $iconGap;
        $valueW    = max(80, $w - self::LABEL_COL_W - $iconBlock - 8);
        $lines     = self::wrapToWidth($v, $fontBold, $valueSize, $valueW);
        $blockH    = max($lineH, count($lines) * $lineH);

        self::ttf($im, $font, $labelSize, $cK, $x, $yy, $k);

        $vRightEdge = $x + $w;
        $yLine      = (float) $yy;
        foreach ($lines as $i => $ln) {
            $tw = self::textPixelWidth($fontBold, $valueSize, $ln);
            $vx = (int) ($vRightEdge - $tw);
            if ($i === 0) {
                $iconCx = $vx - $iconGap - $iconR;
                $iconCy = (int) ($yLine - (int) ($valueSize * 0.52));
                self::drawCryptoAssetIcon($im, $iconCx, $iconCy, $iconR, $asset);
            }
            self::ttf($im, $fontBold, $valueSize, $cV, $vx, (int) $yLine, $ln);
            $yLine += $lineH;
        }

        return $yy + $blockH + 4;
    }

    private static function kvRowWrapped(
        \GdImage $im,
        string $font,
        string $fontBold,
        int $x,
        int $yy,
        int $w,
        string $k,
        string $v,
        int $cK,
        int $cV
    ): int {
        $labelSize = 13;
        $valueSize = 12;
        $lineH     = 22;
        $maxVw     = max(100, $w - self::LABEL_COL_W - 8);
        $lines     = self::wrapToWidth($v, $fontBold, $valueSize, $maxVw);

        self::ttf($im, $font, $labelSize, $cK, $x, $yy, $k);

        $vRightEdge = $x + $w;
        $y2         = (float) $yy;
        foreach ($lines as $ln) {
            $tw = self::textPixelWidth($fontBold, $valueSize, $ln);
            self::ttf($im, $fontBold, $valueSize, $cV, (int) ($vRightEdge - $tw), (int) $y2, $ln);
            $y2 += $lineH;
        }

        return (int) ($y2 + 14);
    }

    private static function cryptoIconPath(string $asset): ?string
    {
        $asset = strtoupper(trim($asset));
        $base = dirname(__DIR__, 2) . '/assets/images/';
        if ($asset === 'USDT') {
            $path = $base . 'usdt.png';

            return is_readable($path) ? $path : null;
        }
        if ($asset === 'USDC') {
            $path = $base . 'usdc.png';

            return is_readable($path) ? $path : null;
        }

        return null;
    }

    private static function drawCryptoAssetIcon(\GdImage $im, int $cx, int $cy, int $r, string $asset): void
    {
        $path = self::cryptoIconPath($asset);
        $targetD = max(2, $r * 2);
        if ($path !== null) {
            $src = @imagecreatefrompng($path);
            if ($src !== false) {
                $sw = imagesx($src);
                $sh = imagesy($src);
                if ($sw >= 1 && $sh >= 1) {
                    $dest = imagecreatetruecolor($targetD, $targetD);
                    if ($dest !== false) {
                        imagealphablending($dest, false);
                        imagesavealpha($dest, true);
                        $transparent = imagecolorallocatealpha($dest, 0, 0, 0, 127);
                        imagefill($dest, 0, 0, $transparent);
                        imagealphablending($dest, true);
                        imagecopyresampled($dest, $src, 0, 0, 0, 0, $targetD, $targetD, $sw, $sh);
                        imagecopy($im, $dest, $cx - $r, $cy - $r, 0, 0, $targetD, $targetD);
                        imagedestroy($dest);
                        imagedestroy($src);

                        return;
                    }
                    imagedestroy($src);
                } else {
                    imagedestroy($src);
                }
            }
        }

        $cBlue = self::color($im, 39, 117, 202);
        $cWhite = self::color($im, 255, 255, 255);
        self::drawUsdcIcon($im, $cx, $cy, $r, $cBlue, $cWhite);
    }

    private static function drawUsdcIcon(\GdImage $im, int $cx, int $cy, int $r, int $cBlue, int $cWhite): void
    {
        imagefilledellipse($im, $cx, $cy, $r * 2, $r * 2, $cBlue);
        imagefilledellipse($im, $cx, $cy, (int) ($r * 1.55), (int) ($r * 1.55), $cWhite);
        imagefilledellipse($im, $cx + (int) ($r * 0.32), $cy, (int) ($r * 0.95), (int) ($r * 0.95), $cBlue);
        imageline($im, $cx - (int) ($r * 0.35), $cy - 1, $cx + (int) ($r * 0.2), $cy - 1, $cWhite);
    }

    private static function drawHeroPattern(\GdImage $im, int $x1, int $y1, int $x2, int $y2, int $cPattern): void
    {
        $seed = ($x1 + $y1) * 7;
        for ($n = 0; $n < 42; $n++) {
            $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
            $px = $x1 + 12 + ($seed % max(1, $x2 - $x1 - 24));
            $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
            $py = $y1 + 10 + ($seed % max(1, $y2 - $y1 - 20));
            $kind = $seed % 5;
            if ($kind === 0) {
                imagefilledellipse($im, $px, $py, 4, 4, $cPattern);
            } elseif ($kind === 1) {
                imageellipse($im, $px, $py, 10, 10, $cPattern);
            } elseif ($kind === 2) {
                imageline($im, $px - 3, $py - 3, $px + 3, $py + 3, $cPattern);
                imageline($im, $px + 3, $py - 3, $px - 3, $py + 3, $cPattern);
            } else {
                imageline($im, $px - 4, $py, $px + 4, $py + 4, $cPattern);
            }
        }
        imageellipse($im, $x2 - 28, $y1 + 26, 36, 36, $cPattern);
        imageellipse($im, $x2 - 14, $y1 + 44, 24, 24, $cPattern);
    }

    private static function dottedHLine(\GdImage $im, int $x1, int $y, int $x2, int $color): void
    {
        for ($x = $x1; $x < $x2; $x += 5) {
            imagesetpixel($im, $x, $y, $color);
            if ($x + 1 < $x2) {
                imagesetpixel($im, $x + 1, $y, $color);
            }
            $x += 2;
        }
    }

    private static function solidHLine(\GdImage $im, int $x1, int $y, int $x2, int $color): void
    {
        imageline($im, $x1, $y, $x2, $y, $color);
    }

    private static function drawNoiseBackground(\GdImage $im, int $cNoise): void
    {
        self::drawReceiptNoiseTexture($im);
        unset($cNoise);
    }

    /** Tile/cover the receipt with assets/images/receipt-noise.png over the light base fill. */
    private static function drawReceiptNoiseTexture(\GdImage $im): void
    {
        $path = dirname(__DIR__, 2) . '/assets/images/receipt-noise.png';
        if (!is_readable($path)) {
            return;
        }
        $src = @imagecreatefrompng($path);
        if ($src === false) {
            return;
        }
        imagesavealpha($src, true);
        $sw = imagesx($src);
        $sh = imagesy($src);
        $dw = imagesx($im);
        $dh = imagesy($im);
        if ($sw < 1 || $sh < 1 || $dw < 1 || $dh < 1) {
            imagedestroy($src);

            return;
        }

        // Cover the receipt canvas while preserving aspect ratio.
        $scale = max($dw / $sw, $dh / $sh);
        $tw = max(1, (int) ceil($sw * $scale));
        $th = max(1, (int) ceil($sh * $scale));
        $scaled = imagecreatetruecolor($tw, $th);
        if ($scaled === false) {
            imagedestroy($src);

            return;
        }
        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);
        $transparent = imagecolorallocatealpha($scaled, 0, 0, 0, 127);
        imagefill($scaled, 0, 0, $transparent);
        imagealphablending($scaled, true);
        imagecopyresampled($scaled, $src, 0, 0, 0, 0, $tw, $th, $sw, $sh);
        imagedestroy($src);

        $ox = (int) (($dw - $tw) / 2);
        $oy = (int) (($dh - $th) / 2);
        // True alpha composite: the asset is a dark grain with transparency.
        imagealphablending($im, true);
        imagecopy($im, $scaled, $ox, $oy, 0, 0, $tw, $th);
        imagedestroy($scaled);
    }

    private static function drawCenteredCryptoLine(
        \GdImage $im,
        string $font,
        string $fontBold,
        int $yy,
        string $prefix,
        string $cryptoStr,
        string $asset,
        int $cPrefix,
        int $cValue
    ): int {
        $prefixSize = 13.0;
        $valueSize = 13.0;
        $iconR = 8;
        $gap = 6;
        $prefixW = self::textPixelWidth($font, $prefixSize, $prefix);
        $valueW = self::textPixelWidth($fontBold, $valueSize, $cryptoStr);
        $totalW = $prefixW + $gap + ($iconR * 2) + $gap + $valueW;
        $x = (int) ((self::WIDTH - $totalW) / 2);
        self::ttf($im, $font, $prefixSize, $cPrefix, $x, $yy, $prefix);
        $iconCx = $x + $prefixW + $gap + $iconR;
        $iconCy = (int) ($yy - (int) ($valueSize * 0.35));
        self::drawCryptoAssetIcon($im, $iconCx, $iconCy, $iconR, $asset);
        self::ttf($im, $fontBold, $valueSize, $cValue, $iconCx + $iconR + $gap, $yy, $cryptoStr);

        return $yy + 8;
    }

    private static function kvRowWithBadge(
        \GdImage $im,
        string $font,
        string $fontBold,
        int $x,
        int $yy,
        int $w,
        string $k,
        string $badgeText,
        int $cK,
        int $cBadgeBg,
        int $cBadgeFg
    ): int {
        self::ttf($im, $font, 13, $cK, $x, $yy, $k);
        $padX = 10;
        $padY = 5;
        $tw = self::textPixelWidth($fontBold, 12, $badgeText);
        $bw = $tw + $padX * 2;
        $bh = 22;
        $bx2 = $x + $w;
        $bx1 = $bx2 - $bw;
        $by1 = $yy - 15;
        $by2 = $by1 + $bh;
        self::filledRoundRect($im, $bx1, $by1, $bx2, $by2, 11, $cBadgeBg);
        self::ttf($im, $fontBold, 12, $cBadgeFg, $bx1 + $padX, $by1 + 16, $badgeText);

        return $yy + 20;
    }

    private static function drawVerifyCard(
        \GdImage $im,
        string $font,
        string $fontBold,
        int $x,
        int $yy,
        int $w,
        int $cBg,
        int $cTitle,
        int $cText,
        ?string $qrPath
    ): void {
        $h = 168;
        self::filledRoundRect($im, $x, $yy, $x + $w, $yy + $h, 14, $cBg);
        $qrSize = 140;
        $qrX = $x + 10;
        $qrY = $yy + (int) (($h - $qrSize) / 2);
        // Keep QR fully inside the card (and canvas).
        if ($qrPath !== null && is_readable($qrPath)) {
            $src = @imagecreatefrompng($qrPath);
            if ($src !== false) {
                $dest = imagecreatetruecolor($qrSize, $qrSize);
                if ($dest !== false) {
                    $white = imagecolorallocate($dest, 255, 255, 255);
                    imagefilledrectangle($dest, 0, 0, $qrSize, $qrSize, $white);
                    imagecopyresampled($dest, $src, 0, 0, 0, 0, $qrSize, $qrSize, imagesx($src), imagesy($src));
                    imagecopy($im, $dest, $qrX, $qrY, 0, 0, $qrSize, $qrSize);
                    imagedestroy($dest);
                }
                imagedestroy($src);
            }
        }

        $textX = $qrX + $qrSize + 10;
        $textW = max(64, ($x + $w) - $textX - 10);
        self::ttf($im, $fontBold, 13, $cTitle, $textX, $yy + 44, 'Verify this receipt');
        $lines = self::wrapToWidth(
            'Scan, or visit usesendra.com/verify to confirm the amount and status.',
            $font,
            11,
            $textW
        );
        $ly = $yy + 64;
        foreach ($lines as $line) {
            self::ttf($im, $font, 11, $cText, $textX, $ly, $line);
            $ly += 15;
        }
    }

    private static function conversionRateNgnOnly(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '—';
        }
        if (preg_match('#^(.+?)\s*/\s*[A-Za-z0-9]+$#u', $value, $m)) {
            return trim($m[1]);
        }

        return $value;
    }

    private static function formatFiatHeroAmount(float $amount, string $currency): string
    {
        $currency = strtoupper(trim($currency));
        $symbol   = SendraCentiivPayoutReceiptFactory::fiatCurrencySymbol($currency);
        $noDecimals = in_array($currency, ['XOF', 'XAF', 'UGX', 'RWF', 'TZS', 'ETB'], true);
        $whole = $noDecimals || abs($amount - round($amount)) < 0.005;
        $numPart = $whole
            ? number_format($amount, 0, '.', ',')
            : number_format($amount, 2, '.', ',');
        // CFA suffix pattern
        if (strlen($symbol) > 1 && !in_array($symbol[0], ['₦', '₵', 'E', 'R', 'M', 'T', 'B', 'U'], true)) {
            return $numPart . ' ' . $symbol;
        }

        return $symbol . $numPart;
    }

    /** @deprecated Use formatFiatHeroAmount() */
    private static function formatNgnHeroAmount(float $ngn): string
    {
        $whole = abs($ngn - round($ngn)) < 0.005;
        $numPart = $whole
            ? number_format($ngn, 0, '.', ',')
            : number_format($ngn, 2, '.', ',');

        return '₦' . $numPart;
    }

    private static function formatCryptoAmount(float $amount, string $asset): string
    {
        $asset = strtoupper(trim($asset));
        if ($asset === '') {
            $asset = 'USDC';
        }
        $s = rtrim(rtrim(number_format($amount, 6, '.', ''), '0'), '.');
        if ($s === '') {
            $s = '0';
        }

        return $s . ' ' . $asset;
    }

    private static function formatCryptoAmountCompact(float $amount, string $asset): string
    {
        $asset = strtoupper(trim($asset));
        if ($asset === '') {
            $asset = 'USDC';
        }
        $s = rtrim(rtrim(number_format($amount, 6, '.', ''), '0'), '.');
        if ($s === '') {
            $s = '0';
        }

        return $s . $asset;
    }

    private static function displayBankName(string $name): string
    {
        $name = trim($name);

        return $name === '' ? '—' : $name;
    }

    private static function displayPersonName(string $name): string
    {
        $name = trim($name);

        return $name === '' ? '—' : $name;
    }

    private static function sendraLogoWidthForHeight(int $targetH): int
    {
        $path = dirname(__DIR__, 2) . '/assets/images/sendra-logo.png';
        if (!is_readable($path)) {
            return 35;
        }
        $info = @getimagesize($path);
        if ($info === false || ($info[1] ?? 0) < 1) {
            return 35;
        }

        return max(1, (int) round(($info[0] ?? 35) * ($targetH / $info[1])));
    }

    /**
     * @return int|null Rendered width in px, or null if asset missing
     */
    private static function drawSendraLogoImage(\GdImage $im, int $x, int $y, int $targetH): ?int
    {
        $path = dirname(__DIR__, 2) . '/assets/images/sendra-logo.png';
        if (!is_readable($path)) {
            return null;
        }
        $src = @imagecreatefrompng($path);
        if ($src === false) {
            return null;
        }
        $sw = imagesx($src);
        $sh = imagesy($src);
        if ($sw < 1 || $sh < 1) {
            imagedestroy($src);

            return null;
        }
        $targetW = max(1, (int) round($sw * ($targetH / $sh)));
        $dest    = imagecreatetruecolor($targetW, $targetH);
        if ($dest === false) {
            imagedestroy($src);

            return null;
        }
        imagealphablending($dest, false);
        imagesavealpha($dest, true);
        $transparent = imagecolorallocatealpha($dest, 0, 0, 0, 127);
        imagefill($dest, 0, 0, $transparent);
        imagealphablending($dest, true);
        imagecopyresampled($dest, $src, 0, 0, 0, 0, $targetW, $targetH, $sw, $sh);
        imagedestroy($src);
        imagecopy($im, $dest, $x, $y, 0, 0, $targetW, $targetH);
        imagedestroy($dest);

        return $targetW;
    }

    private static function drawSendraLogoMark(\GdImage $im, int $x, int $y, int $w, int $cTeal, int $cDark): void
    {
        $h = (int) ($w * 0.72);
        $pts = [
            $x + 2,                 $y + (int) ($h * 0.52),
            $x + $w - 2,            $y + 3,
            $x + (int) ($w * 0.40), $y + $h - 1,
        ];
        imagefilledpolygon($im, $pts, $cTeal);
        $inner = [
            $x + (int) ($w * 0.20), $y + (int) ($h * 0.46),
            $x + $w - 8,            $y + 10,
            $x + (int) ($w * 0.36), $y + (int) ($h * 0.76),
        ];
        imagefilledpolygon($im, $inner, $cDark);
    }

    private static function filledRoundRect(\GdImage $im, int $x1, int $y1, int $x2, int $y2, int $radius, int $color): void
    {
        $r = min($radius, (int) (($x2 - $x1) / 2), (int) (($y2 - $y1) / 2));
        if ($r < 2) {
            imagefilledrectangle($im, $x1, $y1, $x2, $y2, $color);

            return;
        }
        imagefilledrectangle($im, $x1 + $r, $y1,      $x2 - $r, $y2,      $color);
        imagefilledrectangle($im, $x1,      $y1 + $r, $x2,      $y2 - $r, $color);
        imagefilledellipse($im, $x1 + $r, $y1 + $r, $r * 2, $r * 2, $color);
        imagefilledellipse($im, $x2 - $r, $y1 + $r, $r * 2, $r * 2, $color);
        imagefilledellipse($im, $x1 + $r, $y2 - $r, $r * 2, $r * 2, $color);
        imagefilledellipse($im, $x2 - $r, $y2 - $r, $r * 2, $r * 2, $color);
    }

    private static function ttfCenter(\GdImage $im, string $font, float $size, int $color, int $cx, int $yBaseline, string $text): void
    {
        $box = imagettfbbox($size, 0, $font, $text);
        if ($box === false) {
            return;
        }
        $tw = (int) abs($box[2] - $box[0]);
        $x  = (int) ($cx - $tw / 2);
        imagettftext($im, $size, 0, $x, $yBaseline, $color, $font, $text);
    }

    private static function textPixelWidth(string $font, float $size, string $text): int
    {
        if ($text === '') {
            return 0;
        }
        $box = imagettfbbox($size, 0, $font, $text);
        if ($box === false) {
            return (int) (strlen($text) * $size * 0.55);
        }

        return (int) abs($box[2] - $box[0]);
    }

    /**
     * @return list<string>
     */
    private static function breakOversizedToken(string $font, float $size, string $token, int $maxPx): array
    {
        $token = trim($token);
        if ($token === '') {
            return [];
        }
        if (self::textPixelWidth($font, $size, $token) <= $maxPx) {
            return [$token];
        }
        $out = [];
        $len = strlen($token);
        $i   = 0;
        while ($i < $len) {
            $low  = 1;
            $high = $len - $i;
            $best = 1;
            while ($low <= $high) {
                $mid   = (int) (($low + $high) / 2);
                $chunk = substr($token, $i, $mid);
                if (self::textPixelWidth($font, $size, $chunk) <= $maxPx) {
                    $best = $mid;
                    $low  = $mid + 1;
                } else {
                    $high = $mid - 1;
                }
            }
            $best   = max(1, $best);
            $out[]  = substr($token, $i, $best);
            $i     += $best;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function wrapToWidth(string $text, string $font, int $size, int $maxPx): array
    {
        $text   = trim($text);
        if ($text === '') {
            return ['—'];
        }
        $maxPx  = max(24, $maxPx);
        $words  = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false || $words === []) {
            return ['—'];
        }

        $lines = [];
        $line  = '';
        foreach ($words as $word) {
            foreach (self::breakOversizedToken($font, (float) $size, $word, $maxPx) as $piece) {
                $candidate = $line === '' ? $piece : ($line . ' ' . $piece);
                if (self::textPixelWidth($font, (float) $size, $candidate) <= $maxPx) {
                    $line = $candidate;
                } else {
                    if ($line !== '') {
                        $lines[] = $line;
                    }
                    $line = $piece;
                }
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines === [] ? ['—'] : $lines;
    }

    private static function ttf(\GdImage $im, string $font, float $size, int $color, int $x, int $yBaseline, string $text): void
    {
        imagettftext($im, $size, 0, $x, $yBaseline, $color, $font, $text);
    }

    private static function color(\GdImage $im, int $r, int $g, int $b): int
    {
        return imagecolorallocate($im, $r, $g, $b);
    }

    private static function resolveFontPath(): ?string
    {
        $env = trim((string) ($_ENV['SENDRA_RECEIPT_FONT_PATH'] ?? getenv('SENDRA_RECEIPT_FONT_PATH') ?: ''));
        if ($env !== '' && is_readable($env)) {
            return $env;
        }

        $root = dirname(__DIR__, 2);
        $candidates = [
            $root . '/assets/fonts/extras/ttf/Inter-Regular.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
            '/System/Library/Fonts/Supplemental/Arial.ttf',
        ];
        foreach ($candidates as $p) {
            if (is_readable($p)) {
                return $p;
            }
        }

        return null;
    }

    private static function resolveFontBoldPath(string $regularFontPath): ?string
    {
        $env = trim((string) ($_ENV['SENDRA_RECEIPT_FONT_BOLD_PATH'] ?? getenv('SENDRA_RECEIPT_FONT_BOLD_PATH') ?: ''));
        if ($env !== '' && is_readable($env)) {
            return $env;
        }

        $root = dirname(__DIR__, 2);
        $cands = [
            $root . '/assets/fonts/extras/ttf/Inter-Bold.ttf',
            preg_replace('/Regular\.ttf$/', 'Bold.ttf', $regularFontPath) ?: '',
            preg_replace('/-Regular\.ttf$/', '-Bold.ttf', $regularFontPath) ?: '',
            preg_replace('/Inter-Regular\.ttf$/', 'Inter-Bold.ttf', $regularFontPath) ?: '',
        ];
        foreach ($cands as $p) {
            if ($p !== '' && is_readable($p)) {
                return $p;
            }
        }

        return null;
    }
}
