-- Пример изменения уже существующей таблицы без потери строк.
-- Старые заявки получают время создания, новые — DEFAULT CURRENT_TIMESTAMP.
ALTER TABLE requests ADD COLUMN IF NOT EXISTS updated_at DATETIME NULL;
UPDATE requests SET updated_at = created_at WHERE updated_at IS NULL;
ALTER TABLE requests MODIFY COLUMN updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP;
