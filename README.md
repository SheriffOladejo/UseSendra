# Sendra

**Cross-border payments simplified for Africans.**

Sendra is a WhatsApp money product. People buy, sell, send, and cash out digital dollars in chat. On Stellar, Sendra also gives AI agents a wallet they can spend from, with rules the owner sets.

An agent can unlock a paid Stellar x402 page, or order food and settle a naira checkout from the owner’s Stellar USDC. The owner approves with Face ID on WhatsApp, or funds a limited agent wallet and lets it pay approved merchants inside a daily budget.

| | |
|---|---|
| Product | https://usesendra.com |
| Agents hub | https://agents.usesendra.com |
| Docs | https://agents.usesendra.com/docs/ |
| API | https://api.usesendra.com/v1 |
| MCP | https://agents.usesendra.com/mcp |
| Source | https://github.com/SheriffOladejo/UseSendra |

## Who it is for

- People in Africa who already move money in WhatsApp and want dollars, local cash-out, and chat-native payments.
- Owners who want an assistant to pay, while they keep the keys, the limits, and the merchant list.
- Developers connecting Cursor, Claude, or another MCP client to a Stellar USDC wallet.

## What it does

### Chat payments

- WhatsApp onboarding, buy, sell, send, receive, and naira cash-out
- Stellar USDC/USDT wallets, including Soroban `C` accounts and passkey smart wallets
- Gasless Stellar settlement, so the user never holds XLM
- Passkey approval with Face ID

### Agent wallets

- Scoped `sak_…` API keys, shown once after the owner’s Face ID
- Fail-closed policy: pause/revoke, per-transaction cap, UTC daily cap, approved merchants
- **Passkey mode:** the agent proposes, the owner signs from their Stellar passkey wallet
- **Autonomous mode:** a funded per-agent Stellar `C` wallet pays approved merchants inside the daily budget
- Owner dashboard from WhatsApp: type `agents`
- MCP tools for balances, send, naira payout, x402 quote/pay, and intent status

### x402 and naira checkout

- Sendra fetches a live HTTP 402, checks TLS and the merchant host, signs a Soroban USDC transfer auth entry, and retries with `PAYMENT-SIGNATURE`
- Owners can paste an https x402 URL in WhatsApp
- Agents can propose a Nigerian bank payout with `POST /v1/intents/naira` or MCP `sendra_send_naira`
- Naira payouts always wait for owner Face ID
- Stellar USDC/USDT amounts keep 7 decimal places

## How it works

```text
Owner WhatsApp "agents"
        |
        v
Owner dashboard -- limits / merchants / fund / pause / revoke
        |
        |  Face ID reveal sak_ key once
        v
Cursor / Claude  -- MCP https://agents.usesendra.com/mcp
        |
        v
Agent Intent API -- policy engine
        |
        +-- passkey      -> owner Stellar passkey C, Face ID
        +-- autonomous   -> per-agent Stellar C, daily budget
        +-- naira        -> Stellar USDC debit, NGN bank payout, Face ID
```

Humans hold Sendra passkeys. Agent settlement is Stellar USDC/USDT.

## How to run

The live deployment is the demo. Judges can verify Sendra without standing up WhatsApp, MySQL, or the signing services.

### One command

```bash
curl -i https://agents.usesendra.com/api/demo/article
```

Expect **HTTP 402** until the resource is paid.

### Live walkthrough

1. Open https://agents.usesendra.com/docs/
2. Open the x402 demo: https://agents.usesendra.com/demo/web2-to-web3/
3. Confirm the paywall with the curl command above
4. Open a proof transaction on Stellar Expert from the list below

Owner path, with a Sendra WhatsApp account and a funded Stellar passkey wallet:

1. Type `agents` on WhatsApp and open the dashboard
2. Create an agent and Face ID-reveal the key
3. Set limits and approve a merchant domain such as `stellar.org` or `chowdeck.com`
4. Connect MCP at `https://agents.usesendra.com/mcp` with `Authorization: Bearer sak_…`
5. Ask the agent to pay an approved x402 URL, or to propose a naira payout

### Agent API smoke test

```bash
export AGENT_API_KEY='sak_…'

curl -sS https://api.usesendra.com/v1/me \
  -H "Authorization: Bearer $AGENT_API_KEY"

curl -sS "https://api.usesendra.com/v1/x402?url=https://stellar.org/x402-demo/api/protected/mainnet" \
  -H "Authorization: Bearer $AGENT_API_KEY"
```

Pay the public Stellar demo:

```bash
curl -sS -X POST https://api.usesendra.com/v1/intents/x402 \
  -H "Authorization: Bearer $AGENT_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "url": "https://stellar.org/x402-demo/api/protected/mainnet",
    "mode": "passkey",
    "purpose": "Unlock stellar.org x402 demo"
  }'
```

Passkey mode waits for the owner. Poll `GET /v1/intents/{id}` until `completed`.

### Local MCP helper

This talks to the live Agent API. It does not start the full Sendra stack.

```bash
git clone https://github.com/SheriffOladejo/UseSendra.git
cd UseSendra/agent-mcp
SENDRA_AGENT_API_KEY=sak_… npm run stdio
```

Remote MCP for Cursor, Claude Desktop, or another client:

```text
URL: https://agents.usesendra.com/mcp
Header: Authorization: Bearer sak_…
```

### Local services

