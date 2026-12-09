-- UUID текущего пользователя платформы 1С не подменяет person ID каталога/CAS.
-- Только явное операторское связывание; профиль/роли/пароль этим обменом не создаются и не меняются.
CREATE TABLE IF NOT EXISTS onec_teacher_identities (
    source_id VARCHAR(64) NOT NULL,
    platform_user_id VARCHAR(120) COLLATE utf8mb4_bin NOT NULL,
    user_id VARCHAR(36) NOT NULL,
    identity_kind VARCHAR(12) NOT NULL DEFAULT 'uuid',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (source_id, platform_user_id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    CHECK (identity_kind IN ('uuid', 'adapter')),
    INDEX (user_id, source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
