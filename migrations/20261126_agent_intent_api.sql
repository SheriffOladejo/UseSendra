-- Sendra Agent Intent API (hackathon Tier 0)
-- Agents authenticate with a scoped API key bound to a user phone.
-- Spend intents either await owner passkey approval or use the server-held demo key (autonomous demo only).

CREATE TABLE IF NOT EXISTS agent_api_keys (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    agent_id CHAR(32) NOT NULL,
    user_phone VARCHAR(32) NOT NULL,
    name VARCHAR(128) NOT NULL DEFAULT '',
    key_prefix VARCHAR(16) NOT NULL,
    key_hash VARCHAR(255) NOT NULL,
    allow_autonomous TINYINT(1) NOT NULL DEFAULT 0,
    revoked_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME NULL DEFAULT NULL,
    UNIQUE KEY uq_agent_api_keys_agent_id (agent_id),
    KEY idx_agent_api_keys_phone (user_phone),
    KEY idx_agent_api_keys_prefix (key_prefix)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agent_intents (
    id CHAR(32) NOT NULL PRIMARY KEY,
    agent_id CHAR(32) NOT NULL,
    user_phone VARCHAR(32) NOT NULL,
    intent_type VARCHAR(32) NOT NULL,
    mode VARCHAR(16) NOT NULL,
    status VARCHAR(32) NOT NULL,
    amount VARCHAR(64) NULL DEFAULT NULL,
    currency VARCHAR(16) NULL DEFAULT NULL,
    chain VARCHAR(16) NULL DEFAULT NULL,
    recipient_address VARCHAR(128) NULL DEFAULT NULL,
    purpose VARCHAR(512) NULL DEFAULT NULL,
    idempotency_key VARCHAR(128) NULL DEFAULT NULL,
    pending_tx_id CHAR(32) NULL DEFAULT NULL,
    payload_json JSON NULL,
    result_json JSON NULL,
    error_message VARCHAR(512) NULL DEFAULT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_agent_intents_idem (agent_id, idempotency_key),
    KEY idx_agent_intents_phone_status (user_phone, status),
    KEY idx_agent_intents_pending_tx (pending_tx_id),
    KEY idx_agent_intents_agent (agent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
