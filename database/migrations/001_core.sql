CREATE TABLE IF NOT EXISTS users (
    id VARCHAR(36) PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(254) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_roles (
    user_id VARCHAR(36) NOT NULL,
    role VARCHAR(16) NOT NULL,
    PRIMARY KEY (user_id, role),
    FOREIGN KEY (user_id) REFERENCES users(id),
    CHECK (role IN ('teacher','curator','leader','student','admin'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS study_groups (
    id VARCHAR(36) PRIMARY KEY,
    name VARCHAR(60) NOT NULL UNIQUE,
    faculty VARCHAR(160) NOT NULL DEFAULT '',
    curator_id VARCHAR(36) NULL,
    leader_id VARCHAR(36) NULL,
    FOREIGN KEY (curator_id) REFERENCES users(id),
    FOREIGN KEY (leader_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS group_memberships (
    user_id VARCHAR(36) PRIMARY KEY,
    group_id VARCHAR(36) NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (group_id) REFERENCES study_groups(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS requests (
    id VARCHAR(36) PRIMARY KEY,
    author_id VARCHAR(36) NOT NULL,
    title VARCHAR(160) NOT NULL,
    description TEXT NOT NULL,
    type VARCHAR(8) NOT NULL,
    location VARCHAR(255) NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    audience VARCHAR(8) NOT NULL,
    participant_limit INT NULL,
    lifecycle VARCHAR(12) NOT NULL DEFAULT 'active',
    needs_refill BOOLEAN NOT NULL DEFAULT FALSE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (author_id) REFERENCES users(id),
    CHECK (type IN ('help','event')),
    CHECK (audience IN ('selected','all','free')),
    CHECK (lifecycle IN ('active','cancelled','completed')),
    CHECK (ends_at > starts_at),
    CHECK (participant_limit IS NULL OR participant_limit > 0),
    INDEX (author_id, created_at),
    INDEX (starts_at, ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS group_approvals (
    id VARCHAR(36) PRIMARY KEY,
    request_id VARCHAR(36) NOT NULL,
    group_id VARCHAR(36) NOT NULL,
    decision VARCHAR(10) NOT NULL DEFAULT 'pending',
    decided_by VARCHAR(36) NULL,
    UNIQUE (request_id, group_id),
    FOREIGN KEY (request_id) REFERENCES requests(id),
    FOREIGN KEY (group_id) REFERENCES study_groups(id),
    FOREIGN KEY (decided_by) REFERENCES users(id),
    CHECK (decision IN ('pending','approved','rejected'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invitations (
    id VARCHAR(36) PRIMARY KEY,
    request_id VARCHAR(36) NOT NULL,
    user_id VARCHAR(36) NOT NULL,
    group_id VARCHAR(36) NOT NULL,
    response VARCHAR(10) NOT NULL DEFAULT 'pending',
    UNIQUE (request_id, user_id),
    FOREIGN KEY (request_id) REFERENCES requests(id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (group_id) REFERENCES study_groups(id),
    CHECK (response IN ('pending','accepted','declined','withdrawn')),
    INDEX (user_id, response)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Общая блокировка команд MVP: изменения мест/согласований сериализуются.
-- Намеренно простой вариант для небольшого учебного пилота.
CREATE TABLE IF NOT EXISTS command_mutex (
    id INT PRIMARY KEY
) ENGINE=InnoDB;
INSERT IGNORE INTO command_mutex (id) VALUES (1);

CREATE TABLE IF NOT EXISTS idempotency_results (
    user_id VARCHAR(36) NOT NULL,
    operation_key VARCHAR(128) NOT NULL,
    signature CHAR(64) NOT NULL,
    http_status INT NOT NULL,
    result_json MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, operation_key),
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
    bucket CHAR(64) PRIMARY KEY,
    attempts INT NOT NULL DEFAULT 0,
    window_started BIGINT NOT NULL
) ENGINE=InnoDB;
