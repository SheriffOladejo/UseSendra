# Sendra Vault + encrypted Drive backup runbook

## Encrypted DB → Google Drive

### Pieces on the VPS

| Path | Purpose |
|---|---|
| `/usr/local/sbin/sendra-db-backup.sh` | Dump → gzip → tar → gpg AES256 → rclone upload |
| `/etc/cron.d/sendra-backup` | Sunday 03:00 UTC |
| `/etc/sendra/dump.passphrase` | Symmetric passphrase (mode `0600`) |
| `/etc/sendra/mysqldump.cnf` | `sendra_db` client creds (`0600`) |
| `/etc/sendra/mysqldump-logistics.cnf` | logistics DB client creds (`0600`) |
| `/root/.config/rclone/rclone.conf` | Google Drive OAuth (`0600`) |
| `/var/log/sendra-db-backup.log` | Backup log |

Remote folder: `sendra-gdrive:SendraDBBackups`  
Files: `sendra-db-YYYYMMDDTHHMMSSZ.tar.gz.gpg` (keeps last 8)

### One-time: connect Gmail (rclone)

The VPS cannot complete Google OAuth alone (redirect is `127.0.0.1`). Do this on a **laptop with a browser**:

1. Install rclone: https://rclone.org/install/
2. Run:

```bash
rclone authorize "drive"
```

3. Sign in as the backup Gmail → allow access.
4. Copy the **entire JSON token** rclone prints (starts with `{`).
5. Send it via ShareBy (password-protected), **not** chat.

On the VPS we will run:

```bash
rclone config create sendra-gdrive drive scope=drive.file token='…'
rclone mkdir sendra-gdrive:SendraDBBackups
echo ok | rclone rcat sendra-gdrive:SendraDBBackups/connectivity-test.txt
sudo /usr/local/sbin/sendra-db-backup.sh
```

### HCP Vault bootstrap (once you have cluster URL + admin token)

Share `VAULT_ADDR` and a short-lived admin token via ShareBy, then on the VPS:

```bash
export VAULT_ADDR='https://….hashicorp.cloud:8200'
export VAULT_TOKEN='…'
sudo -E /usr/local/sbin/sendra-vault-bootstrap.sh
sudo -E /usr/local/sbin/sendra-vault-seed-from-env.sh
sudo systemctl enable --now vault-agent-sendra
sudo systemctl status vault-agent-sendra --no-pager
# confirm /run/sendra/secrets.env exists (do not cat it in shared logs)
```

### Restore a dump

```bash
rclone copy sendra-gdrive:SendraDBBackups/sendra-db-STAMP.tar.gz.gpg /tmp/
gpg --batch --pinentry-mode loopback \
  --passphrase-file /etc/sendra/dump.passphrase \
  --decrypt /tmp/sendra-db-STAMP.tar.gz.gpg > /tmp/sendra-db-STAMP.tar.gz
mkdir -p /tmp/sendra-restore && tar -xzf /tmp/sendra-db-STAMP.tar.gz -C /tmp/sendra-restore
gunzip -c /tmp/sendra-restore/*/sendra_db.sql.gz | mysql ...
```

Never upload plaintext dumps or `.env` to Drive.

## HCP Vault (phase 1)

Goal: Vault Agent renders `/run/sendra/secrets.env`; PHP loads it from `bootstrap_env.php`.

Needed from operator (via ShareBy / out-of-band, never chat):

1. HCP Vault cluster address (`https://….hashicorp.cloud:8200`)
2. Admin / bootstrap token (one-time) to create KV paths + AppRoles
3. Or pre-created RoleID + SecretID if policies already exist

KV paths:

- `secret/data/sendra/prod/app`
- `secret/data/sendra/prod/encryption`
- `secret/data/sendra/prod/operators`
- `secret/data/sendra/prod/backup` (`DUMP_PASSPHRASE`)

After Agent is healthy, strip live API keys from on-disk `.env`.
