# Custodial → self-custodial (passkey) wallet migration

Guide for migrating existing Sendra users from **custodial PIN wallets** to **self-custodial passkey wallets** (Aptos, Stellar, Arc).

New users already onboard passkey-first. This guide covers **legacy custodial users** only.

---

## Goals

- Prompt custodial users to migrate on their **next money transaction** (send / sell / similar).
- Create passkey wallets via the existing unified web setup (one Face ID → all three chains).
- Move balances from custodial addresses to the new passkey addresses after PIN confirmation.
- Make self-custodial the preferred wallet **only after** funds have moved.
- Tell users that deposit addresses changed and they should update saved addresses elsewhere.

---

## User journey

```text
Custodial user starts a transaction
        │
        ▼
Chat prompt: migrate to self-custodial
  CTA: [Migrate]
        │
        ▼
Web: unified passkey setup (Face ID / fingerprint)
  → wallets generated for Aptos, Stellar, Arc
  → return to WhatsApp
        │
        ▼
Chat: wallets ready — finish migration
  CTA: [Enter PIN]
        │
        ▼
Web PIN: authorize custodial → passkey fund transfer
        │
        ▼
Chat: migration complete
  • preferred wallet = self-custodial (passkey)
  • note: addresses changed — update apps / exchanges / contacts
  • original transaction can resume (or user restarts it)
```

### Step 1 — Trigger on next transaction

When a user whose preferred wallet is still **custodial** starts a transaction that would move or spend funds:

1. Intercept before the normal confirm / PIN path.
2. Send a short migration prompt (why self-custodial, what happens next).
3. Attach a WhatsApp **CTA URL button** labeled **Migrate**.
4. Do not complete the original transaction until migration is finished (or define an explicit skip/defer policy if product allows).

**Who is in scope**

- `preferred_*_wallet` is `custodial` (default for legacy users).
- User has custodial keys / balances on at least one chain.
- User does not already have a completed migration (see state below).

**Out of scope**

- Users already on passkey preference with credentials on file.
- Brand-new passkey-first accounts (no custodial keys).

### Step 2 — Migrate CTA → web passkey setup

| Item | Value |
|------|--------|
| Button label | `Migrate` |
| Destination | Unified passkey setup (`unified-passkey-setup.php` via signed token) |
| Auth | Existing unified-passkey token (`PinConfirmTokenService` / `MODE_UNIFIED_PASSKEY`) |

On the web page the user:

1. Creates / confirms a passkey (Face ID / fingerprint).
2. Sendra generates **new** passkey wallets for Aptos, Stellar, and Arc.
3. Credentials and addresses are saved on the user row (`*_passkey_*` columns).

**Important — do not flip preference yet**

Today, opt-in and setup save set `preferred_*_wallet = passkey` immediately. For this migration, keep preference **custodial** until the fund transfer succeeds. Otherwise balances stay on old addresses while receive/spend already target the new ones.

After setup succeeds:

1. Return the user to chat (WhatsApp success message).
2. Persist migration state: passkeys created, funds not yet moved.
3. Prompt the next step (Enter PIN).

### Step 3 — Enter PIN CTA → move funds

| Item | Value |
|------|--------|
| Button label | `Enter PIN` (or `Complete migration`) |
| Destination | PIN confirm web (`confirm-pin-v2.php` or dedicated migration token mode) |
| Purpose | Unlock custodial signing so funds can leave the old wallets |

When PIN is verified:

1. For each chain with a custodial balance, transfer to the user’s new passkey address on that chain.
2. Cover gas / fees from a defined policy (user balance vs platform sponsor — decide in implementation).
3. Record per-chain transfer results (txid, amount, status).
4. On full success (or defined partial-success policy), mark migration complete.

If a chain has zero balance, treat it as already migrated for that chain.

### Step 4 — Completion messaging

After funds have moved:

1. Set `preferred_aptos_wallet`, `preferred_stellar_wallet`, and `preferred_arc_wallet` to `passkey`.
2. Message the user with:
   - Confirmation that migration finished.
   - The **new** Aptos / Arc / Stellar addresses.
   - Explicit note: **wallet addresses have changed** — update them anywhere they were saved (exchanges, other apps, contacts, invoicing).
   - That future sends / cash-outs use Face ID / fingerprint instead of PIN.
3. Resume or invite them to retry the original transaction.

---

## Suggested chat copy

### Migration prompt (with Migrate CTA)

> *Upgrade to a self-custodial wallet*
>
> Sendra no longer holds your private key. You’ll use Face ID / fingerprint instead of PIN.
>
> Tap **Migrate** to set up your new wallets. We’ll move your funds after you confirm with your PIN.

### After passkey setup (with Enter PIN CTA)

> *Passkey wallets are ready*
>
> Next: enter your PIN so we can move your balance to the new wallets.
>
> Tap **Enter PIN** to finish migration.

### After fund transfer

> *Migration complete*
>
> Your preferred wallet is now self-custodial.
>
> *New addresses*
> Aptos: `…`
> Arc: `…`
> Stellar: `…`
>
> ⚠️ These addresses are different from your old ones. Update them anywhere you saved the previous addresses.
>
> You can continue with your transaction whenever you’re ready.

---

## Migration state (recommended)

Track progress so prompts are idempotent and resumable.

