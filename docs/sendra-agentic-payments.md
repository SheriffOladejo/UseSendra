# Sendra Agentic Payments

Hackathon documentation for how Sendra lets **AI agents propose and settle payments** while **owners keep control** — WhatsApp identity, passkeys, spend policy, and an owner dashboard.

| | |
|---|---|
| API (canonical) | `https://api.usesendra.com/v1` |
| MCP | `https://agents.usesendra.com/mcp` |
| Docs | `https://agents.usesendra.com/docs/` |
| Agents hub | `https://agents.usesendra.com/` |
| Owner dashboard | type `agents` on WhatsApp → signed link |
| x402 demo | `https://agents.usesendra.com/demo/web2-to-web3/` |
| Integration guide | [`../agent-api/README.md`](../agent-api/README.md) |

Mirror for docs/demo: `https://usesendra.com/agents/`. Intent API mirrors redirect to `api.usesendra.com`.

---

## Thesis

Agents need to **spend**. Users need to **stay safe**.

Sendra separates those jobs:

1. The **owner** types `agents` on WhatsApp, opens the dashboard, creates an agent (for example Claude), and Face ID-reveals a scoped `sak_…` key once.
2. The **agent** authenticates with that key (HTTP or MCP) and creates a payment **intent**.
3. Policy runs on every spend: pause, per-tx cap, UTC daily cap, approved merchants.
4. Settlement is either:
   - **Passkey mode** — owner approves on WhatsApp with Face ID from the owner’s Stellar passkey wallet, or
   - **Autonomous mode** — the per-agent custodial wallet pays immediately, with no per-payment confirm, still inside policy.

Same Intent API either way. Only the signing trust boundary changes.

Humans already hold **Arc** Circle Modular wallets + Arc USDC in production WhatsApp flows. Agent settlement is **Stellar USDC/USDT** today.

```text
Owner WhatsApp "agents"
        │
        ▼
Owner dashboard ── limits / merchants / fund / pause / revoke
        │
        │  Face ID reveal sak_ key once
        ▼
Claude / other LLM  ── MCP https://agents.usesendra.com/mcp
        │
        ▼
Agent Intent API  ── policy engine
        │
        ├── mode=passkey     → owner passkey C, Face ID each time
        └── mode=autonomous  → per-agent custodial C (owner-funded)
```

---

## Two spend modes

### 1. Passkey (owner funds, confirm each payment)

- Spends **Stellar USDC / USDT** from the owner’s preferred Stellar passkey address.
- The agent never sees private keys or passkey material.
- Approval is WhatsApp CTA → `confirm-stellar-passkey.php` → biometric → gasless send.

**Owner prerequisites:** Sendra WhatsApp account, unified passkey, `preferred_stellar_wallet=passkey`, funds on the passkey address.

### 2. Autonomous (owner-funded agent wallet, no per-payment confirm)

- Owner enables autonomous on the dashboard (Face ID). Sendra provisions a **per-agent custodial C** wallet.
- Owner funds that wallet from the passkey wallet (Face ID on the top-up only).
- Agent `mode=autonomous` signs with that agent wallet via `executeGasless`.
- This is still Sendra-hosted custody, standing in for a future **TEE**. Clients only send `"mode":"autonomous"`.

Default for owner-created agents: passkey on, autonomous off, allowlist on, `max_per_tx_usd=5`, `daily_limit_usd=25`. Cap 5 active agents per phone.

---

## Policy engine

Every `send`, `naira`, and `x402` intent is checked before settlement. Naira payouts always use passkey approval. Any kobo is rounded up to the next whole naira, so `15115.43` becomes `15116`.

| Check | Failure code |
|---|---|
| Agent paused / revoked | `agent_paused` / `agent_revoked` |
| Amount > `max_per_tx_usd` | `limit_exceeded` |
| UTC day spend + amount > `daily_limit_usd` | `limit_exceeded` |
| Allowlist on and recipient not approved | `merchant_not_allowed` |

Approved merchants may be a Stellar wallet, a Sendra phone (stored as that user’s wallet), or an https domain such as `stellar.org`. Direct `send` still requires an approved wallet. For x402, Sendra fetches the live https URL on every payment, verifies TLS for that host, and allows the payment when `payTo` is an approved wallet **or** the live host equals an approved domain or is a subdomain of it. A site that mints a new `payTo` each checkout can be approved by domain. The agent cannot approve a payment by claiming a domain; the host comes from the URL Sendra actually fetched.
| Autonomous wallet underfunded | `insufficient_agent_balance` |

Daily spend counts in-flight and completed intents for that UTC day.

Owners manage policy on the dashboard. Admin can also `PATCH /v1/agents/{id}/policy` and `PUT/DELETE …/merchants`.

---

## Owner dashboard

WhatsApp is the identity channel. Management is on the web.

- Type `agents` → signed link (`agent-dashboard.php`, ~30 min) → HttpOnly session ~2 hours.
- See each agent’s status, limits, spent today, remaining budget, agent wallet balance, owner passkey balance, merchants paid, payment history.
- No Face ID: create agent, set limits, add/remove merchants, pause/resume, autonomous off, revoke, cancel a pending passkey intent.
- Face ID: reveal/rotate key, fund agent wallet, enable autonomous, approve passkey payments.
- Rotate key replaces the API key on the same agent. Revoke disables that agent.

