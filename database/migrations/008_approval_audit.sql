-- Новые решения сохраняют фактическую роль и время принятия.
-- Для старых решений эти сведения неизвестны: оставляем NULL.
ALTER TABLE group_approvals ADD COLUMN IF NOT EXISTS decided_role VARCHAR(8) NULL;
ALTER TABLE group_approvals ADD COLUMN IF NOT EXISTS decided_at DATETIME NULL;
