# Sendra Aptos Bot — v2 (Step Router Migration)

This folder is the Aptos WhatsApp bot: a step-router / state-machine that replaced
the old `MessageController.php` monolith.

The live Aptos WhatsApp number always uses `Kernel`. Set
`APTOS_V2_TEST_ON_LOGISTICS=1` to drive the same Kernel from the Logistics
number (Logistics bot offline while testing). PIN entry is **web-only**.

> **Status:** Commands, onboarding, send, swap, sell (1Click + Centiiv), buy,
> deposit/withdraw, bank OCR, voucher claim, and web PIN confirm run in v2.

---

## Why this exists (the two problems we fixed)

The Logistics bot (`src/Steps/**`, `src/Utils/StepRouter.php`) already uses a
step router, and it's much nicer than the Aptos monolith. But it has two design
weaknesses we deliberately fixed here:

1. **Rigid constructor.** Logistics' `BaseStep` forces every step to accept the
   same 6 dependencies, and `StepRouter::getStepHandler()` always `new`s them
   with that exact list. That doesn't scale to the many services the Aptos bot
   needs (Panora, ramp, wallet, PIN, OCR, receipts…).
   **Fix:** steps take **no constructor args**. They pull only what they need
   from a `ServiceContainer` via the `StepContext`.

2. **Leaky return contract.** Logistics' `handle()` returns a `string`, but most
   steps actually send buttons/lists/images directly and `return ''`. The return
   value is fiction.
   **Fix:** `handle()` returns a **`StepResult`** describing the *state
   transition only* (stay / transition / complete / hand-off). Side-effects
   (sending messages) stay inside the step; the Kernel applies the transition.

---

## Architecture

```
aptos-v2/
├── README.md                  ← you are here
├── config/
│   ├── steps.php              ← "flow:step" => StepClass map (router table)
│   └── intents.php            ← flow-entry command matchers (the command layer)
└── src/
    ├── Core/
    │   ├── StepInterface.php       handle(StepContext): StepResult
    │   ├── AbstractStep.php        optional base: reply()/buttons()/list() helpers
    │   ├── StepContext.php         immutable input: from, message, user, state, services
    │   ├── StepResult.php          explicit output: stay/transition/complete/handOff
    │   ├── StepOutcome.php         enum of the above
    │   ├── StepRouter.php          {flow, step} -> step instance
    │   └── ServiceContainer.php    lazy PSR-11-ish container
    ├── Routing/
    │   ├── IntentRouter.php        matches "start a new flow" commands
    │   └── IntentMatch.php         {flow, step} to start
    ├── Persistence/
    │   ├── UserRepository.php      reads users from the Aptos DB
    │   ├── ChatStateRepository.php reads/writes users.chat_context (flow state)
    │   ├── PendingTransactionRepository.php  swap/send/sell pending rows
    │   └── OnrampPendingRepository.php       buy (on-ramp) pending rows
    ├── Services/
    │   ├── NairaSizing*.php         send-naira one-click sizing
    │   ├── Sell/                    post-PIN off-ramp execution
    │   └── Buy/                     quote enqueue + Centiiv order creation
    ├── Steps/
    │   ├── Commands/                balance, menu, receive, history, cancel
    │   ├── Swap/                    USDT ↔ USDC
    │   ├── Send/                    P2P USDT/USDC
    │   ├── Sell/                    crypto off-ramp + send-naira
    │   └── Buy/                     NGN on-ramp (Centiiv + 1Click)
    └── Bootstrap/
        └── Kernel.php             WhatsApp entry point
```

### Request lifecycle

`Kernel::handleIncomingMessage()` dispatches in this order:

1. **Continue an in-progress flow** — if `users.chat_context` has `{flow, step}`
   and the router knows that step, run it.
2. **Awaiting PIN** — 6-digit messages are rejected; users must use the web PIN
   page. `cancel` is handled by v2 `CancelStep`.
3. **Start a new flow** — if `IntentRouter` matches a flow-entry command
   (e.g. `buy 5000`, `sell 5 USDC`), run that flow's start step with empty state.
