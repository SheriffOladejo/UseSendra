# stellar-service

Custodial Stellar **C-address** API for Sendra (mirrors aptos-service). Architecture and
threat model (operator G vs user C, deposit pool, who can spend what) are in the
repo root `README.md` under **Stellar (native C-wallets)**.

- `POST /accounts/create` `{ phone_number }` → `stellar_address`, `encrypted_stellar_private_key`
- `POST /accounts/balance` `{ stellar_address }`
- `POST /transactions/execute-gasless` sender C + encrypted key + dest + amount (USDC/USDT, 7 decimals)
- `POST /transactions/sweep-to-c` shared G trustline → user C
- `POST /transactions/submit-func-auth` `{ func, auth }` — operator G fee-sponsors a **pre-signed** Soroban call (OpenZeppelin passkey / smart-account-kit). Does not decrypt user keys. Deploy WASM must be in `STELLAR_PASSKEY_ACCOUNT_WASM_HASHES` (default: stellar-accounts v0.8.0).
- Operator `G…` is always the transaction source (user never holds XLM)
- Custodial C: per-user Ed25519 (`simple_account`). Passkey C: WebAuthn via OZ Smart Account. The G cannot spend either C’s balances without the user’s auth.

Requires `INTERNAL_API_SECRET` (header `X-Internal-Secret`), `ENCRYPTION_KEY` (same as aptos-service), and `STELLAR_OPERATOR_SECRET` (or `.env.operator`).

Default port **3002**. Reuses mainnet simple_account wasm hash so each user only pays instance rent, not wasm upload.

**Networks:** this process follows `STELLAR_NETWORK` (`PUBLIC` | `TESTNET`). The browser spike on testnet still uses `sendra-stellar-passkey-spike-relayer` (Friendbot fee-payer). Product confirm pages call this service on the live network.
