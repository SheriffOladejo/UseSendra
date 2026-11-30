# Stellar passkey spike (OpenZeppelin Smart Account)

**Decision:** Use OpenZeppelin Smart Account via official `smart-account-kit` (not Passkey Kit, not custom WASM). SEP-45 is only for anchor auth later — not the wallet itself.

## What we deploy

Per user: one **OZ Smart Account** contract instance (`C…`) with a single WebAuthn/passkey signer. Shared testnet WebAuthn verifier: `CC7EKIHQP3TN4CARQDND6CEOY2UXLWWC2X5GHTD5NLAT7BG5GPZIOM3F`. Account WASM hash (v0.8.0): `c514d35ea67eaea9bfc1fb3327854c0c06111bc1ddebd4fe217c504c1004b9e1`.

## Security notes

- Passkey private key never leaves the device; on-chain `__check_auth` verifies secp256r1 via the WebAuthn verifier.
- OZ Stellar Contracts library has been audited; kit + deployed WASM revision can lag the audit tag — pin hashes, keep balances small on spike.
- Relayer / operator `G…` pays fees only; cannot spend wallet funds without passkey auth.
- Device loss without a recovery signer = stuck funds (add recovery later).

## How to run the spike

1. Open **https://usesendra.com/stellar-passkey-spike/** on a phone with biometrics (HTTPS required).
2. Tap **Create passkey wallet** → Face ID / fingerprint → note the `C…` address.
3. Tap **Friendbot fund** (testnet XLM).
4. Paste a recipient `G…`/`C…`, amount `1`, tap **Transfer with Face ID**.

Rebuild client after edits:

```bash
cd /var/www/sendra/wallet/stellar-passkey-spike && npm run build
```

## After spike succeeds → Sendra product wiring

1. Schema: `stellar_passkey_address` + credential cols + `preferred_stellar_wallet` (keep custodial).
2. Relayer: replace SDF demo proxy with Sendra-owned channel (OZ Relayer or extend `stellar-service` to submit `{func,auth}`).
3. Setup / confirm pages (mirror Arc passkey).
4. Send + Centiiv sell branches for preferred=passkey.
5. Keep G+memo receive for v1; optional later indexer for direct SAC → passkey `C`.

## Results (fill in while testing)

- Created `C…`:
- Fund tx:
- Transfer tx:
- Notes:

## Production relayer (step 2)

`stellar-service` now exposes `POST /transactions/submit-func-auth` (operator G fee payer, `X-Internal-Secret`).
This spike page still uses the local testnet Friendbot fee-payer on `:3015` because `stellar-service` runs on **mainnet**.
Product setup/confirm PHP will call stellar-service on the live network.
