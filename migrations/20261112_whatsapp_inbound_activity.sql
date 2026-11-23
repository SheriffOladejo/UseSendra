-- Track last inbound WhatsApp message per phone for the customer-care window gate.
-- Used by WhatsAppService to refuse session/template sends outside ~23h.
CREATE TABLE IF NOT EXISTS whatsapp_inbound_activity (
    phone_number VARCHAR(32) NOT NULL,
    phone_number_id VARCHAR(32) NULL,
    last_inbound_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (phone_number),
    KEY idx_wa_inbound_at (last_inbound_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Soft bootstrap: users with a recent pending tx were almost certainly inside Meta's window.
INSERT IGNORE INTO whatsapp_inbound_activity (phone_number, last_inbound_at)
SELECT user_phone, MAX(created_at)
FROM pending_transactions
WHERE user_phone IS NOT NULL
  AND user_phone <> ''
  AND created_at > (NOW() - INTERVAL 23 HOUR)
GROUP BY user_phone;
