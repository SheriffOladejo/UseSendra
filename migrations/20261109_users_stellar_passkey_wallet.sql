-- Stellar OpenZeppelin Smart Account passkey wallets.
-- Kept alongside custodial stellar_address / encrypted_stellar_private_key (never deleted).
-- Receive stays shared G + memo; preferred flag chooses which C is used for spend / post-sweep.

ALTER TABLE users
  ADD COLUMN stellar_passkey_address VARCHAR(64) NULL DEFAULT NULL AFTER encrypted_stellar_private_key,
  ADD COLUMN stellar_passkey_credential_id VARCHAR(255) NULL DEFAULT NULL AFTER stellar_passkey_address,
  ADD COLUMN stellar_passkey_credential_json MEDIUMTEXT NULL DEFAULT NULL AFTER stellar_passkey_credential_id,
  ADD COLUMN preferred_stellar_wallet VARCHAR(16) NOT NULL DEFAULT 'custodial' AFTER stellar_passkey_credential_json,
  ADD COLUMN stellar_passkey_created_at DATETIME NULL DEFAULT NULL AFTER preferred_stellar_wallet;

CREATE UNIQUE INDEX users_stellar_passkey_address_unique ON users (stellar_passkey_address);
