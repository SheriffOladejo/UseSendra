<?php

declare(strict_types=1);

namespace AptosV2\Support;

use App\Services\PinConfirmTokenService;

final class AgentDashboardUrls
{
    public static function buildDashboardUrl(string $phone, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 30 * 60;
        $base = V2PinConfirmUrls::publicBaseUrl();
        $token = PinConfirmTokenService::issueAgentDashboard($phone, $expiresAt);

        return rtrim($base, '/') . '/agent-dashboard.php?token=' . rawurlencode($token);
    }

    public static function buildRevealUrl(string $phone, string $revealId, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 10 * 60;
        $base = V2PinConfirmUrls::publicBaseUrl();
        $token = PinConfirmTokenService::issueAgentKeyReveal($revealId, $phone, $expiresAt);

        return rtrim($base, '/') . '/reveal-agent-key.php?token=' . rawurlencode($token);
    }

    public static function buildActionUrl(string $phone, string $actionId, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 10 * 60;
        $base = V2PinConfirmUrls::publicBaseUrl();
        $token = PinConfirmTokenService::issueAgentPasskeyAction($actionId, $phone, $expiresAt);

        return rtrim($base, '/') . '/agent-passkey-action.php?token=' . rawurlencode($token);
    }
}
