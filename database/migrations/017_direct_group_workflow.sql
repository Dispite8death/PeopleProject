-- Старые заявки сохраняют согласование; новый серверный маршрут 1С выбирает direct явно.
-- Технические строки group_approvals direct-заявки — реестр групп, а не чьё-либо решение.
ALTER TABLE requests ADD COLUMN workflow VARCHAR(10) NOT NULL DEFAULT 'approval';
ALTER TABLE requests ADD CONSTRAINT chk_requests_workflow CHECK (workflow IN ('approval', 'direct'));
