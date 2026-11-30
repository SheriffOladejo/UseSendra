-- WhatsApp notify metadata + accrued Meta template fees for agent intents.

ALTER TABLE agent_intents
    ADD COLUMN wa_window VARCHAR(16) NULL DEFAULT NULL AFTER purpose,
    ADD COLUMN wa_notify_status VARCHAR(32) NULL DEFAULT NULL AFTER wa_window,
    ADD COLUMN wa_fee_usd DECIMAL(10, 6) NOT NULL DEFAULT 0 AFTER wa_notify_status,
    ADD COLUMN wa_fee_charged_at DATETIME NULL DEFAULT NULL AFTER wa_fee_usd;

-- Accrued utility-template fees to skim on the owner's next money move.
ALTER TABLE users
    ADD COLUMN pending_agent_wa_fee_usd DECIMAL(10, 6) NOT NULL DEFAULT 0;
