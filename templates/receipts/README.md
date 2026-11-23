# Sendra buy / sell receipts (HTML + GD)

Templates:

- `buy.html` — on-ramp (NGN paid → crypto received)
- `payout.html` — off-ramp / sell (crypto → bank withdrawal)
- `rates.html` — rate card

Placeholders are filled by `SendraPayoutReceiptHtmlRenderer`. Production on this host uses the GD path in `SendraPayoutReceiptImageService` (Chromium snap is unreliable as www-data); keep HTML and GD layouts in sync.

## Buy vs sell

| | Buy | Sell |
|--|--|--|
| Hero | You paid ₦… | You withdrew ₦… |
| Sub line | You received [asset] | From [asset] |
| Type pill | green `✓ buy` | peach `✓ sell` |
| Bank block | Paid to (deposit account) | Sent to (withdrawal account) |

## Verification QR

Both receipts embed a signed QR pointing at `https://usesendra.com/verify?t=…`.

- Issuer / verifier: `SendraReceiptVerificationService`
- Public page: `wallet/receipt-verify.php` (nginx `/verify`)
- Optional secret: `SENDRA_RECEIPT_VERIFY_SECRET` (falls back to PIN confirm / internal API secret)

## Preview / WhatsApp QA

```bash
php src/scripts/generate_receipt_preview.php
php src/scripts/send_receipt_redesign_tests.php 2348164727987
```

Optional HTML capture (when Chromium works):

```env
SENDRA_RECEIPT_USE_HTML=1
SENDRA_RECEIPT_CHROMIUM_PATH=/usr/bin/chromium-browser
```
