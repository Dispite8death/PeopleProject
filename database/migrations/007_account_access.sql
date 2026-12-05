-- Сама одноразовая ссылка существует только в ответе администратору.
-- В БД сохраняются хеш и версия учётки на момент выпуска.
CREATE TABLE IF NOT EXISTS account_access_tokens (
    user_id VARCHAR(36) PRIMARY KEY,
    token_hash CHAR(64) NOT NULL UNIQUE,
    purpose VARCHAR(10) NOT NULL,
    session_version INT NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id),
    CHECK (purpose IN ('activation', 'reset'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Отдельный лимит погашения: неудачные ссылки не блокируют обычный вход.
CREATE TABLE IF NOT EXISTS account_access_attempts (
    bucket CHAR(64) PRIMARY KEY,
    attempts INT NOT NULL DEFAULT 0,
    window_started BIGINT NOT NULL
) ENGINE=InnoDB;
