# Sendra Agent Intent API — developer guide

Integrate AI agents that **propose** USDC/USDT payments. Owners **approve** with a passkey (WhatsApp), or enable **autonomous** mode so a per-agent wallet pays within owner-set limits and approved merchants. Claude and other LLMs can connect over MCP.

Humans already hold unified passkeys on **Arc** (Circle Modular), **Stellar**, and Aptos. Agent Tier 0 settles on **Stellar**; Arc agent spends are next on the same Intent API.

Architecture & product thesis: [`../docs/sendra-agentic-payments.md`](../docs/sendra-agentic-payments.md)

## Base URLs

| | |
|---|---|
| **API (canonical)** | `https://api.usesendra.com/v1` |
| **MCP** | `https://agents.usesendra.com/mcp` |
| Docs / hub | `https://agents.usesendra.com/docs/` |
| Demo UI | `https://agents.usesendra.com/demo/web2-to-web3/` |
| x402 article | `https://agents.usesendra.com/api/demo/article` |
| Owner dashboard | WhatsApp: type `agents` |

Legacy mirrors (same backends): `https://usesendra.com/agent/api/v1`, `https://agents.usesendra.com/v1` (redirects).

---

## Quick start

### 1. Owner prerequisites (passkey mode)

1. User has a Sendra WhatsApp account.
2. User completed unified passkey setup (Arc + Stellar + Aptos; for agent Tier 0 set Stellar preferred wallet = passkey).
3. Stellar passkey address is funded with USDC (or USDT for `send`).

### 2. Create an agent

**Owner (preferred):** WhatsApp `create agent Claude` or the dashboard. Face ID reveals the key once.

**Admin / ops:**

```bash
curl -sS -X POST https://api.usesendra.com/v1/agents \
  -H "Content-Type: application/json" \
  -H "X-Agents-Admin-Secret: $SENDRA_AGENTS_ADMIN_SECRET" \
  -d '{
    "user_phone": "2348012345678",
    "name": "ResearchBot",
    "allow_autonomous": true
  }'
```

Response (store `api_key` once — it is not recoverable):

```json
{
  "agent_id": "…",
  "api_key": "sak_…_…",
  "user_phone": "2348012345678",
  "allow_autonomous": true,
  "warning": "Store api_key now; it is shown only once."
}
```

Revoke:

```bash
curl -sS -X POST "https://api.usesendra.com/v1/agents/$AGENT_ID/revoke" \
  -H "X-Agents-Admin-Secret: $SENDRA_AGENTS_ADMIN_SECRET"
```

Rotate key is an owner dashboard action. It replaces the API key on the **same** agent and keeps the wallet, limits, and merchants. Revoke disables that agent.

### 3. Authenticate as the agent

All agent routes:

```http
Authorization: Bearer sak_<prefix>_<secret>
Content-Type: application/json
```

Optional idempotency: header `Idempotency-Key: <string>` or body field `idempotency_key`.

---

## Endpoints

| Method | Path | Auth | Description |
|---|---|---|---|
| `POST` | `/agents` | Admin | Create agent API key (`X-Agents-Admin-Secret`); optional limits + `merchants[]` |
| `POST` | `/agents/{agent_id}/revoke` | Admin | Revoke key |
| `PATCH` | `/agents/{agent_id}/policy` | Admin | Update limits, pause, autonomous |
| `PUT`/`DELETE` | `/agents/{agent_id}/merchants` | Admin | Add / remove approved merchant |
| `GET` | `/me` | Agent | Metadata, policy, remaining daily budget, agent wallet |
| `GET` | `/balances` | Agent | Owner balances + `agent_wallet` |
| `GET` | `/addresses` | Agent | Owner addresses + agent wallet |
| `GET` | `/merchants` | Agent | Approved merchant allowlist |
| `GET` | `/x402?url=` | Agent | Fetch a public https 402 quote without paying |
| `POST` | `/intents/send` | Agent | Propose USDC/USDT send (Tier 0: Stellar; Arc next). Amounts keep up to 7 decimals |
| `POST` | `/intents/naira` | Agent | Propose a Nigerian naira bank payout. Always passkey. Kobo is rounded up to the next whole naira |
| `POST` | `/intents/x402` | Agent | Pay an x402 resource. Pass `url` for Stellar v2 sites; Sendra signs and retries with `PAYMENT-SIGNATURE`. Sendra demo still accepts amount + `pay_to` |
| `GET` | `/intents/{id}` | Agent | Poll intent status |
| `POST` | `/intents/{id}/cancel` | Agent | Cancel pending / awaiting approval |
| `POST` | `/intents/{id}/notify` | Agent | Re-ping owner after they open WhatsApp |

Paths above are relative to `/v1`.

---

## Modes

### `mode: "passkey"` (default — production-shaped)

