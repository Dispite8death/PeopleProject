CREATE TABLE IF NOT EXISTS schedule_settings (
    id INT PRIMARY KEY,
    revision INT NOT NULL DEFAULT 0,
    settings_json MEDIUMTEXT NOT NULL,
    updated_by VARCHAR(36) NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (updated_by) REFERENCES users(id),
    CHECK (id = 1),
    CHECK (JSON_VALID(settings_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS group_schedules (
    group_id VARCHAR(36) PRIMARY KEY,
    revision INT NOT NULL,
    status VARCHAR(12) NOT NULL,
    valid_from DATE NOT NULL,
    valid_to DATE NOT NULL,
    document_json MEDIUMTEXT NOT NULL,
    updated_by VARCHAR(36) NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (group_id) REFERENCES study_groups(id),
    FOREIGN KEY (updated_by) REFERENCES users(id),
    CHECK (status IN ('draft', 'published')),
    CHECK (valid_to >= valid_from),
    CHECK (JSON_VALID(document_json)),
    INDEX (status, valid_from, valid_to)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
