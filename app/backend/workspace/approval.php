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
     * @param string $id Только legacy-строка group_approvals; direct-реестр всегда возвращает404 без решения; права проверяются по текущему ответственному её группы.
     * @param array $input Объект {decision:approved|rejected}. Решение текущего куратора либо старосты; approved выдаёт персональные приглашения, rejected не означает индивидуальный отказ студентов.
     * @return array Текущее согласование в формате approvalView().
     * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function decide(string $id, array $input): array
    {
        $a = row($this->db, 'SELECT * FROM group_approvals WHERE id = ?', [$id]);
        if (!$a) problem(404, 'NOT_FOUND', 'Согласование не найдено.');
        $r = $this->requestRow($a['request_id']);
        if (($r['workflow'] ?? 'approval') === 'direct') problem(404, 'NOT_FOUND', 'Согласование не найдено.');
        if ($this->responsible($a['group_id']) !== $this->viewer['id']) problem(404, 'NOT_FOUND', 'Согласование не найдено.');
        if (!array_intersect(['curator', 'leader'], $this->viewer['roles'])) problem(403, 'FORBIDDEN', 'Недостаточно прав.');
        $decision = $input['decision'] ?? null;
        if (!in_array($decision, ['approved', 'rejected'], true)) problem(422, 'VALIDATION_ERROR', 'Неизвестное решение.');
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
        if ($decision === 'approved') $this->issueGroupInvitations($r, $a['group_id']);
        notify_user($this->db, $r['author_id'], $r['id'], 'Решение группы', $r['title'] . ($decision === 'approved' ? ': распространение разрешено.' : ': распространение отклонено.'), 'decision:' . $id);
        return $this->approvalView(row($this->db, 'SELECT * FROM group_approvals WHERE id = ?', [$id]));
    }

    /**
     * Выбирает реальный состав группы: только активные доступные профили с ролью student.
     * @param string $groupId Внутренний ID уже проверенной группы.
     * @return list<array{id:string}> Только IDs; не выбирает ФИО/контакты и ничего не пишет.
     */
    private function groupInvitationStudents(string $groupId): array
    {
        return rows($this->db, "SELECT DISTINCT u.id FROM users u JOIN group_memberships m ON m.user_id=u.id
            JOIN user_roles r ON r.user_id=u.id AND r.role='student'
            WHERE m.group_id=? AND u.active=1 AND u.directory_enabled=1 ORDER BY u.id", [$groupId]);
    }

    /**
     * Повторяет расписание и конфликт принятого участия; для direct не требует прежнего active-статуса группы.
     * @param array $request id/audience/workflow/starts_at/ends_at; отсутствие workflow означает legacy approval.
     * @param string $studentId Реальный активный студент состава.
     * @return bool free подтверждён только при известных свободных занятиях и отсутствии пересечения; SQL только SELECT.
     */
    private function studentInvitationEligible(array $request, string $studentId): bool
    {
        if ($request['audience'] !== 'free') return true;
        $calendar = schedule_student_availability($this->db, $studentId, $request['starts_at'], $request['ends_at'], ($request['workflow'] ?? 'approval') !== 'direct');
        $conflict = row($this->db, "SELECT i.id FROM invitations i JOIN requests r ON r.id=i.request_id
            WHERE i.user_id=? AND i.response='accepted' AND r.lifecycle='active' AND r.id<>? AND r.starts_at<? AND r.ends_at>? LIMIT 1",
            [$studentId, $request['id'], $request['ends_at'], $request['starts_at']]);
        return $calendar['status'] === 'free' && !$conflict;
    }

    /**
     * Создаёт персональные приглашения и их уведомления, без события согласования или уведомления ответственного.
     * @param array $request Полная строка существующей заявки, в текущей command-транзакции.
     * @param string $groupId Группа реестра (technical approved для direct либо фактическое legacy-согласование).
     * @return void Записывает invitations/notifications/outbox; сеть отдельного worker не запускается.
     * UNIQUE(request_id,user_id) и event_key не дают повторной записи одного студента/уведомления.
     */
    private function issueGroupInvitations(array $request, string $groupId): void
    {
        foreach ($this->groupInvitationStudents($groupId) as $student) {
            if (!$this->studentInvitationEligible($request, $student['id'])) continue;
            execute_sql($this->db, 'INSERT INTO invitations (id,request_id,user_id,group_id) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE id=id',
                [new_id(), $request['id'], $student['id'], $groupId]);
            $invitation = row($this->db, 'SELECT id FROM invitations WHERE request_id=? AND user_id=?', [$request['id'], $student['id']]);
            notify_user($this->db, $student['id'], $request['id'], 'Новое приглашение', $request['title'],
                'invitation:' . $request['id'] . ':' . $student['id'], ['kind' => 'invitation', 'id' => $invitation['id']]);
        }
    }

}
