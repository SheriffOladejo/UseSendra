-- Arc passkey Modular Smart Contract Accounts (Circle MSCA).
-- Kept alongside custodial arc_address / encrypted_arc_private_key (never deleted).

ALTER TABLE users
  ADD COLUMN arc_passkey_address VARCHAR(42) NULL DEFAULT NULL AFTER encrypted_arc_private_key,
  ADD COLUMN arc_passkey_credential_id VARCHAR(255) NULL DEFAULT NULL AFTER arc_passkey_address,
  ADD COLUMN arc_passkey_credential_json MEDIUMTEXT NULL DEFAULT NULL AFTER arc_passkey_credential_id,
  ADD COLUMN preferred_arc_wallet VARCHAR(16) NOT NULL DEFAULT 'custodial' AFTER arc_passkey_credential_json,
  ADD COLUMN arc_passkey_created_at DATETIME NULL DEFAULT NULL AFTER preferred_arc_wallet;

CREATE UNIQUE INDEX users_arc_passkey_address_unique ON users (arc_passkey_address);
