# Aptos passkey spike (AIP-66 native WebAuthn)

**Decision:** Use Aptos native passkey accounts (secp256r1 / WebAuthn `AccountAuthenticator`), not a smart-contract wallet. Reference: [aptos-labs/passkey-react-example](https://github.com/aptos-labs/passkey-react-example).

## What we create

Per user: one WebAuthn credential → Aptos address derived from the P-256 public key (auth key). No on-chain deploy. First faucet / inbound funds creates the on-chain account.

## Spike gas model

Sender pays APT gas from the **testnet faucet**. Product later needs a fee-payer / SmoothSend path so users never hold APT.

## How to run

1. Open **https://usesendra.com/aptos-passkey-spike/** on a phone with biometrics (HTTPS required).
2. Tap **Create passkey wallet** → Face ID → note the `0x…` address (passkey labeled **Sendra Aptos**).
3. Tap **Faucet fund** (testnet APT).
4. Paste a recipient `0x…`, amount `0.01`, tap **Transfer with Face ID**.

Rebuild after edits:

```bash
cd /var/www/sendra/wallet/aptos-passkey-spike && npm run build
```

## After spike succeeds → Sendra product wiring

1. Schema: `aptos_passkey_*` + `preferred_aptos_wallet` (keep custodial).
2. Fee sponsorship for passkey-signed txs (SmoothSend or Aptos fee payer).
3. Setup / confirm pages (mirror Arc/Stellar).
4. Send + sell branches for preferred=passkey.

## Results (fill in while testing)

- Created `0x…`: `0xbd15b2a2ec144b25b5c9dd76fca46291d47621309830d890006e8b4edb28e6b2`
- Faucet: yes (user funded test APT)
- Transfer tx: `0x7cc021932f8f72a17dcf1d3ad0f00a6f705a54de58c91abac6e02c3494c607c5`
  - https://explorer.aptoslabs.com/txn/0x7cc021932f8f72a17dcf1d3ad0f00a6f705a54de58c91abac6e02c3494c607c5?network=testnet
- Recipient: `0xeb8ee9a993421851334869b6dca66521b9e341f39c7dfbe37ea251f6e9cadc45`
- Notes: Face ID create + Face ID transfer confirmed on testnet (sender-paid gas). Spike succeeded.

## Step 2 (product) — SmoothSend passkey submit

- `POST /transactions/submit-passkey` on aptos-service (internal secret)
- Public proxy: `/aptos-passkey-relayer.php?token=…` (aptos_passkey / aptos_passkey_confirm)
- Browser builds `withFeePayer: true`, Face ID signs, POSTs BCS hex