4. **Unknown** — reply with the menu hint.

A step returns a `StepResult`; the Kernel applies it:

| Outcome      | Kernel action                                            |
|--------------|----------------------------------------------------------|
| `transition` | merge `statePatch` + `{flow, step}` → save `chat_context`|
| `complete`   | clear `chat_context`                                     |
| `stay`       | leave state unchanged (e.g. re-prompt after bad input)   |
| `handOff`    | log + unknown-command reply (should not occur)           |

State lives in the **same `users.chat_context` JSON column** the legacy bot
uses, so the two never maintain competing stores. Buy quote workers
(`SendraBuyQuoteWorkerService`) write the same step names (`await_quote_confirm`,
etc.) that v2 steps expect.

---

## Flow coverage

| In v2 | Notes |
|-------|--------|
| Commands: `balance`, `menu`, `receive`, `history`, `cancel`, `/help`, `change pin`, `rate` | |
| **Onboarding** — welcome, create account, PIN setup link | |
| Swap USDT ↔ USDC (PIN via `confirm-pin-v2.php`) | Requires `SENDRA_PANORA_WALLET_SWAP` |
| Send (crypto P2P) + voucher escrow | Web claim via `VoucherClaimService` |
| Sell crypto + send-naira (1Click + Centiiv) | USDT uses 1Click, not Panora sell |
| Bank screenshot OCR | Idle image → asset pick |
| **Buy** — quote, confirm, virtual bank account | |
| Deposit / withdraw | 1Click must be configured |

### Buy flow (v2)

Steps under `Steps/Buy/` mirror legacy `chat_context.step` values:

| Step | User action |
|------|-------------|
| `entry` | `buy`, `buy 5000`, `buy 5 USDC` |
| `await_amount` | Enter Naira spend |
| `await_asset` | Pick USDT / USDC |
| `quote_pending` | Async quote worker running |
| `await_quote_confirm` | Tap **Yes** → virtual bank |
| `await_opening_order` | Centiiv order creation in flight |

Services: `Services/Buy/QuoteService` (enqueue + sync fallback),
`Services/Buy/OrderService` (Centiiv order + bank delivery). On-ramp pending
rows use `tx_type = onramp_oneclick_centiiv` with `aptos_v2: true` and
`origin_whatsapp_phone_id` for receipt routing.

---

## Testing setup (important)

We test v2 by **repurposing the Sendra Logistics WhatsApp number**. While
testing:

The **live Aptos number uses Kernel** (no MessageController). Optionally set
`APTOS_V2_TEST_ON_LOGISTICS=1` to drive the same Kernel from the Logistics
number (Logistics bot offline while that flag is on).

- v2 connects to the **Aptos database** (the `name => 'aptos'` entry in
  `config/Bots.php`), *not* the Logistics DB — even when inbound is on the
  Logistics phone id. The Kernel does this in `Kernel::connectAptosDb()`.

### Enable it

In `.env`:

```env
APTOS_V2_TEST_ON_LOGISTICS=1
SENDRA_PANORA_WALLET_SWAP=1   # swap
```

Then message the **Logistics** number on WhatsApp:

```
buy 5000
```

Pick USDT/USDC → confirm quote → receive virtual bank details.

Other examples:

```
swap 2 usdt to usdc
sell 0.5 USDC
send 1000 naira to 0123456789 GTBank
balance
```

Unknown messages get the menu hint. There is no MessageController fallback.

### Disable it

Set `APTOS_V2_TEST_ON_LOGISTICS=0` (or remove it). The Logistics bot returns to
normal. No code changes or deploys needed.

The wiring is a single guarded block in `webhook.php` (search for
`APTOS_V2_TEST_ON_LOGISTICS`).

---

## How to add a step / port a flow

1. **Create the step class** in `src/Steps/<Flow>/`, implementing
   `StepInterface` (extend `AbstractStep` for the `reply()`/`buttons()`
   helpers). Do work, then `return StepResult::transition(...)`,
   `::complete()`, `::stay()`, or `::handOff()`.

