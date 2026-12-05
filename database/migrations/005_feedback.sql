CREATE TABLE IF NOT EXISTS feedback (
    id VARCHAR(36) PRIMARY KEY,
    user_id VARCHAR(36) NOT NULL,
    kind VARCHAR(12) NOT NULL,
    rating TINYINT NULL,
    message TEXT NOT NULL,
    context VARCHAR(40) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id),
    CHECK (kind IN ('issue', 'suggestion', 'review')),
    CHECK (rating IS NULL OR rating BETWEEN 1 AND 5),
    INDEX (created_at, id),
    INDEX (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
