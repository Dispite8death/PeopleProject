-- Черновики решают цикл создания группы и назначения её первого старосты.
ALTER TABLE study_groups ADD COLUMN IF NOT EXISTS status VARCHAR(8) NULL;
UPDATE study_groups g SET g.status = CASE WHEN EXISTS (
    SELECT 1 FROM users u
    JOIN user_roles s ON s.user_id = u.id AND s.role = 'student'
    JOIN user_roles l ON l.user_id = u.id AND l.role = 'leader'
    JOIN group_memberships m ON m.user_id = u.id AND m.group_id = g.id
    WHERE u.id = g.leader_id AND u.active = 1
) THEN 'active' ELSE 'draft' END WHERE g.status IS NULL;
ALTER TABLE study_groups MODIFY COLUMN status VARCHAR(8) NOT NULL DEFAULT 'draft';
ALTER TABLE study_groups ADD CONSTRAINT IF NOT EXISTS study_group_status CHECK (status IN ('draft', 'active'));
ALTER TABLE study_groups ADD CONSTRAINT IF NOT EXISTS active_group_has_leader CHECK (status <> 'active' OR leader_id IS NOT NULL);

-- Смена пароля закрывает старые сессии без хранения session_id в таблице пользователей.
ALTER TABLE users ADD COLUMN IF NOT EXISTS session_version INT NOT NULL DEFAULT 1;
