-- Согласованный ключ источника студентов: номер студбилета, не ФИО/email и не CAS-сессия.
-- Таблица сохраняет связь и контакт для явных уведомлений; пароль/телефон не импортируются.
CREATE TABLE IF NOT EXISTS source_student_identities (
    source VARCHAR(64) NOT NULL,
    student_number VARCHAR(45) COLLATE utf8mb4_bin NOT NULL,
    source_row_id BIGINT UNSIGNED NOT NULL,
    user_id VARCHAR(36) NOT NULL UNIQUE,
    origin_owned BOOLEAN NOT NULL DEFAULT FALSE,
    notification_email VARCHAR(254) NULL,
    managed_group_id VARCHAR(36) NULL,
    source_hash CHAR(64) NOT NULL,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (source, student_number),
    UNIQUE (source, source_row_id),
    FOREIGN KEY (source) REFERENCES directory_sources(id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (managed_group_id) REFERENCES study_groups(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