2. **Register it** in `config/steps.php`:
   `'sell:amount' => \AptosV2\Steps\Sell\SellAmountStep::class,`

3. **If it's a flow entry point**, add an intent in `config/intents.php`
   pointing at its start step.

4. **Need a service?** Register it once in `Kernel::boot()`
   (`$container->set('panora', fn () => new SendraPanoraService());`) and read it
   in the step via `$ctx->services->get('panora')`.

5. **Persisted step keys are data.** The `flow`/`step` strings are stored in
   `chat_context`; renaming them needs a migration for in-flight sessions.

---

## What to do next

- [x] **Swap** — quote, pending tx, PIN via `confirm-pin-v2.php`
- [x] **Send** — P2P USDT/USDC
- [x] **Sell** — crypto off-ramp + send-naira sizing + post-PIN worker
- [x] **Buy** — on-ramp quote + Centiiv virtual bank
- [x] **Command layer** — balance, menu, receive, history, cancel, help, change pin
- [x] **Onboarding** — welcome, create account, web PIN setup
- [x] **Web-only PIN** — in-chat 6-digit PIN rejected; resend secure link
- [x] **Bank OCR** — idle account screenshot
- [x] **Retire MessageController** — Kernel is the Aptos WhatsApp entry point

### Conventions

- Steps are **stateless** — no per-request fields; everything via `StepContext`.
- **Never** read `chat_context` directly in a step; the Kernel hands you decoded
  `state` and persists your `StepResult`.
- Side-effects (WhatsApp sends) happen inside steps; **state changes** happen via
  the returned `StepResult` only.
- Keep flow data small and JSON-serializable (it lives in `chat_context`).

---

## PIN confirmation (v2 vs legacy)

| Flow | PIN page | WhatsApp replies after PIN |
|------|----------|----------------------------|
| Legacy Aptos (`confirm-pin.php`) | `/confirm-pin.php` | Aptos business number |
| Aptos v2 (swap, send, sell) | `/confirm-pin-v2.php` on **`APTOS_V2_PUBLIC_BASE_URL`** | Bot that started the flow |
| Sendra KYC tier upgrades | `/kyc-verify.php` on **`APTOS_V2_PUBLIC_BASE_URL`** | Aptos business number |

v2 PIN and KYC links use `APTOS_V2_PUBLIC_BASE_URL` (not `SENDRA_PUBLIC_BASE_URL`), so legacy
`confirm-pin.php` can stay on `coinectra.stipendly.app`. Nginx on usesendra.com must
forward `/confirm-pin-v2.php` and `/kyc-verify.php` to `/var/www/html/coinectra/` PHP files
(see `sites-available/usesendra.com` on the server).

v2 pending rows store `aptos_v2: true` and `origin_whatsapp_phone_id` in
`human_description`. `confirm-pin-v2.php` re-binds WhatsApp to that phone id
before executing swap/send/sell. Buy on-ramp rows use the same metadata for
Centiiv receipt delivery via `WhatsAppBotResolver`.

**`SENDRA_LOGISTICS_WHATSAPP_CHAT_NUMBER`** — customer-facing Logistics WhatsApp
number for the wa.me link after PIN success (`2347010100734` = +234 701 010 0734).
Not the same as `WHATSAPP_LOGISTICS_PHONE_NUMBER_ID` (Meta API id). Set in `.env`.

---

## Wiring reference (files outside this folder)

- `composer.json` — PSR-4 autoload `"AptosV2\\": "aptos-v2/src/"`.
  Run `composer dump-autoload` after pulling.
- `webhook.php` — Aptos phone id always boots `Kernel`. Logistics uses Kernel only when `APTOS_V2_TEST_ON_LOGISTICS=1`.
- `confirm-pin.php` / `confirm-pin-v2.php` — `PinConfirmBootstrap` (PIN + post-PIN execution).
- `src/scripts/run_offramp_after_pin.php` — `PostPinExecutionService` / `OneClickOfframpExecutionService`.
- `.env` — `APTOS_V2_PUBLIC_BASE_URL`, `SENDRA_LOGISTICS_WHATSAPP_CHAT_NUMBER`.
