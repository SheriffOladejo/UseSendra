# Sendra

Sendra is a WhatsApp-first money product. Users buy, sell, send, and receive
digital dollars in chat. Web pages cover PIN confirmation, KYC, the wallet
client, the marketing site, and internal admin tools.

Production on this VPS is one PHP tree plus two Node signing services, Nginx,
cron, and MySQL. The old paths `/var/www/html/coinectra` and
`/var/www/usesendra.com/public_html` are gone. Do not look there.

## TL;DR for an agent

1. **Live tree is `/var/www/sendra/wallet`.** Nginx, PM2 signers, cron, and admin APIs use that path. Edit and debug there.
2. `/var/www/sendra/app` is an **archive stub**; the former tree is under `archive/app-*`. Do not edit those — they are not live.
3. `/var/www/sendra/logistics` is the logistics bot tree (served for logistics admin API / logistics cron). It is not the Aptos money bot.
4. Before claiming a change is live, run `wallet/scripts/verify_live_tree.sh` (or check nginx `SCRIPT_FILENAME`, `pm2` cwd, and crontab paths).
5. `webhook.php` is the WhatsApp entry. Aptos WhatsApp always enters `aptos-v2` `Kernel`.
6. Money state lives in Aptos MySQL (`APTOS_DB_*` in `wallet/.env`). `pending_transactions.human_description` is JSON, not prose.
7. Investigation is read-only unless the user explicitly asks to retry, disburse, or message the user.
8. Do not leave temporary helper scripts in the tree.

## Server layout

```text
/var/www/sendra/
├── wallet/              LIVE money bot: PHP, aptos/stellar/arc services, most crons
├── public/              Nginx document root for usesendra.com (static + thin API wrappers)
├── ip-default/          Bare-IP default vhost (static, no PHP)
├── app/                 Archive stub (README only) — not live
├── archive/app-*        Frozen former app/ tree (kept, not deleted)
└── logistics/           Logistics bot + logistics admin API / logistics crons
```

| Surface | URL | Backing path |
|---|---|---|
| Marketing site | `https://usesendra.com` | `/var/www/sendra/public` (`index.html`) |
| Wallet client SPA | `https://usesendra.com/client` | `/var/www/sendra/public/client` |
| WhatsApp webhook | `https://usesendra.com/webhook.php` | `/var/www/sendra/wallet/webhook.php` |
| Nodit / Aptos indexer | `https://usesendra.com/nodit.php` | `/var/www/sendra/wallet/nodit.php` |
| Centiiv webhook | `https://usesendra.com/CentiivWebhook.php` | `/var/www/sendra/wallet/CentiivWebhook.php` |
| Daya webhook | `https://usesendra.com/DayaWebhook.php` | `/var/www/sendra/wallet/DayaWebhook.php` |
| BoundlessPay webhook | `https://usesendra.com/BoundlessPayWebhook.php` | `/var/www/sendra/wallet/BoundlessPayWebhook.php` |
| Kora webhook | `https://usesendra.com/KoraWebhook.php` | `/var/www/sendra/wallet/KoraWebhook.php` |
| PIN (legacy / v2) | `/confirm-pin.php`, `/confirm-pin-v2.php` | matching files in `wallet/` |
| Passkey setup / confirm | `/unified-passkey-setup.php`, `/*-passkey-*.php` | matching files in `wallet/` |
| KYC | `/kyc-verify.php` | `wallet/kyc-verify.php` |
| Aptos admin API | `https://usesendra.com/aptos/api/` | `public/aptos/api/index.php` → `wallet/aptos-admin-api` |
| Logistics admin API | `https://usesendra.com/logistics/api/` | `public/logistics/api/index.php` → `logistics/logistics-admin-api` |
| Aptos admin SPA | `/aptos/admin` | `/var/www/sendra/public/aptos/admin` |
| Logistics admin SPA | `/logistics/admin` | `/var/www/sendra/public/logistics/admin` |
| Aptos signer | `http://127.0.0.1:3001` | PM2 `aptos-service` → `wallet/aptos-service/dist/index.js` |
| Stellar signer | `http://127.0.0.1:3002` | PM2 `stellar-service` → `wallet/stellar-service/src/index.js` |
| Arc signer | `http://127.0.0.1:3003` | PM2 `arc-service` → `wallet/arc-service/src/index.js` |
| Bare IP :80 | default server | `/var/www/sendra/ip-default` (no PHP) |

