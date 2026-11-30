-- Pauses started by the transaction monitor. A row stops new transfers
-- until ends_at, then the account resumes with no admin action.

CREATE TABLE IF NOT EXISTS sendra_activity_holds (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_phone VARCHAR(32) NOT NULL,
    reason_code VARCHAR(40) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    evidence_key CHAR(40) NOT NULL,
    started_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_phone_reason (user_phone, reason_code),
    KEY idx_ends (ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
