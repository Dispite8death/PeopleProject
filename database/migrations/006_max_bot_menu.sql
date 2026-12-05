-- Снимок клавиатуры сохраняется вместе с ответом: доставщик не угадывает
-- назначение сообщения по его тексту. Старые записи остаются совместимыми.
ALTER TABLE max_outbox ADD COLUMN IF NOT EXISTS attachments_json JSON NULL;
-- UUID остаётся первичным ключом; последовательность задаёт порядок доставки.
ALTER TABLE max_outbox ADD COLUMN IF NOT EXISTS dispatch_order BIGINT UNSIGNED NOT NULL AUTO_INCREMENT UNIQUE;

-- Только короткое подтверждение удаления, без одноразовых кодов и паролей.
CREATE TABLE IF NOT EXISTS max_bot_confirmations (
    max_user_id VARCHAR(32) PRIMARY KEY,
    user_id VARCHAR(36) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
