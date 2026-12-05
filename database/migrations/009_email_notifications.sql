CREATE TABLE IF NOT EXISTS notification_preferences (
    user_id VARCHAR(36) PRIMARY KEY,
    channel VARCHAR(8) NOT NULL DEFAULT 'email',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id),
    CHECK (channel IN ('email', 'max', 'none'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Сохраняем прежний выбор MAX. Отказ не должен незаметно включить почту.
INSERT IGNORE INTO notification_preferences (user_id, channel)
SELECT user_id, CASE WHEN enabled = 1 THEN 'max' ELSE 'none' END FROM max_links;

CREATE TABLE IF NOT EXISTS email_outbox (
    id VARCHAR(36) PRIMARY KEY,
    dispatch_order BIGINT UNSIGNED NOT NULL AUTO_INCREMENT UNIQUE,
    event_key VARCHAR(180) NOT NULL UNIQUE,
    user_id VARCHAR(36) NOT NULL,
    notification_id VARCHAR(36) NOT NULL UNIQUE,
    recipient_email VARCHAR(254) NOT NULL,
    state VARCHAR(12) NOT NULL DEFAULT 'pending',
    attempts INT NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lease_until DATETIME NULL,
    last_error VARCHAR(80) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at DATETIME NULL,
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (notification_id) REFERENCES notifications(id),
    CHECK (state IN ('pending', 'sending', 'sent', 'failed', 'cancelled', 'uncertain')),
    INDEX (state, available_at, dispatch_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
