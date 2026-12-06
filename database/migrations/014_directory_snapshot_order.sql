-- Время формирования выгрузки хранится отдельно от времени её локального применения.
-- NULL допускается для уже существовавших журналов до введения этой проверки.
ALTER TABLE directory_sync_runs ADD COLUMN IF NOT EXISTS generated_at DATETIME NULL;
