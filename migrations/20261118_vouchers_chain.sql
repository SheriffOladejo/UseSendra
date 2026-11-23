-- Multi-chain voucher escrow (Aptos / Stellar / Arc).
ALTER TABLE `vouchers`
    ADD COLUMN `chain` VARCHAR(16) NOT NULL DEFAULT 'aptos' AFTER `currency`;

CREATE INDEX `idx_vouchers_chain_status` ON `vouchers` (`chain`, `status`);