1. Agent creates an intent.
2. Owner gets a WhatsApp **Authenticate** CTA (or utility template / open-chat prompt).
3. Owner confirms on the Stellar passkey page.
4. Agent polls until `completed` / `failed` / `cancelled` / `expired`.

**Requirement:** owner `preferred_stellar_wallet=passkey`.  
**Keys:** never exposed to the agent.

### `mode: "autonomous"` (owner-funded agent wallet → TEE)

1. Owner enables autonomous on the dashboard (Face ID) or admin creates the agent with `allow_autonomous: true`.
2. Sendra provisions a **per-agent custodial Stellar C**. Owner funds it from the passkey wallet.
3. Intent signs immediately from **that agent wallet** — no WhatsApp round-trip — still inside limits and the merchant allowlist.

This is **not** the owner’s passkey wallet. It models a future **TEE-sealed** agent wallet with the same API surface. Integrators only set `"mode":"autonomous"`; they never hold signing keys.

---

## Passkey send

```bash
export AGENT_API_KEY='sak_…'

curl -sS -X POST https://api.usesendra.com/v1/intents/send \
  -H "Authorization: Bearer $AGENT_API_KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: inv-42" \
  -d '{
    "amount": "1.00",
    "currency": "USDC",
    "chain": "stellar",
    "recipient": "G…",
    "purpose": "Pay supplier invoice 42",
    "mode": "passkey"
  }'
```

Example response:

```json
{
  "id": "a1b2…",
  "type": "send",
  "mode": "passkey",
  "status": "awaiting_approval",
  "amount": "1.00",
  "currency": "USDC",
  "chain": "stellar",
  "recipient": "G…",
  "purpose": "Pay supplier invoice 42",
  "pending_tx_id": "…",
  "confirm_url": "https://usesendra.com/confirm-stellar-passkey.php?…",
  "whatsapp": {
    "window": "inside",
    "notify_status": "sent_session",
    "fee_usd": 0
  },
  "expires_at": "…"
}
```

Poll:

```bash
curl -sS "https://api.usesendra.com/v1/intents/$ID" \
  -H "Authorization: Bearer $AGENT_API_KEY"
```

Cancel:

```bash
curl -sS -X POST "https://api.usesendra.com/v1/intents/$ID/cancel" \
  -H "Authorization: Bearer $AGENT_API_KEY"
```

### Request fields (`/intents/send`)

| Field | Required | Notes |
|---|---|---|
| `amount` | yes | Positive decimal string/number |
| `currency` | no | `USDC` (default) or `USDT` |
| `chain` | no | Tier 0: `stellar` only (Arc agent settlement planned on same field) |
| `recipient` | yes | Stellar `G…` / `C…` (or resolvable form supported by Sendra) |
| `purpose` | yes | Shown to the owner (max 512 chars) |
| `mode` | no | `passkey` (default) or `autonomous` |
| `memo` | no | Stellar memo object if needed |
| `idempotency_key` | no | Also accepted via `Idempotency-Key` header |

### Request fields (`/intents/naira`)

| Field | Required | Notes |
|---|---|---|
| `amount` | yes | Naira amount. Any decimal is rounded **up** to a whole naira (`15115.43` → `15116`) |
| `account` | yes | 10-digit Nigerian account number |
| `bank` | yes | Bank name, e.g. `OPay`, `GTBank`, `Paystack-Titan` |
| `purpose` | yes | Shown to the owner |
| `currency` | no | Owner Stellar funding asset: `USDC` (default) or `USDT` |
| `merchant_url` | no | https checkout URL. When the allowlist is on, the host must be an approved domain |
| `mode` | no | `passkey` only. The owner authorizes on WhatsApp |
| `idempotency_key` | no | Also accepted via `Idempotency-Key` header |

```bash
curl -sS -X POST https://api.usesendra.com/v1/intents/naira \
  -H "Authorization: Bearer $AGENT_API_KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: chowdeck-15116" \
  -d '{
    "amount": "15115.43",
    "account": "0123456789",
    "bank": "Paystack-Titan",
    "purpose": "Chowdeck checkout",
    "merchant_url": "https://chowdeck.com/store/checkout"
  }'
```

Sendra verifies the account, quotes the Stellar debit, then asks the owner to approve `send 15116 naira to …`.

---

## WhatsApp window & notify

| Owner WA window | What happens | `whatsapp.fee_usd` |
|---|---|---|
| Inside 23h | Free session CTA (`sent_session`) | `0` |
| Outside + `AGENT_WA_UTILITY_TEMPLATE` set | Paid utility template; fee accrued on `users.pending_agent_wa_fee_usd` | ~`0.0067` (Nigeria list; overridable) |
| Outside + no template | Status `needs_user_open_chat` | `0` until a paid template is used |

When status is `needs_user_open_chat`:

1. Ask the owner to message the Sendra WhatsApp number (opens the session).
2. Call notify:

```bash
curl -sS -X POST "https://api.usesendra.com/v1/intents/$ID/notify" \
  -H "Authorization: Bearer $AGENT_API_KEY"
```

### Fee hop (passkey)

If `pending_agent_wa_fee_usd > 0` (min billed **$0.01**), the next passkey `send` / `x402`:

1. Debits **net + fee** from the owner passkey wallet to Sendra’s Stellar voucher escrow.
2. After confirm, escrow keeps the fee and forwards **net** to the destination.
3. Clears accrued fee on success.

Statuses may briefly be `forwarding` / `forwarding_failed`; keep polling `GET /intents/{id}`.

---

## Autonomous demo send

```bash
curl -sS -X POST https://api.usesendra.com/v1/intents/send \
  -H "Authorization: Bearer $AGENT_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "amount": "0.05",
    "currency": "USDC",
    "chain": "stellar",
    "recipient": "G…",
    "purpose": "Autonomous demo payout",
    "mode": "autonomous",
    "idempotency_key": "demo-payout-1"
  }'
```

Returns `completed` or `failed` in one round-trip (no owner CTA).

---

## x402 payments

Owners can paste an https x402 URL in WhatsApp (`https://…`, `pay https://…`, or `agent Claude https://…`). Manual pastes always require passkey approval, even when that agent has autonomous on. After Face ID, the confirm page shows the unlocked JSON or HTML.

Sendra can pay two kinds of Stellar 402s:

1. **Sendra demo (v1)** — transfer USDC to `payTo`, then unlock with `intent_id`.
2. **Public Stellar x402 v2** (for example `https://stellar.org/x402-demo/api/protected/mainnet`) — fetch the quote, sign a Soroban `transfer` auth entry, retry with `PAYMENT-SIGNATURE`. The merchant facilitator settles. A plain transfer does **not** unlock these pages.

Approved merchants may be a Stellar wallet or an https domain. For every x402 payment Sendra fetches the live URL, verifies TLS for that host, and checks the allowlist against `payTo` or the live host. stellar.org currently uses one constant merchant address: `GCGUB2W3C53ACYA5GQD5JDLVGRUNYXHWXU3K4OCEWM6B6OGEDGFY5SAR`. You can approve that `payTo`, or approve `stellar.org`. If a site mints a new wallet on each quote, approve the domain and pass the https `url`.

### Discover the quote

```bash
curl -i https://agents.usesendra.com/api/demo/article

curl -sS "https://api.usesendra.com/v1/x402?url=https://stellar.org/x402-demo/api/protected/mainnet" \
  -H "Authorization: Bearer $AGENT_API_KEY"
```

Expect **402** with payment details (amount, `pay_to`, resource, network). Stellar v2 quotes use stroops (`100000` = `0.01` USDC).

### Agent pays a public Stellar page

```bash
curl -sS -X POST https://api.usesendra.com/v1/intents/x402 \
  -H "Authorization: Bearer $AGENT_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "url": "https://stellar.org/x402-demo/api/protected/mainnet",
    "mode": "autonomous",
    "purpose": "Unlock stellar.org x402 demo"
  }'
```

Passkey mode asks the owner to Face ID-sign the auth entry. After Face ID, the confirm page stays on Sendra and shows the captured paid JSON or HTML plus the Stellar transaction link. Autonomous mode signs with the agent C wallet. On success the intent `result.body` is the unlocked resource. A later unpaid GET of the merchant URL still returns 402.

### Agent pays the Sendra demo

```bash
curl -sS -X POST https://api.usesendra.com/v1/intents/x402 \
  -H "Authorization: Bearer $AGENT_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "amount": "0.01",
    "currency": "USDC",
    "pay_to": "G…",
    "resource": "https://agents.usesendra.com/api/demo/article",
    "network": "stellar",
    "mode": "passkey",
    "purpose": "Unlock From Web2 to Web3"
  }'
```

Aliases: `payTo` ↔ `pay_to`, `url` ↔ `resource`.

After the Sendra demo intent is `completed`, unlock:

```bash
curl -sS "https://agents.usesendra.com/api/demo/article?intent_id=$ID"

curl -sS -X POST https://agents.usesendra.com/api/demo/article/unlock \
  -H "Content-Type: application/json" \
  -d "{\"intent_id\":\"$ID\"}"
```

Humans can use `POST …/article/checkout` with `{ "phone": "234…" }` instead of the Agent API.

---

## Reads

```bash
curl -sS https://api.usesendra.com/v1/me \
  -H "Authorization: Bearer $AGENT_API_KEY"

curl -sS https://api.usesendra.com/v1/balances \
  -H "Authorization: Bearer $AGENT_API_KEY"

curl -sS https://api.usesendra.com/v1/addresses \
  -H "Authorization: Bearer $AGENT_API_KEY"
```