Nginx site: `/etc/nginx/sites-available/usesendra.com` (enabled under `sites-enabled`).
Only the exact PHP locations there are executed. Any other `*.php` under `public/`
returns 404. PHP-FPM is 8.2 (`unix:/run/php/php8.2-fpm.sock`).

`freeze-account.php` is the exception that runs from `public/`, not `wallet/`.

### Preventing edits to the wrong tree

- Agents: follow `/var/www/sendra/AGENTS.md` and `.cursor/rules/live-tree.mdc`.
- Humans / CI: run `wallet/scripts/verify_live_tree.sh` after deploy or nginx/PM2/cron changes.
- Do not revive production code under `app/` or `archive/`.

## Code map (`/var/www/sendra/wallet`)

| Path | Role |
|---|---|
| `webhook.php` | Meta WhatsApp webhook and a few query-string actions |
| `confirm-pin.php`, `confirm-pin-v2.php` | PIN pages. v2 is web-only; chat does not accept a 6-digit PIN |
| `kyc-verify.php` | KYC page |
| `nodit.php`, `aptos_indexer_webhook.php` | Aptos deposit / indexer callbacks |
| `CentiivWebhook.php` | Centiiv fiat on-ramp, off-ramp, intermediary disburse |
| `DayaWebhook.php` | Daya ramp callback |
| `KoraWebhook.php` | Kora credits (`charge.*`) + payout debits (`transfer.*`) |
| `PaystackWebhook.php` | Paystack |
| `monitor.php` | Anomaly cron (large tx, velocity, failure spike, aptos-service and arc-service health) |
| `aptos-v2/` | Live Aptos WhatsApp bot (step router). Read `aptos-v2/README.md` |
| `src/Controllers` | Logistics webhook controller and older entry logic |
| `src/Services` | Centiiv, 1Click, Daya, Panora, Stellar pool indexer, Arc USDC indexer, buy quotes, KYC, WhatsApp |
| `src/Steps` | Logistics step router (not the Aptos bot) |
| `src/scripts` | Cron pollers and manual recovery scripts |
| `scripts/` | Shell wrappers that run a PHP job four times a minute |
| `config/Bots.php` | WhatsApp phone-number id → bot name + database |
| `config/Database.php`, `config/bootstrap_env.php` | DB and `.env` |
| `aptos-service/` | Node signer. Built output is `dist/index.js`. Port 3001 |
| `stellar-service/` | Node C-wallet signer. Runs `src/index.js` directly. Port 3002 |
| `arc-service/` | Node Arc USDC signer (viem). Runs `src/index.js` directly. Port 3003 |
| `aptos-admin-api/`, `logistics-admin-api/` | Admin JSON APIs included by `public/*/api/index.php` |
| `admin/`, `aptos-admin/` | Admin SPA sources. Served builds live under `public/` |
| `migrations/` | SQL migrations |
| `agent-api/` | Agent Intent API front controller + developer README |
| `agents-api/` | x402 demo article paywall (humans + agents) |
| `docs/sendra-agentic-payments.md` | Hackathon: policy, dashboard, MCP, passkey vs autonomous agent wallets |
| `agent-dashboard.php` | Owner agents dashboard (WhatsApp-issued signed link) |
| `agent-mcp/` | MCP connector for Claude / other LLMs (PM2 `agent-mcp`, port 3004) |
| `var/log/` | App logs written by PHP (indexer webhook, post-PIN offramp) |
| `var/ramp_health.json` | Last Centiiv / 1Click / NEAR probe (`cron_ramp_health.php`) |
| `var/sendra_intermediary_disburse/` | Idempotency files for Centiiv intermediary bank disburse |

API: `https://api.usesendra.com/v1` · Docs/hub: `https://agents.usesendra.com/` · Docs: `https://agents.usesendra.com/docs/`  
Mirrors: `https://usesendra.com/agents/` · `https://usesendra.com/agent/api/v1`

### Aptos v2 request path

