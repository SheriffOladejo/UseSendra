# Sendra Agentic Payments

Hackathon documentation for how Sendra lets **AI agents propose payments** while **humans keep control of keys** — today via WhatsApp + passkeys, tomorrow via TEE agent wallets.

| | |
|---|---|
| API (canonical) | `https://api.usesendra.com/v1` |
| Docs | `https://agents.usesendra.com/docs/` |
| Agents hub | `https://agents.usesendra.com/` |
| x402 demo | `https://agents.usesendra.com/demo/web2-to-web3/` |
| Integration guide | [`../agent-api/README.md`](../agent-api/README.md) |

Mirror for docs/demo: `https://usesendra.com/agents/`. Intent API mirrors redirect to `api.usesendra.com`.

---

## Thesis

Agents need to **spend**. Users need to **stay safe**.

Sendra separates those jobs:

1. The **agent** authenticates with a scoped API key and creates a payment **intent** (send, or pay an x402 quote).
2. The **owner** either:
   - **Passkey mode** — approves on WhatsApp with Face ID / fingerprint (self-custodial Stellar passkey wallet), or
   - **Autonomous demo mode** — lets a server-held demo key sign immediately (stand-in for a future **TEE** agent wallet).

Same Intent API either way. Only the signing trust boundary changes.

```text
┌─────────────┐     intent      ┌──────────────────┐
│  AI agent   │ ──────────────► │  Agent Intent API │
│  (sak_…)    │                 │  /v1/intents/*    │
└─────────────┘                 └─────────┬────────┘
                                          │
                    ┌─────────────────────┼─────────────────────┐
                    ▼                     ▼                     ▼
             mode=passkey          mode=autonomous         (future)
                    │                     │                     │
         WhatsApp CTA +           Demo custodial          TEE enclave
         Stellar passkey          Stellar key on          agent wallet
         (owner signs)            wallet host             (policy + attest)
                    │                     │                     │
                    └──────────► Stellar USDC/USDT settlement ◄─┘
```

---

## Two wallet models (and the path to TEE)

### 1. Passkey wallets (production path for humans)

Sendra users hold **self-custodial** wallets unlocked by a WebAuthn passkey (unified setup across Aptos, Stellar, Arc). For agent payments Tier 0:

- Spends are **Stellar USDC / USDT** from the owner’s **preferred Stellar passkey** address.
- The agent never sees private keys or passkey material.
- Approval is a WhatsApp CTA → `confirm-stellar-passkey.php` → biometric / device confirm → gasless Stellar send via `stellar-service`.

This is the same passkey stack used for human WhatsApp send/sell — agent intents reuse `pending_transactions` and the existing confirm URL builder.

**Owner prerequisites**

- Sendra account (WhatsApp phone on Aptos DB)
- Stellar passkey enrolled (`preferred_stellar_wallet=passkey`)
- Funds on the passkey Stellar address

### 2. Demo custodial agent wallet → future TEE

Hackathon **autonomous** mode signs from a **Sendra-operated demo Stellar wallet** (server-side custody; keys never leave the wallet host or appear in public docs). That is intentional **demo custody**:

| Today (hackathon) | Tomorrow (product) |
|---|---|
| One shared demo Stellar wallet on Sendra’s host | Per-agent OZ C (custodial) with on-chain spend limits; key sealed in a **TEE** |
| Demo signer configured by ops only | Key never leaves the enclave; release only under attested policy |
| `allow_autonomous` flag on the agent API key | Policy engine: spend limits, allowlists, time windows, human revoke |
| Same Intent API `mode=autonomous` | Same API; signing backend swaps to TEE / per-agent C |

**Why ship custodial first:** prove the agent UX (propose → settle → poll) without blocking on enclave provisioning. Clients only send `"mode":"autonomous"`; they never hold keys. The Intent API contract stays stable when TEE replaces the demo signer.

