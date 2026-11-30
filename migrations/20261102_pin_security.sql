-- PIN reset daily caps + wrong-PIN attempt tracking for confirm lockout.

CREATE TABLE IF NOT EXISTS pin_reset_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_phone VARCHAR(32) NOT NULL,
    completed_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_phone_day (user_phone, completed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pin_confirm_failures (
    user_phone VARCHAR(32) NOT NULL,
    pending_id VARCHAR(64) NOT NULL DEFAULT '',
    fail_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (user_phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pin_reset_face_captures (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_phone VARCHAR(32) NOT NULL,
    nin_last4 CHAR(4) NOT NULL DEFAULT '',
    face_file VARCHAR(160) NOT NULL,
    used_nin_fallback TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_phone_created (user_phone, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
