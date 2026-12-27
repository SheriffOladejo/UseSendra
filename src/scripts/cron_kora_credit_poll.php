<?php

/**
 * Progress Kora MoMo/bank payouts stuck on awaiting_kora_credit when charge.success
 * webhooks are missing. Uses live Kora NGN balance and re-sizes exact dest when covered.
 *
 * Crontab:
 *   * * * * * php /var/www/sendra/wallet/src/scripts/cron_kora_credit_poll.php >> /var/log/kora_credit_poll.log 2>&1
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/config/bootstrap_env.php';
require dirname(__DIR__, 2) . '/config/Database.php';

use App\Services\SendraKoraRampService;

$bots = require dirname(__DIR__, 2) . '/config/Bots.php';
$aptosPhoneId = sendra_env_required('WHATSAPP_APTOS_PHONE_NUMBER_ID');
$bot = $bots[$aptosPhoneId] ?? null;
if ($bot === null) {
    fwrite(STDERR, "Unknown WHATSAPP_APTOS_PHONE_NUMBER_ID\n");
    exit(1);
}

$db = Database::getInstance($bot['db_config'], false)->getConnection();
$stats = SendraKoraRampService::progressAwaitingKoraCredits($db);
echo gmdate('c')
    . ' kora_credit_poll'
    . ' scanned=' . $stats['scanned']
    . ' converted=' . $stats['converted']
    . ' deferred=' . $stats['deferred']
    . ' errors=' . $stats['errors']
    . PHP_EOL;