```text
WhatsApp
  -> webhook.php
  -> aptos-v2 Bootstrap/Kernel.php
  -> in-progress users.chat_context step, or IntentRouter for a new command
  -> Steps/* (Buy, Sell, Send, Swap, …)
  -> pending_transactions and/or buy_quote_jobs
  -> PIN page confirm-pin-v2.php
  -> aptos-service :3001, stellar-service :3002, or arc-service :3003
  -> cron pollers finish the provider leg and send the receipt
```

Logistics WhatsApp uses `LogisticsMessageController` unless
`APTOS_V2_TEST_ON_LOGISTICS=1`, which sends that number through the Aptos v2 Kernel.

Shared integrations stay in `src/Services` (Centiiv, 1Click, Daya, Panora, vouchers, KYC).

## Processes and cron

PM2 user is `sendra` (`pm2 list`, `pm2 logs <name>`). Logs:
`/home/sendra/.pm2/logs/aptos-service-*.log`, `stellar-service-*.log`, and `arc-service-*.log`.

Root crontab (live). Money-bot commands use `/var/www/sendra/wallet` (logistics crons use `/var/www/sendra/logistics`):

| Schedule | Command | Log |
|---|---|---|
| every 5 min | `monitor.php` | `/var/log/sendra-monitor.log` |
| every minute, 4× | `scripts/run_indexer_poller_15s.sh` | `/var/log/sendra-indexer-poller.log` |
| every minute, 4× | `scripts/run_buy_quote_worker_15s.sh` | `/var/log/sendra_buy_quote_poll.log` |
| every minute | `scripts/run_stellar_pool_index_15s.sh` | `/var/log/sendra_stellar_pool_index.log` |
| every minute, 4× | `scripts/run_arc_index_15s.sh` | `/var/log/sendra_arc_index.log` |
| every minute | `src/scripts/cron_oneclick_offramp_poll.php` | `/var/log/oneclick_poll.log` |
| every minute | `src/scripts/cron_oneclick_onramp_poll.php` | `/var/log/oneclick_onramp_poll.log` |
| every minute | `src/scripts/cron_daya_ramp_poll.php` | `/var/log/daya_ramp_poll.log` |
| every 2 min | `src/scripts/cron_ramp_health.php` | `/var/log/sendra_ramp_health.log` |
| 02:10 daily | `scripts/db_dump_daily.sh` | `/var/log/sendra-db-dump.log` |

`src/scripts/cron_oneclick_deposit_poll.php` (Solana / cross-chain deposit rows)
exists in the repo and is **not** in this crontab. If those `tx_type`s are
stuck, the poller is not running unless something else invokes it.

Restart signers (from the `sendra` user):

```bash
pm2 restart aptos-service
pm2 restart stellar-service
pm2 restart arc-service
curl -sS http://127.0.0.1:3001/health
curl -sS http://127.0.0.1:3002/health
curl -sS http://127.0.0.1:3003/health
```

`aptos-service` must be rebuilt (`npm run build` in `wallet/aptos-service`) before
a TypeScript change is live. `stellar-service` and `arc-service` run `src/index.js` with no build step.

## Databases

Credentials are in `/var/www/sendra/wallet/.env` (live). Archived copies under `archive/app-*` are stale — do not assume they are what production loads. Do not print them.

| Bot | Env keys | Default name | Used for |
|---|---|---|---|
| Aptos / Sendra money | `APTOS_DB_HOST`, `APTOS_DB_NAME`, `APTOS_DB_USER`, `APTOS_DB_PASS` | `sendra_db` | users, pending rows, ledger |
| Logistics | `LOGISTICS_DB_*` | `sendra_logistics_db` | logistics bot only |

`config/Bots.php` maps `WHATSAPP_APTOS_PHONE_NUMBER_ID` and
`WHATSAPP_LOGISTICS_PHONE_NUMBER_ID` to those databases. Phone numbers in
`users.phone_number` and `pending_transactions.user_phone` are digits only,
no `+` (`080…` is stored as `23480…`).

```bash
cd /var/www/sendra/wallet
set -a && source .env && set +a
mysql -h "$APTOS_DB_HOST" -u "$APTOS_DB_USER" -p"$APTOS_DB_PASS" "$APTOS_DB_NAME"
```

## Debugging a stuck transaction