| State | Meaning |
|-------|---------|
| `not_started` | Custodial user; show Migrate on next tx |
| `passkeys_created` | Passkey wallets on file; preference still custodial; show Enter PIN |
| `funds_moving` | PIN accepted; transfers in flight |
| `complete` | Prefs = passkey; funds moved (or zero-balance skip) |
| `failed` | Needs retry messaging + ops visibility |

Options: dedicated columns / JSON on `users`, or a `wallet_migrations` table keyed by phone. Prefer something cron-safe if multi-chain transfers can be async.

---

## Behaviour rules

1. **Preference last** — flip `preferred_*_wallet` to `passkey` only after successful fund move (or zero-balance completion).
2. **Custodial keys retained** — do not delete custodial encrypted keys in v1; keep them for recovery / residual dust.
3. **All three chains** — same as unified setup: one passkey creates Aptos + Stellar + Arc.
4. **PIN stays custodial-only for this step** — migration transfer signs with custodial keys; post-migration spend uses passkey authenticate.
5. **Idempotent CTAs** — if the user abandons mid-flow, the next transaction (or a follow-up message) resumes from the current state.
6. **Address warning is mandatory** — always mention that deposit addresses changed.

---

## How this differs from today’s opt-in

| Today (`opt in passkey`) | Target migration |
|--------------------------|------------------|
| Manual chat command | Triggered on next transaction |
| CTA: “Set up passkeys” | CTA: “Migrate” |
| Prefs flip to passkey at opt-in / setup save | Prefs flip only after fund transfer |
| No automatic balance sweep | PIN-gated custodial → passkey transfer |
| Soft note that custodial wallets “stay unchanged” | Explicit “addresses changed” + fund move |
| New users already passkey-first | Legacy custodial users only |

Reuse where possible:

- `UnifiedPasskeyUrls` / `unified-passkey-setup.php`
- `PinPromptService` / `confirm-pin-v2.php`
- `WhatsAppService::sendCTAUrlButton`
- Chain address helpers (`AptosAddress`, `ArcAddress`, `StellarAddress`)

---

## Implementation checklist

### Product / UX

- [x] Final copy for Migrate prompt, Enter PIN prompt, and completion + address warning
- [x] Block original tx until migration completes (no “remind me later” in v1)
- [x] Partial failure: all-or-nothing preference flip; failed chains keep status `failed` and retry on next tx

### Trigger

- [x] Detect custodial users at send / sell / swap / voucher before PIN / execute
- [x] Skip if migration `completed`/`skipped` or user already prefers passkey with credentials
- [x] If passkeys already on file, skip setup and go straight to Enter PIN CTA

### Passkey setup

- [x] Migrate CTA → unified setup URL (label **Migrate**, mode `unified_passkey_migrate`)
- [x] On setup save for migration mode: **do not** set `preferred_*_wallet = passkey` yet
- [x] Persist `passkeys_created` / `sweep_pending` + WhatsApp follow-up with Enter PIN CTA
- [x] **Custodial encrypted keys are never deleted**

### Fund transfer

- [x] Pending `wallet_migration_sweep` + `MODE_CONFIRM` PIN
- [x] Per-chain sweep custodial → passkey (Aptos USDC/USDT, Stellar USDC/USDT, Arc USDC minus gas reserve)
- [x] Persist results in pending meta; retry via next-tx intercept when `failed`
- [x] On success: set all `preferred_*_wallet` to `passkey`, status `completed`

### Messaging & docs

- [x] Completion message lists new addresses + address-change warning
- [ ] Help / FAQ blurb for “why did my address change?”
- [ ] Ops runbook for stuck `sweep_pending` / `failed` states

### Tests

- [ ] Custodial user with balances on all three chains
- [ ] Zero-balance custodial user (setup only → complete)
- [ ] User abandons after setup, returns on next tx → Enter PIN
- [ ] PIN wrong / expired token → CTA resent, no partial preference flip
- [ ] User who already completed migration never sees Migrate again

---

## Related code (live tree is `wallet/`)

| Path | Role |
|------|------|
| `migrations/20261118_users_passkey_migration.sql` | `passkey_migration_*` columns |
| `aptos-v2/src/Support/CustodialMigration.php` | Eligibility, Migrate / Enter PIN prompts, status helpers |
| `aptos-v2/src/Support/UnifiedPasskeyMigrateUrls.php` | Migrate setup URL (`unified_passkey_migrate`) |
| `aptos-v2/src/Services/Migration/WalletMigrationExecutionService.php` | PIN-gated custodial → passkey sweeps |
| `unified-passkey-setup.php` | Opt-in vs migrate save paths |
| `aptos-v2/src/Support/PasskeyPreference.php` | Manual opt-in/out (unchanged) |
| `aptos-v2/src/Steps/Commands/OptInPasskeyStep.php` | Manual `opt in passkey` (unchanged) |
| `src/Services/PinConfirmTokenService.php` | `MODE_UNIFIED_PASSKEY_MIGRATE` |
| `confirm-pin-v2.php` | PIN web UI for sweep |
| `aptos-v2/src/Steps/Send/ExecutionService.php` | Migration gate before PIN queue |
| `aptos-v2/src/Steps/Sell/ExecutionService.php` | Migration gate on sell PIN queues |
| `aptos-v2/src/Steps/Swap/ExecutionService.php` | Migration gate |
| `aptos-v2/src/Support/VoucherCreationService.php` | Migration gate |

Production serves **`/var/www/sendra/wallet`** (see `/var/www/sendra/AGENTS.md`). Former `app/` is archived under `archive/app-*`.
