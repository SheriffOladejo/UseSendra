-- Source of wealth collected at the start of Tier 1.
-- The proof file itself is stored outside the web root.

ALTER TABLE users
    ADD COLUMN kyc_source_of_wealth VARCHAR(40) DEFAULT NULL;

ALTER TABLE users
    ADD COLUMN kyc_sow_proof_file VARCHAR(80) DEFAULT NULL;