Read rows and logs first. Do not `UPDATE` status, do not run the recovery
scripts below, and do not send WhatsApp, unless the user asked for that action.

`/var/www/html/php-debug.log` is very large. Search it; do not open it whole.

### 1. Find the user and the row

```sql
SELECT Id, phone_number, chat_context, aptos_address, stellar_address, updated_at
FROM users
WHERE phone_number IN ('2348012345678', '08012345678')
LIMIT 5;

SELECT id, tx_type, status, amount, currency, tx_hash, recipient_address,
       created_at, expires_at, LEFT(human_description, 4000) AS meta
FROM pending_transactions
WHERE user_phone = '2348012345678'
ORDER BY created_at DESC
LIMIT 15;

SELECT id, direction, activity_type, amount, currency, status, tx_hash, created_at
FROM transaction_history
WHERE user_phone = '2348012345678'
ORDER BY created_at DESC
LIMIT 15;
```

Search by provider id when that is all you have (Centiiv order id, 1Click
deposit address, tx hash). `human_description` is a JSON string:

```sql
SELECT id, tx_type, status, created_at, LEFT(human_description, 2000) AS meta
FROM pending_transactions
WHERE human_description LIKE '%ORDER_OR_HASH%'
   OR tx_hash = 'HASH'
   OR id = 'PENDING_ID'
ORDER BY created_at DESC
LIMIT 10;
```

`users.chat_context` is the in-progress WhatsApp step (`flow` + `step`). A user
who never reached PIN often has a step set and a `pending` row with no provider id.

### 2. Read `status` and `tx_type`

`pending_transactions.status` values used by the app: `pending`, `processing`,
`confirmed`, `completed`, `failed`, `cancelled`, `expired`.

| `tx_type` | What it is | Who advances it |
|---|---|---|
| `onramp_oneclick_centiiv` | Buy: NGN in via Centiiv, 1Click bridge onto Aptos | `cron_oneclick_onramp_poll.php` while `status IN ('pending','confirmed')` and JSON `need_oneclick_poll` is true. Aptos indexer can also complete it |
| `onramp_daya_aptos` | Buy via Daya | `cron_daya_ramp_poll.php` (last 48h, `pending`/`confirmed`) and `DayaWebhook.php` |
| `offramp_oneclick_centiiv`, `offramp_panora_oneclick_centiiv` | Sell: Aptos → 1Click → Centiiv NGN | `cron_oneclick_offramp_poll.php` while `status = 'confirmed'` and `need_oneclick_poll` |
| `offramp_stellar_centiiv` | Sell: Stellar C → Centiiv | same offramp poller, plus Centiiv webhook |
| `offramp_arc_centiiv` | Sell: Arc USDC → Centiiv | same offramp poller, plus Centiiv webhook |
| `onramp_oneclick_centiiv` with `dest_chain=arc` | Buy: NGN in via Centiiv, USDC paid to the user's Arc address | Arc indexer sends the credit message and the buy receipt. No 1Click poll |
| `offramp_daya_aptos` | Sell via Daya | Daya poller + webhook |
| `onramp_daya_polymarket` | Polymarket on-ramp | Daya / polymarket services |
| `transfer` | Send stablecoins | PIN → `aptos-service`, `stellar-service`, or `arc-service`. No cron |
| `panora_wallet_swap` | USDT ↔ USDC | PIN → Aptos signer. No cron |
| `voucher_escrow_fund` | Voucher escrow | PIN → signer |
| `deposit_1click_solana`, `deposit_1click_crosschain` | Inbound cross-chain deposit | `cron_oneclick_deposit_poll.php`, which is **not** on the live crontab |

`buy_quote_jobs` (table from `migrations/20260612_buy_quote_jobs.sql`) is the
queue before a buy row exists. Status enum: `pending`, `processing`, `done`,
`failed`, `cancelled`. Worker: `run_buy_quote_worker_15s.sh`.

`stellar_pool_deposits` is inbound Stellar USDC/USDT paid to the shared G with
the user’s memo. Statuses include `pending`, `failed`, `unmatched`, `credited`.
Worker: `run_stellar_pool_index_15s.sh`.

`arc_deposits` is inbound Arc USDC paid to a user's `arc_address`. The indexer
stores `arc_indexer_state.last_block` and only reads system `Transfer` logs
(18 decimals). Worker: `run_arc_index_15s.sh`.

