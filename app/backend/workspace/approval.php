<?php
declare(strict_types=1);

/** Часть сервиса рабочего пространства: Approval. Использует db/viewer основного WorkspaceService. */
trait WorkspaceApproval
{
    /**
     * Применяет решение текущего ответственного за группу и при согласии создаёт приглашения доступным студентам.
     *
     * Читает: group_approvals, group_memberships, invitations, requests, study_groups, user_roles, users. Изменяет: group_approvals, invitations. Может записать уведомления и задания выбранного канала; сеть выполняет отдельный worker.
     *
     * @param string $id Идентификатор строки group_approvals; права проверяются по текущему ответственному её группы.
     * @param array $input Объект {decision:approved|rejected}. Решение текущего куратора либо старосты; approved выдаёт персональные приглашения, rejected не означает индивидуальный отказ студентов.
     * @return array Текущее согласование в формате approvalView().
     * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function decide(string $id, array $input): array
    {
        $a = row($this->db, 'SELECT * FROM group_approvals WHERE id = ?', [$id]);
        if (!$a || $this->responsible($a['group_id']) !== $this->viewer['id']) problem(404, 'NOT_FOUND', 'Согласование не найдено.');
        if (!array_intersect(['curator', 'leader'], $this->viewer['roles'])) problem(403, 'FORBIDDEN', 'Недостаточно прав.');
        $decision = $input['decision'] ?? null;
        if (!in_array($decision, ['approved', 'rejected'], true)) problem(422, 'VALIDATION_ERROR', 'Неизвестное решение.');
        $r = $this->requestRow($a['request_id']);
        if ($a['decision'] !== 'pending' || $r['lifecycle'] !== 'active') problem(409, 'STATE_CHANGED', 'Решение уже принято или заявка закрыта.');
        if ($this->eventEnded($r)) problem(409, 'EVENT_ENDED', 'Время мероприятия уже закончилось.');
        if ($decision === 'approved' && $this->eventStarted($r)) problem(409, 'EVENT_STARTED', 'Мероприятие уже началось. Приглашать студентов уже поздно.');
        if ($decision === 'approved' && $r['audience'] === 'free') {
            $calendar = schedule_availability($this->db, $a['group_id'], $r['starts_at'], $r['ends_at']);
            if ($calendar['status'] !== 'free') problem(409, $calendar['status'] === 'busy' ? 'SCHEDULE_CONFLICT' : 'SCHEDULE_UNAVAILABLE', $calendar['reason']);
        }
        $group = row($this->db, 'SELECT curator_id FROM study_groups WHERE id = ?', [$a['group_id']]);
        $decidedRole = $group['curator_id'] === $this->viewer['id'] ? 'curator' : 'leader';
        execute_sql($this->db, 'UPDATE group_approvals SET decision = ?, decided_by = ?, decided_role = ?, decided_at = UTC_TIMESTAMP() WHERE id = ?', [$decision, $this->viewer['id'], $decidedRole, $id]);
        if ($decision === 'approved') {
            $students = rows($this->db, "SELECT u.id FROM users u JOIN group_memberships m ON m.user_id = u.id JOIN user_roles r ON r.user_id = u.id AND r.role = 'student' WHERE m.group_id = ? AND u.active = 1 AND u.directory_enabled = 1", [$a['group_id']]);
            foreach ($students as $student) {
                if ($r['audience'] === 'free') {
                    $calendar = schedule_student_availability($this->db, $student['id'], $r['starts_at'], $r['ends_at']);
                    $conflict = row($this->db, "SELECT i.id FROM invitations i JOIN requests r ON r.id = i.request_id WHERE i.user_id = ? AND i.response = 'accepted' AND r.lifecycle = 'active' AND r.id <> ? AND r.starts_at < ? AND r.ends_at > ? LIMIT 1", [$student['id'], $r['id'], $r['ends_at'], $r['starts_at']]);
                    if ($calendar['status'] !== 'free' || $conflict) continue;
                }
                execute_sql($this->db, 'INSERT INTO invitations (id, request_id, user_id, group_id) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id', [new_id(), $r['id'], $student['id'], $a['group_id']]);
                $invitation = row($this->db, 'SELECT id FROM invitations WHERE request_id = ? AND user_id = ?', [$r['id'], $student['id']]);
                notify_user($this->db, $student['id'], $r['id'], 'Новое приглашение', $r['title'], 'invitation:' . $r['id'] . ':' . $student['id'], ['kind' => 'invitation', 'id' => $invitation['id']]);
            }
        }
        notify_user($this->db, $r['author_id'], $r['id'], 'Решение группы', $r['title'] . ($decision === 'approved' ? ': распространение разрешено.' : ': распространение отклонено.'), 'decision:' . $id);
        return $this->approvalView(row($this->db, 'SELECT * FROM group_approvals WHERE id = ?', [$id]));
    }
}
