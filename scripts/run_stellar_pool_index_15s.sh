#!/bin/bash
# Credit Stellar pool G+memo deposits every 60s. Invoked once per minute from cron.
cd /var/www/sendra/wallet
LOG="${SENDRA_STELLAR_POOL_INDEX_LOG:-/var/log/sendra_stellar_pool_index.log}"
/usr/bin/php src/scripts/cron_stellar_pool_index.php >> "$LOG" 2>&1
