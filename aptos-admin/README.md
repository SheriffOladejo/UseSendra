# Sendra Aptos Wallet Admin

Admin dashboard for the Sendra Aptos wallet (`sendra_db`). Separate from the logistics admin at `/logistics/admin`.

## URLs

| Resource | Path |
|---|---|
| Dashboard | `https://usesendra.com/aptos/admin/` |
| API | `https://usesendra.com/aptos/api/` |

## Local development

```bash
cd aptos-admin
npm install
npm run dev
```

Dev server runs on port **5175** and proxies `/aptos/api` to production.

## Deploy

1. Set `APTOS_ADMIN_PASSWORD` in `.env` on the server.
2. Wire the API (one-time): run `./deploy-api.sh` and ensure nginx routes `/aptos/api` to PHP (same pattern as `/logistics/api`).
3. Build and deploy the frontend:

```bash
cd aptos-admin
./deploy.sh
```

## API backend

- Entry: `aptos-admin-api/index.php`
- Service: `src/Services/AptosAdminApiService.php`
- Controller: `src/Controllers/AptosAdminController.php`
- Database: Aptos wallet (`sendra_db` via `WHATSAPP_APTOS_PHONE_NUMBER_ID` bot config)

## Overview metrics

| Card | Algorithm |
|---|---|
| **Total volume** | Confirmed `transaction_history` inflows + outflows (USDC/USDT) |
| **Inflow** | Sum of confirmed `direction = in` rows; success rate from on-ramp pending txs |
| **Outflow** | Sum of confirmed `direction = out` rows; success rate from off-ramp pending txs |
| **Revenue** | 0.5% of confirmed on-ramp + off-ramp volume |
| **Total transactions** | Confirmed history rows + confirmed ramp/transfer/swap pending rows |
| **Vouchers** | Claimed / total; success rate = claimed / (claimed + expired) |
