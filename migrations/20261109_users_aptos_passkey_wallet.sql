-- Aptos native WebAuthn / AIP-66 passkey accounts.
-- Kept alongside custodial aptos_address / encrypted_private_key (never deleted).

ALTER TABLE users
  ADD COLUMN aptos_passkey_address VARCHAR(66) NULL DEFAULT NULL AFTER encrypted_private_key,
  ADD COLUMN aptos_passkey_credential_id VARCHAR(255) NULL DEFAULT NULL AFTER aptos_passkey_address,
  ADD COLUMN aptos_passkey_credential_json MEDIUMTEXT NULL DEFAULT NULL AFTER aptos_passkey_credential_id,
  ADD COLUMN preferred_aptos_wallet VARCHAR(16) NOT NULL DEFAULT 'custodial' AFTER aptos_passkey_credential_json,
  ADD COLUMN aptos_passkey_created_at DATETIME NULL DEFAULT NULL AFTER preferred_aptos_wallet;

CREATE UNIQUE INDEX users_aptos_passkey_address_unique ON users (aptos_passkey_address);
