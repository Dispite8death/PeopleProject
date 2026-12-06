-- Флаг вуза отделён от active (задан ли локальный пароль). История не удаляется.
ALTER TABLE users ADD COLUMN IF NOT EXISTS directory_enabled BOOLEAN NOT NULL DEFAULT TRUE;

-- Справочник источников: без паролей, endpoint и сервисных токенов.
CREATE TABLE IF NOT EXISTS directory_sources (
    id VARCHAR(64) PRIMARY KEY,
    label VARCHAR(160) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Устойчивый внешний ID группы, название не используется как идентификатор.
CREATE TABLE IF NOT EXISTS directory_groups (
    provider_id VARCHAR(64) NOT NULL,
    external_id VARCHAR(120) COLLATE utf8mb4_bin NOT NULL,
    group_id VARCHAR(36) NOT NULL UNIQUE,
    source_hash CHAR(64) NOT NULL,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (provider_id, external_id),
    FOREIGN KEY (provider_id) REFERENCES directory_sources(id),
    FOREIGN KEY (group_id) REFERENCES study_groups(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Пароли/хеши внешней системы не импортируются. login_id - идентификатор CAS.
CREATE TABLE IF NOT EXISTS directory_users (
    provider_id VARCHAR(64) NOT NULL,
    external_id VARCHAR(120) COLLATE utf8mb4_bin NOT NULL,
    user_id VARCHAR(36) NOT NULL UNIQUE,
    login_id VARCHAR(120) COLLATE utf8mb4_bin NOT NULL,
    source_hash CHAR(64) NOT NULL,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (provider_id, external_id),
    UNIQUE (provider_id, login_id),
    FOREIGN KEY (provider_id) REFERENCES directory_sources(id),
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Журнал хранит сводные числа, а не полную выгрузку персональных данных.
CREATE TABLE IF NOT EXISTS directory_sync_runs (
    id VARCHAR(36) PRIMARY KEY,
    provider_id VARCHAR(64) NOT NULL,
    snapshot_id VARCHAR(120) NOT NULL,
    payload_hash CHAR(64) NOT NULL,
    summary_json TEXT NOT NULL,
    created_by VARCHAR(36) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (provider_id, snapshot_id),
    FOREIGN KEY (provider_id) REFERENCES directory_sources(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    CHECK (JSON_VALID(summary_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Успешная команда 1С атомарна с созданием заявки и исходными уведомлениями.
CREATE TABLE IF NOT EXISTS integration_requests (
    provider_id VARCHAR(64) NOT NULL,
    external_id VARCHAR(120) COLLATE utf8mb4_bin NOT NULL,
    payload_hash CHAR(64) NOT NULL,
    request_id VARCHAR(36) NOT NULL UNIQUE,
    instructor_external_id VARCHAR(120) COLLATE utf8mb4_bin NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (provider_id, external_id),
    FOREIGN KEY (request_id) REFERENCES requests(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Каждый ключ команды запоминается, даже если external_id уже создан другим повтором.
CREATE TABLE IF NOT EXISTS integration_receipts (
    provider_id VARCHAR(64) NOT NULL,
    operation_key VARCHAR(128) COLLATE utf8mb4_bin NOT NULL,
    external_id VARCHAR(120) COLLATE utf8mb4_bin NOT NULL,
    payload_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (provider_id, operation_key),
    FOREIGN KEY (provider_id, external_id) REFERENCES integration_requests(provider_id, external_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
