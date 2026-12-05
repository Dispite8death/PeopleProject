-- Delivery accounting intentionally survives deletion of notifications/outbox.
-- The account row is locked before checking or reserving the rolling allowance.
CREATE TABLE IF NOT EXISTS email_quota_accounts (
    account_key CHAR(64) PRIMARY KEY,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS email_quota_usage (
    id VARCHAR(36) PRIMARY KEY,
    account_key CHAR(64) NOT NULL,
    attempt_key VARCHAR(180) NOT NULL,
    outbox_id VARCHAR(36) NULL,
    attempt_number INT NULL,
    state VARCHAR(12) NOT NULL,
    counted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    finalized_at DATETIME(6) NULL,
    UNIQUE (account_key, attempt_key),
    INDEX (account_key, state, counted_at),
    INDEX (outbox_id, state),
    CHECK (state IN ('reserved', 'accepted', 'uncertain', 'released')),
    CHECK (attempt_number IS NULL OR attempt_number > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
