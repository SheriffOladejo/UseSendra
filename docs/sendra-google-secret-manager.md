# Google Secret Manager for Sendra (cheap alternative to HCP Vault)

## Why this fits

- Always-free tier: **6 active secret versions**, **10,000 access ops/month**
- Store the whole production env as **one secret** (`sendra-prod-env`) → stays in free tier
- Refresh a few times per day (e.g. every 6h) → hundreds of accesses/month, still free
- Paid overage is tiny ($0.06/version/mo, $0.03 per 10k accesses)

Not a full Vault replacement (no Transit crypto-as-a-service), but good for “secrets off a standing world-readable file / easier rotation.”

## One-time GCP setup (you)

1. Create/select a GCP project at https://console.cloud.google.com  
2. Enable **Secret Manager API**  
3. Create secret `sendra-prod-env` (type: secret data = contents of a sanitized env file)  
4. Create a **service account** e.g. `sendra-secrets@PROJECT.iam.gserviceaccount.com`  
5. Grant it **Secret Manager Secret Accessor** on that secret (least privilege)  
6. Create a JSON key → place on VPS as `/etc/sendra/gcp-sa.json` mode `600` (never git, never Drive plaintext)  
7. Optional: also create `sendra-prod-operators` for `*.env.operator` blobs

## VPS pieces (scaffolded)

| Path | Role |
|---|---|
| `/usr/local/sbin/sendra-gsm-pull.sh` | Pull secret → `/run/sendra/secrets.env` |
| `/usr/local/sbin/sendra-gsm-push-from-env.sh` | Upload current `.env` high-value keys as new secret version |
| `/etc/cron.d/sendra-gsm` | Optional refresh (e.g. every 6 hours) |
| `bootstrap_env.php` | Already loads `/run/sendra/secrets.env` over local `.env` |

## Recommended shape

1. Keep a **thin** on-disk `.env` (feature flags, non-secrets only) at `640 root:www-data`  
2. Put API keys / DB passwords / Circle / etc. in GSM as one dotenv blob  
3. `sendra-gsm-pull.sh` writes `/run/sendra/secrets.env` (`0640 root:www-data`) on tmpfs  
4. Reload PHP-FPM after pull if you need workers to pick up new putenv (or rely on per-request dotenv load — Sendra uses dotenv each request via bootstrap)

## Cost control

- Prefer **one** secret version active (destroy old versions after rotate)  
- Don’t poll every minute; 4–24×/day is enough  
- Don’t put the SA JSON in the GitHub repo or Drive backups folder

## Next step when ready

Share (via ShareBy): GCP project id + confirm SA key is on the VPS at `/etc/sendra/gcp-sa.json`, then we enable the cron and do a live pull test.