### 3. Interpret the JSON (`human_description`)

| Field | Meaning |
|---|---|
| `need_oneclick_poll` | `true` means the 1Click cron should still be calling 1Click. `false` means it stopped on purpose |
| `oneclick_swap_status` | Provider status: `SUCCESS`, `PENDING_DEPOSIT`, `INCOMPLETE_DEPOSIT`, `FAILED`, `REFUNDED`, `NOT_FOUND` (3× HTTP 404) |
| `oneclick_404_count` | Consecutive 1Click 404s. At 3 the offramp poller clears `need_oneclick_poll` |
| `oneclick_bridge_user_notified` | User already told about a bridge problem; poller skips the row |
| `indexer_deposit_notified`, `buy_receipt_sent`, `sell_receipt_sent` | Chain leg or receipt already done. On-ramp poller skips when both indexer notify and buy receipt are set |
| `daya_funding_account_id` | Daya account the poller matches deposits against |
| `daya_completed_notified` | Daya completion already sent |
| `oneclick_deposit_memo` | Memo passed to 1Click `getStatus` |

There is no 1Click manual-refund API in this repo. `NOT_FOUND` / `REFUNDED` /
`FAILED` needs a human decision, not a status flip.

A row is stuck when it is old and still matches a poller filter:

- Buy: `onramp_oneclick_centiiv`, status `pending` or `confirmed`, `need_oneclick_poll` true, and no `buy_receipt_sent`.
- Sell: offramp `tx_type` above, status `confirmed`, `need_oneclick_poll` true.
- Daya: `onramp_daya_aptos` or `offramp_daya_aptos`, status `pending` or `confirmed`, none of the receipt/notified flags, and `created_at` within 48 hours. Older than 48h is invisible to the Daya poller.
- Quote: `buy_quote_jobs.status` in `pending` or `processing` past `expires_at`, or `processing` with an old `claimed_at` (worker died after claim).
- Stellar receive: `stellar_pool_deposits.status` in `pending`, `failed`, or `unmatched`. `unmatched` means the memo did not map to a user. Read the `error` column.
- Arc receive: `arc_indexer_state.last_block` should move forward. A missing credit is a log the indexer has not passed yet, or a `transaction_history` row that already has that `tx_hash` (internal send already notified the recipient).

`confirmed` on a send/swap usually means the signer already submitted. Check
`tx_hash` on the explorer and `transaction_history` before treating it as stuck.

### 4. Logs, in this order

```bash
# Is the poller actually running? Each of these should have a line from the last minute.
tail -n 30 /var/log/oneclick_onramp_poll.log
tail -n 30 /var/log/oneclick_poll.log
tail -n 30 /var/log/daya_ramp_poll.log
tail -n 30 /var/log/sendra_buy_quote_poll.log
tail -n 30 /var/log/sendra_stellar_pool_index.log
tail -n 30 /var/log/sendra_arc_index.log

# Provider health cache written every 2 minutes
python3 -m json.tool /var/www/sendra/wallet/var/ramp_health.json | head -80

# Search by phone, pending id, order id, or tx hash. php-debug.log is huge.
rg -n "PENDING_ID|2348012345678|ORDER_ID" /var/www/html/php-debug.log | tail -n 50

# webhook.php does not set error_log (that ini line is commented). FPM catches those.
rg -n "WEBHOOK|PIN_CONFIRM|PENDING_ID" /var/log/fpm-php.www.log | tail -n 40

# Signer and post-PIN
tail -n 80 /home/sendra/.pm2/logs/aptos-service-error.log
tail -n 80 /home/sendra/.pm2/logs/stellar-service-error.log
tail -n 80 /home/sendra/.pm2/logs/arc-service-error.log
tail -n 40 /var/www/sendra/wallet/var/log/offramp_after_pin.log
tail -n 40 /var/www/sendra/wallet/var/log/aptos-indexer-webhook.log
tail -n 20 /var/log/nginx/error.log
```

`SENDRA_PHP_ERROR_LOG` in `wallet/.env` points CLI and cron `error_log()` at
`/var/www/html/php-debug.log`. `CentiivWebhook.php` sets that path itself.
`webhook.php` relies on the FPM pool log `/var/log/fpm-php.www.log`.

