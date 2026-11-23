-- Custodial → self-custodial (passkey) migration progress.
-- Custodial encrypted keys are never deleted after migration.

ALTER TABLE users
  ADD COLUMN passkey_migration_status VARCHAR(32) NOT NULL DEFAULT 'none'
    COMMENT 'none|prompted|passkeys_created|sweep_pending|completed|failed|skipped'
    AFTER preferred_arc_wallet,
  ADD COLUMN passkey_migration_started_at DATETIME NULL DEFAULT NULL
    AFTER passkey_migration_status,
  ADD COLUMN passkey_migration_completed_at DATETIME NULL DEFAULT NULL
    AFTER passkey_migration_started_at;
