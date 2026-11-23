# stellar-service

Custodial Stellar **C-address** API for Sendra (mirrors aptos-service). Architecture and
threat model (operator G vs user C, deposit pool, who can spend what) are in the
repo root `README.md` under **Stellar (native C-wallets)**.

- `POST /accounts/create` `{ phone_number }` → `stellar_address`, `encrypted_stellar_private_key`
- `POST /accounts/balance` `{ stellar_address }`
- `POST /transactions/execute-gasless` sender C + encrypted key + dest + amount (USDC/USDT, 7 decimals)
- `POST /transactions/sweep-to-c` shared G trustline → user C
- Operator `G…` is always the transaction source (user never holds XLM)
- Each C is owned by a **per-user Ed25519** (`simple_account::__check_auth`). The G cannot spend C balances.

Requires `INTERNAL_API_SECRET` (header `X-Internal-Secret`), `ENCRYPTION_KEY` (same as aptos-service), and `STELLAR_OPERATOR_SECRET` (or `.env.operator`).

Default port **3002**. Reuses mainnet simple_account wasm hash so each user only pays instance rent, not wasm upload.