A full local run needs PHP 8.2, Composer, Node 22, MySQL, WhatsApp Cloud API credentials, and the Stellar signer. Create `.env` files from the names below and fill secrets locally. Never commit `.env`.

```bash
git clone https://github.com/SheriffOladejo/UseSendra.git
cd UseSendra
composer install

cd stellar-service
npm install
# create stellar-service/.env with the names listed below
npm start
```

`stellar-service` listens on port `3002`. Health check:

```bash
curl -sS http://127.0.0.1:3002/health
```

HTTP MCP helper, after an agent key exists:

```bash
cd agent-mcp
AGENT_MCP_PORT=3004 npm start
```

## Environment variables

Names only. No secrets belong in git.

**App / API**

- `APTOS_DB_HOST`, `APTOS_DB_NAME`, `APTOS_DB_USER`, `APTOS_DB_PASS`
- `INTERNAL_API_SECRET`
- `SENDRA_AGENTS_ADMIN_SECRET`
- `X402_UNLOCK_SECRET`
- `STELLAR_SERVICE_URL` (default `http://127.0.0.1:3002`)
- `APTOS_V2_PUBLIC_BASE_URL`
- `WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_VERIFY_TOKEN`, `META_APP_SECRET`
- `WHATSAPP_APTOS_PHONE_NUMBER_ID`

**stellar-service**

- `INTERNAL_API_SECRET`
- `ENCRYPTION_KEY`
- `STELLAR_OPERATOR_SECRET`
- `STELLAR_NETWORK` (`PUBLIC` or `TESTNET`)
- `PORT` (default `3002`)
- `STELLAR_RPC_URL`, `STELLAR_HORIZON_URL`
- `STELLAR_USDC_SAC`, `STELLAR_USDT_SAC`

**MCP**

- `SENDRA_AGENT_API_KEY`
- `SENDRA_AGENT_API_BASE` (default `https://api.usesendra.com/v1`)
- `AGENT_MCP_PORT` (default `3004`)

## On-chain proof

Stellar mainnet. USDC SAC: `CCW67TSZV3SSS2HXMBQ5JFGCKJNXKZM7UQUWUZPUTHXSTZLEO7SJMI75`

| What happened | Transaction |
|---|---|
| Autonomous agent wallet unlocked the stellar.org x402 demo | [11720ae184f6e933ab03cee166d4dc8156db50d94ca3a694bf86a3d09c46358b](https://stellar.expert/explorer/public/tx/11720ae184f6e933ab03cee166d4dc8156db50d94ca3a694bf86a3d09c46358b) |
| Owner passkey unlocked the stellar.org x402 demo | [087151d414f90a37f3fac85dc7b027ef9c4cc2541fb099f1c697ae93ee0a2526](https://stellar.expert/explorer/public/tx/087151d414f90a37f3fac85dc7b027ef9c4cc2541fb099f1c697ae93ee0a2526) |
| Owner passkey paid a Lumi x402 API, 0.008 USDC | [41e289aa6da1e44c052134d7e7082b08a8411842871eb75ae74d352abc382888](https://stellar.expert/explorer/public/tx/41e289aa6da1e44c052134d7e7082b08a8411842871eb75ae74d352abc382888) |
| WhatsApp paste-to-pay unlocked the stellar.org x402 demo | [585f7ebc646c424589f0f72dc1b23cfa5ec4bd9a5a4801e84caf5ff7ebf9caa5](https://stellar.expert/explorer/public/tx/585f7ebc646c424589f0f72dc1b23cfa5ec4bd9a5a4801e84caf5ff7ebf9caa5) |
| Agent naira checkout funded from Stellar USDC | [06008a9343f3ee87051af8ee859ad9a9272e7a5f1d7ccafafcbf51b7e5a8d4a5](https://stellar.expert/explorer/public/tx/06008a9343f3ee87051af8ee859ad9a9272e7a5f1d7ccafafcbf51b7e5a8d4a5) |

Accounts:

- Agent autonomous wallet: `CAAS4OBMLSVZYINQCDRLCSHI76CQTT6CYALJDWMYI2KC3APQGIX3KTDW`
- Owner passkey wallet used in the Lumi payment: `CCOEGPMGIO77TWTXNBAW47UGHQYLCMBWKJELZFIPN6H7NDCE3GVOLKDC`
- stellar.org x402 merchant: `GCGUB2W3C53ACYA5GQD5JDLVGRUNYXHWXU3K4OCEWM6B6OGEDGFY5SAR`

## Repository map

| Path | Role |
|---|---|
| `webhook.php` | WhatsApp entry |
| `agent-api/` | Agent Intent API |
| `agent-dashboard.php` | Owner agents dashboard |
| `agent-mcp/` | MCP connector |
| `agents-api/` | x402 demo article paywall |
| `confirm-stellar-passkey.php` | Face ID confirm for Stellar sends, x402, and naira payouts |
| `stellar-service/` | Stellar `C` account signer, gasless submit, x402 auth |
| `docs/sendra-agentic-payments.md` | Agent policy, dashboard, MCP, passkey vs autonomous |
| `agent-api/README.md` | Developer integration guide |

## Current limits

- Autonomous mode uses Sendra-hosted custody today, with the same API intended for TEE later.
- Naira payouts require owner passkey approval.
- Sendra pays x402 resources. It is an x402 client.
- Agent spend in this build is Stellar.
- Keep demo values small.

## License

See the repository for license terms. Do not commit secrets, seed phrases, or operator keys.