Chat kill switches: `revoke agent Claude`, `agent pause Claude`. `create agent Claude` is a shortcut that still reveals the key behind Face ID.

Paste an https x402 URL in WhatsApp to start a payment. Manual pastes always use passkey mode, even if that agent has autonomous on. After Face ID, the confirm page shows the unlocked resource.

---

## MCP (Claude and other LLMs)

Remote Streamable HTTP MCP: `https://agents.usesendra.com/mcp`  
Auth: `Authorization: Bearer sak_…`

Tools: `sendra_whoami`, `sendra_balances`, `sendra_addresses`, `sendra_list_merchants`, `sendra_send`, `sendra_send_naira`, `sendra_quote_x402`, `sendra_pay_x402`, `sendra_get_intent`, `sendra_wait_intent`, `sendra_cancel_intent`, `sendra_notify_owner`.

Stdio helper for Claude Desktop / Code / Cursor: `SENDRA_AGENT_API_KEY=sak_… node wallet/agent-mcp/src/stdio.js`

Claude.ai marketplace OAuth is out of this sprint. Use Desktop/Code or any MCP client that can send a Bearer header.

---

## Intent lifecycle

### Passkey

```text
POST /v1/intents/send|x402  (mode=passkey)
        → policy
        → pending_transactions + agent_intents
        → WhatsApp Authenticate
        → owner passkey confirm
        → completed | failed | cancelled | expired
```

### Autonomous

```text
POST /v1/intents/send|x402  (mode=autonomous)
        → policy + agent wallet balance
        → executeGasless from per-agent C
        → completed | failed
```

---

## x402

- Sendra demo: `GET /agents/api/demo/article` → **HTTP 402** until paid, then unlock with `intent_id`
- Public Stellar x402 v2: pass the https `url` to `POST /v1/intents/x402`. Sendra fetches `PAYMENT-REQUIRED`, signs a Soroban USDC `transfer` auth entry, and retries with `PAYMENT-SIGNATURE`
- stellar.org mainnet demo pays a constant merchant `GCGUB2W3C53ACYA5GQD5JDLVGRUNYXHWXU3K4OCEWM6B6OGEDGFY5SAR`. Approve that wallet, or approve the domain `stellar.org`
- Sites that rotate `payTo` on every quote: approve the domain. Sendra re-fetches the https URL and checks the live host before creating the intent and again before settlement
- Amounts are Stellar USDC decimals (up to 7 places), so quotes like `0.001` stay exact
- Passkey x402: after Face ID, `confirm-stellar-passkey.php` reloads and shows the captured paid response (pretty JSON or sandboxed HTML) plus the Stellar tx link. Revisiting the merchant URL without a new payment still returns 402
- WhatsApp: paste the https x402 URL. Sendra quotes it, asks for passkey approval, then opens the unlocked content on the confirm page

---

## Security model

- Agent keys: `sak_<prefix>_<secret>`, stored as hash; shown once after owner Face ID
- Keys bound to one owner phone
- Dashboard session comes from a WhatsApp-issued signed link
- Policy fail-closed
- Idempotency keys; intent TTL ~10 minutes
- Post-quantum Stellar wallet crypto is a later sprint

---

## Hackathon demo script

1. Owner types `agents` on WhatsApp and opens the dashboard.
2. Create agent `Claude`. Face ID reveal. Copy the key.
3. Add MCP in Claude Desktop/Code: URL `https://agents.usesendra.com/mcp`, Bearer key.
4. On the dashboard: set limits, add an approved merchant. For the stellar.org demo, add `stellar.org` or `GCGUB2W3C53ACYA5GQD5JDLVGRUNYXHWXU3K4OCEWM6B6OGEDGFY5SAR`.
5. Ask Claude to pay that merchant in passkey mode, or to open `https://stellar.org/x402-demo/api/protected/mainnet`. Owner Face ID on WhatsApp. The confirm page then shows the unlocked resource and the Stellar transaction.
6. Enable autonomous (Face ID), fund the agent wallet, ask Claude to pay again — no per-payment confirm.
7. Dashboard shows spend and merchant paid.
8. Over-limit or unknown merchant is rejected.
9. Revoke the agent.

---

## Out of scope (later)

- Post-quantum Stellar wallets
- OZ `add_signer` / spending-limit policy on the owner passkey C
- Production TEE sealing and remote attestation
- Arc / Aptos agent spends
- Claude.ai OAuth connector listing
- Full x402 facilitator suite (Sendra is a client, not a facilitator)
- Arbitrary smart-contract calls

---

## Related docs

| Doc | Role |
|---|---|
| [`../agent-api/README.md`](../agent-api/README.md) | Developer integration |
| [`sendra-custodial-to-passkey-migration.md`](sendra-custodial-to-passkey-migration.md) | Human custodial → passkey migration |
| [`sendra_aptos_bot_security_and_architecture.md`](sendra_aptos_bot_security_and_architecture.md) | Broader Sendra security architecture |

Code map: `wallet/src/Controllers/AgentApiController.php`, `wallet/src/Services/Agent/*`, `wallet/agent-dashboard.php`, `wallet/agent-mcp/`, `wallet/agent-api/`, `wallet/agents-api/`.