Silence in a poller log (no timestamp for several minutes) means cron or PHP
startup failed. A fresh timestamp plus the row still `need_oneclick_poll` means
1Click is still non-terminal (`PENDING_DEPOSIT` and similar). Check
`oneclick_swap_status` in the JSON and `var/ramp_health.json`.

Signer health:

```bash
curl -sS -m 5 -o /dev/null -w "aptos %{http_code}\n" http://127.0.0.1:3001/health
curl -sS -m 5 -o /dev/null -w "stellar %{http_code}\n" http://127.0.0.1:3002/health
curl -sS -m 5 -o /dev/null -w "arc %{http_code}\n" http://127.0.0.1:3003/health
```

`monitor.php` alerts when aptos-service or arc-service is not HTTP 200. Stellar is not in that check.

### 5. Stellar receive vs spend

| Address | Role |
|---|---|
| Operator G | One classic account. Deploys each user C, pays XLM fees, receives deposits (G + memo), sweeps to the user’s C |
| User C | One `simple_account` per user. Balance is on the SAC. Spends do not use the user’s XLM |

Deposit path: payment to G with memo → `SendraStellarPoolIndexerService` →
`stellar_pool_deposits` → `POST /transactions/sweep-to-c` on stellar-service.

Spend path: after PIN, stellar-service submits a SAC `transfer` from the user’s
C. G is the fee source. The C authorizes with the per-user Ed25519 stored
encrypted by stellar-service. Compromising G does not spend balances already on
user Cs.

Code: `stellar-service/`, `src/Services/SendraStellarPoolIndexerService.php`,
`aptos-v2/src/Support/Stellar*.php`. Operator secret:
`stellar-service/.env.operator` (do not print it).

Internal routes (header `X-Internal-Secret`): `GET /health`,
`POST /accounts/create`, `POST /accounts/balance`,
`POST /transactions/execute-gasless`, `POST /transactions/sweep-to-c`.

Aptos signer routes: `GET /health`, `POST /accounts/create`,
`POST /transactions/execute`.

### 6. Arc receive vs spend

USDC only. Each user has one EVM address in `users.arc_address`. There is no shared deposit account and no memo.

| Piece | Role |
|---|---|
| User address | Receive address, Centiiv on-ramp destination, and the key that signs sends |
| USDC ERC-20 | `0x3600000000000000000000000000000000000000` (6 decimals). Gas is the same USDC balance (native 18 decimals) |
| Indexer | System emitter `0xffffFFFfFFffffffffffffffFfFFFfffFFFfFFfE` only. Do not also index the ERC-20 address |

Buy: Centiiv `network: ARC`, USDC paid to `arc_address`. The indexer sends the credit WhatsApp and `SendraBuyReceiptDelivery` sends the buy receipt when the on-chain amount matches the pending buy. The Centiiv buy webhook does not send the Aptos “still converting” message for Arc.

Sell: `offramp_arc_centiiv`. After PIN, `arc-service` sends USDC to Centiiv’s temporary Arc address. The bank receipt is the existing Centiiv webhook (`FULFILLED`, or the intermediary disburse webhook when that payout path is on). There is no Arc-specific webhook event.

Internal send: after PIN the sender gets “Arc transfer confirmed” and the recipient gets “You received …”. The indexer skips a second credit message when `transaction_history` already has that tx hash.

Code: `arc-service/`, `src/Services/SendraArcIndexerService.php`, `aptos-v2/src/Support/Arc*.php`, `aptos-v2/src/Services/Sell/NativeArcOfframpExecutionService.php`. Encryption key is the same `ENCRYPTION_KEY` / `NEW_ENCRYPTION_KEY` as the other signers (loaded from `stellar-service/.env` when it is not in `wallet/.env`).

Internal routes (header `X-Internal-Secret`): `GET /health`, `POST /accounts/create`, `POST /accounts/balance`, `POST /transactions/execute`.

### 7. Recovery scripts (side effects)

These live in `wallet/src/scripts`. They talk to providers and can message the user
on WhatsApp. Run one only when the user asked to repair that case. Working
directory: `/var/www/sendra/wallet`.