`balances` includes per-chain wallets plus `pending_agent_wa_fee_usd`.  
`addresses.stellar` exposes `active` / `passkey` / `custodial` / `preferred` / `deposit_memo`.

---

## Intent status reference

| Status | Mode | Action for agent |
|---|---|---|
| `awaiting_approval` | passkey | Poll |
| `needs_user_open_chat` | passkey | Prompt owner → `/notify` |
| `processing` | autonomous | Rare; usually returns terminal |
| `forwarding` | passkey + fee hop | Poll (may auto-retry hop-2) |
| `forwarding_failed` | passkey + fee hop | Poll / surface error |
| `completed` | both | Use `result.tx_hash` / explorer |
| `failed` | both | Read `error` |
| `cancelled` / `expired` | passkey | Stop; create a new intent if needed |

---

## Minimal TypeScript client sketch

```ts
const BASE = "https://api.usesendra.com/v1";

async function agentFetch(path: string, key: string, init: RequestInit = {}) {
  const res = await fetch(`${BASE}${path}`, {
    ...init,
    headers: {
      Authorization: `Bearer ${key}`,
      "Content-Type": "application/json",
      ...(init.headers || {}),
    },
  });
  const body = await res.json();
  if (!res.ok) throw new Error(body.error || res.statusText);
  return body;
}

export async function sendUsdc(opts: {
  key: string;
  amount: string;
  recipient: string;
  purpose: string;
  mode?: "passkey" | "autonomous";
  idempotencyKey?: string;
}) {
  return agentFetch("/intents/send", opts.key, {
    method: "POST",
    headers: opts.idempotencyKey
      ? { "Idempotency-Key": opts.idempotencyKey }
      : {},
    body: JSON.stringify({
      amount: opts.amount,
      currency: "USDC",
      chain: "stellar",
      recipient: opts.recipient,
      purpose: opts.purpose,
      mode: opts.mode ?? "passkey",
    }),
  });
}

export async function waitForIntent(
  key: string,
  id: string,
  { timeoutMs = 180_000, intervalMs = 2_000 } = {}
) {
  const start = Date.now();
  for (;;) {
    const intent = await agentFetch(`/intents/${id}`, key);
    if (
      ["completed", "failed", "cancelled", "expired"].includes(intent.status)
    ) {
      return intent;
    }
    if (Date.now() - start > timeoutMs) {
      throw new Error(`timeout waiting for intent ${id} (${intent.status})`);
    }
    await new Promise((r) => setTimeout(r, intervalMs));
  }
}
```

---

## Errors

JSON body: `{ "error": "…", "code": "…" }` with HTTP 4xx/5xx. Policy failures include `code`.

Common cases:

- `401` — missing/invalid Bearer key  
- `400` — validation, or policy `code`: `limit_exceeded`, `merchant_not_allowed`, `agent_paused`, `insufficient_agent_balance`  
- `404` — unknown route or intent  

## MCP

```text
POST https://agents.usesendra.com/mcp
Authorization: Bearer sak_…
```

Stdio: `SENDRA_AGENT_API_KEY=sak_… node /var/www/sendra/wallet/agent-mcp/src/stdio.js`

Default `sendra_send` mode is `passkey`. Never ask the owner for a passkey in the LLM chat. Naira payouts use `sendra_send_naira` / `POST /intents/naira` and always wait for owner approval.  

---

## Security checklist for integrators

- Store `api_key` in a secret manager; never log full keys.
- Prefer `mode=passkey` for anything touching real user balances.
- Use `idempotency_key` for every money-moving call.
- Treat `confirm_url` as owner-only; do not automate passkey ceremony.
- Autonomous mode is demo custody until TEE — scope funds accordingly.
- Revoke agents when the product session ends.

---

## Migrations / ops

```bash
mysql -h "$APTOS_DB_HOST" -u "$APTOS_DB_USER" -p"$APTOS_DB_PASS" "$APTOS_DB_NAME" \
  < /var/www/sendra/wallet/migrations/20261126_agent_intent_api.sql

# WA fee columns / hop support
mysql … < /var/www/sendra/wallet/migrations/20261126_agent_intent_wa_fees.sql

# Policy, merchants, per-agent wallets, key reveal
mysql … < /var/www/sendra/wallet/migrations/20261221_agent_policy_dashboard.sql
```

Nginx: `api.usesendra.com` → `/v1` (canonical). Docs/demo on `agents.usesendra.com`.  
Mirrors: `usesendra.com/agent/api/` → same PHP; `agents.usesendra.com/v1` redirects.  
Implementation: `AgentApiController`, `AgentIntentService`, `AgentReadService`, `AgentApiAuth`, `AgentWaFeeRouter`.