```text
Autonomous signing evolution
────────────────────────────
Tier 0 (now)     AgentIntentService → stellar-service (Sendra demo wallet)

Future           AgentIntentService → per-agent OZ C + TEE signer
                 (agent_id, policy_attestation, intent hash)
                 → on-chain Stellar USDC (spend limits on-chain + API)
```

Passkey mode stays the default for user-owned funds. TEE / agent OZ C mode is for **agent-native wallets** that can pay within policy without interrupting the owner every time.

---

## Intent lifecycle

### Passkey

```text
POST /v1/intents/send|x402  (mode=passkey)
        │
        ▼
Create pending_transactions row + agent_intents (awaiting_approval
  or needs_user_open_chat if outside WhatsApp 23h window)
        │
        ▼
WhatsApp: session CTA (free) or utility template (paid fee) or ask owner to open chat
        │
        ▼
Owner taps Authenticate → passkey confirm page → stellar-service
        │
        ▼
Intent status: completed | failed | cancelled | expired
  (+ forwarding / forwarding_failed when WA fee hop is in flight)
```

### Autonomous demo

```text
POST /v1/intents/send|x402  (mode=autonomous, allow_autonomous=true)
        │
        ▼
Sign immediately with demo custodial Stellar key
        │
        ▼
Intent status: completed | failed
```

### Status values agents should handle

| Status | Meaning |
|---|---|
| `awaiting_approval` | Owner notified; waiting on passkey |
| `needs_user_open_chat` | Outside 23h WA window; ask owner to message Sendra, then `POST …/notify` |
| `processing` | Autonomous send in flight |
| `forwarding` | Passkey hop-1 done; fee router forwarding net amount |
| `forwarding_failed` | Hop-2 failed; poll may retry |
| `completed` | Settled |
| `failed` / `cancelled` / `expired` | Terminal |

---

## x402 (agents and humans)

Sendra’s demo article is a **real paywall**:

- `GET /agents/api/demo/article` → **HTTP 402** with a Stellar USDC quote until paid
- **Humans:** checkout → WhatsApp passkey → poll → unlock
- **Agents:** parse 402 → `POST /v1/intents/x402` → approve (passkey or autonomous) → unlock with `intent_id`

Under the hood Tier 0 records the quote and executes a Stellar USDC payment to `pay_to`. A fuller facilitator round-trip can wrap the same intent later.

---

## Security model (Tier 0)

- Agent API keys: `sak_<prefix>_<secret>`, stored as hash; shown once at create
- Agents are bound to a **user phone**; they can only act on that owner
- Passkey mode: no key material in agent responses; confirm page uses `pending_tx_id`
- Autonomous mode: require `allow_autonomous` + demo env; not for production user funds
- Idempotency keys prevent double-spend intents
- Intent TTL ~10 minutes
- WhatsApp utility-template fees accrue on the owner and are collected via escrow hop on the next passkey spend

---

## What is in scope for the hackathon

**In scope**

- Stellar USDC/USDT sends and x402 pays via Intent API
- Passkey owner approval over WhatsApp
- Autonomous demo wallet
- Balances / addresses reads for the owner
- Live demo article paywall

**Out of scope (later tiers)**

- Aptos / Arc agent spends (owner wallets exist; agent Tier 0 is Stellar-first)
- Production TEE sealing and remote attestation
- Full x402 facilitator / PAYMENT-SIGNATURE verification suite
- Arbitrary smart-contract calls

---

## Related docs

| Doc | Role |
|---|---|
| [`../agent-api/README.md`](../agent-api/README.md) | Developer integration (auth, endpoints, curl, SDK sketch) |
| [`sendra-custodial-to-passkey-migration.md`](sendra-custodial-to-passkey-migration.md) | Human custodial → passkey migration |
| [`sendra_aptos_bot_security_and_architecture.md`](sendra_aptos_bot_security_and_architecture.md) | Broader Sendra security architecture |

Code map: `wallet/src/Controllers/AgentApiController.php`, `wallet/src/Services/Agent/*`, `wallet/agent-api/`, `wallet/agents-api/` (x402 demo).
