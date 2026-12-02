#!/usr/bin/env bash
# Confirm production still points at /var/www/sendra/wallet (not app/).
set -euo pipefail

LIVE=/var/www/sendra/wallet
NGINX_SITE=/etc/nginx/sites-enabled/usesendra.com
FAIL=0

ok() { printf 'OK  %s\n' "$*"; }
bad() { printf 'BAD %s\n' "$*"; FAIL=1; }

# Prefer rg when present; fall back to grep -E (sendra user PATH may lack rg).
if command -v rg >/dev/null 2>&1; then
  search() { rg -n "$@" ; }
  search_q() { rg -q "$@" ; }
else
  search() { grep -nE "$@" ; }
  search_q() { grep -qE "$@" ; }
fi

echo "Expected live tree: $LIVE"
echo

if [[ ! -f "$NGINX_SITE" ]]; then
  bad "missing nginx site $NGINX_SITE"
else
  # Money surfaces must not be served from /var/www/sendra/app or archive/.
  while IFS= read -r line; do
    case "$line" in
      *'/var/www/sendra/app/'*|*'/var/www/sendra/archive/'*)
        bad "nginx still points at app/archive: $line"
        ;;
    esac
  done < <(search 'SCRIPT_FILENAME /var/www/sendra/' "$NGINX_SITE" || true)

  for must in webhook.php CentiivWebhook.php BoundlessPayWebhook.php KoraWebhook.php confirm-pin-v2.php unified-passkey-setup.php; do
    if search_q "SCRIPT_FILENAME ${LIVE}/${must}" "$NGINX_SITE"; then
      ok "nginx ${must} → wallet"
    else
      bad "nginx missing wallet SCRIPT_FILENAME for ${must}"
    fi
  done
fi

if command -v pm2 >/dev/null 2>&1; then
  export HOME="${HOME:-/home/sendra}"
  export PM2_HOME="${PM2_HOME:-/home/sendra/.pm2}"
  for name in aptos-service stellar-service arc-service; do
    cwd="$(pm2 jlist 2>/dev/null | python3 -c '
import json,sys
name=sys.argv[1]
try:
  procs=json.load(sys.stdin)
except Exception:
  procs=[]
for p in procs:
  if p.get("name")==name:
    print((p.get("pm2_env") or {}).get("pm_cwd") or "")
    break
' "$name" 2>/dev/null || true)"
    if [[ "$cwd" == "$LIVE/"* || "$cwd" == "$LIVE" ]]; then
      ok "pm2 $name cwd=$cwd"
    else
      bad "pm2 $name cwd=$cwd (expected under $LIVE)"
    fi
  done
else
  bad "pm2 not available in this shell"
fi

CRON_SRC=""
if crontab -l 2>/dev/null | search_q '/var/www/sendra/'; then
  CRON_SRC="$(crontab -l 2>/dev/null || true)"
elif [[ -r /var/spool/cron/crontabs/root ]]; then
  CRON_SRC="$(cat /var/spool/cron/crontabs/root)"
fi

if [[ -n "$CRON_SRC" ]]; then
  if printf '%s\n' "$CRON_SRC" | search_q '/var/www/sendra/wallet/'; then
    ok "crontab references wallet/"
  else
    bad "crontab has no /var/www/sendra/wallet/ entries"
  fi
  if printf '%s\n' "$CRON_SRC" | search_q 'cron_oneclick_onramp_poll\.php|run_stellar_pool_index'; then
    if printf '%s\n' "$CRON_SRC" | search 'cron_oneclick_onramp_poll\.php|run_stellar_pool_index' | search_q '/var/www/sendra/app/'; then
      bad "money cron still under /var/www/sendra/app/"
    else
      ok "money poller crons not under app/"
    fi
  fi
else
  printf 'WARN could not read root crontab in this shell (nginx/pm2 checks still apply)\n'
fi

if [[ -f /var/www/sendra/public/aptos/api/index.php ]]; then
  if search_q "$LIVE/aptos-admin-api" /var/www/sendra/public/aptos/api/index.php; then
    ok "aptos admin API wrapper → wallet"
  else
    bad "aptos admin API wrapper does not require wallet/aptos-admin-api"
  fi
fi

echo
if [[ "$FAIL" -eq 0 ]]; then
  echo "Live tree checks passed."
  exit 0
fi
echo "Live tree checks FAILED."
exit 1