| Script | Use |
|---|---|
| `recover_intermediary_disburse.php <centiiv_order_id> [phone]` | Centiiv order fulfilled but the bank disburse webhook was missed |
| `manual_centiiv_disburse.php` | Manual Centiiv disburse |
| `run_offramp_after_pin.php` | Re-enter post-PIN sell execution |
| `resend_buy_receipt.php` | Resend a buy receipt for `onramp_oneclick_centiiv` or `onramp_daya_aptos` |
| `resend_receipt.php` | Resend a receipt |
| `debug_buy_quote_once.php` | One buy-quote worker pass |

Idempotency files for intermediary disburse:
`wallet/var/sendra_intermediary_disburse/<order>.json`. If a file exists, the
webhook treats that order as already queued.

## Other logs and flags

| Path | What |
|---|---|
| `/var/log/sendra-monitor.log` | Large tx, velocity, failure spike, aptos-service down |
| `/var/log/sendra_ramp_health.log` | Probe summary line |
| `wallet/var/ramp_health.json` | Same probe as JSON. Sell UI reads this |
| `/var/log/php8.2-fpm.log` | FPM master |
| `/var/log/nginx/error.log` | Nginx |

Flags in `wallet/.env`:

- Aptos WhatsApp always uses the v2 Kernel (`config/Bots.php` controller `AptosV2Kernel`).
- `APTOS_V2_TEST_ON_LOGISTICS=1` routes the logistics number into v2.
- `APTOS_V2_PUBLIC_BASE_URL` is the origin for v2 PIN and KYC links.
- `SENDRA_ONECLICK_ONRAMP_POLL=0` disables the buy 1Click poller.
- `SENDRA_STELLAR_POOL_INDEX=0` disables the Stellar G+memo indexer.
- `SENDRA_ARC_INDEX=0` disables the Arc USDC indexer.
- `ARC_SERVICE_URL` defaults to `http://127.0.0.1:3003`. `ARC_RPC_URL` defaults to `https://rpc.mainnet.arc.io`.
- `SENDRA_RAMP_HEALTH_CACHE` overrides the ramp health JSON path.
- Kora recipient-exact payout fees (no Kora fee-quote API; schedule in `SendraKoraRampService::payoutFeeDest`):
  - `SENDRA_KORA_TZS_MOMO_FEE_FLAT` — override TZS MoMo/bank fee (default tiers: 2360 / 4720 / 9440 incl. VAT).
  - `SENDRA_KORA_MOMO_FEE_BPS` — fallback / GHS MoMo bps (default `116` ≈ 1.16%).
  - `SENDRA_KORA_BANK_FEE_BPS` — bank payout bps fallback (default `0`).
  - `SENDRA_KORA_DEPOSIT_FEE_BPS` — NGN→Kora deposit cushion (default `191`).
  - `SENDRA_BOUNDLESSPAY_PLATFORM_FEE_BPS` — Sendra markup on XOF funding (default `200` = 2%).
  - `SENDRA_BOUNDLESSPAY_TRANSFER_FEE_BPS` — BP MoMo fee cushion (default `0` until BP publishes a schedule).
  - `SENDRA_BOUNDLESSPAY_DEPOSIT_FEE_BPS` — BP wallet deposit cushion (default `0`).
  - `SENDRA_KORA_PLATFORM_FEE_BPS` — Sendra markup on Kora funding (default `200` = 2%).
  - Centiiv intermediary NGN disburse: `SENDRA_CENTIIV_DISBURSE_FEE_NGN_LOW` / `_HIGH` / `_THRESHOLD_NGN` (default ₦50 / ₦100 / ₦10k).

## Safe debugging rules

- Read logs, DB rows, and code before changing state.
- Do not send user WhatsApp (or trigger payouts) unless the user asked — **even inside the 24h window**. No debug pings to end users. See `.cursor/rules/no-debug-whatsapp.mdc`.
- Do not assume a flow is still on a legacy controller. Aptos chat is v2. Confirm with `config/Bots.php` and `aptos-v2/src/Bootstrap/Kernel.php`.
- Fix production in `/var/www/sendra/wallet` (and `public/` only for assets or the thin API front controllers). Do not edit `app/` or `archive/`.
- Delete temporary debug files when you are done.
- Provider secrets and `.env` stay out of chat output and out of commits.
