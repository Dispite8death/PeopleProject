<?php
declare(strict_types=1);

/** Часть сервиса рабочего пространства: Participation. Использует db/viewer основного WorkspaceService. */
trait WorkspaceParticipation
{
    /**
     * Сохраняет собственный ответ студента с проверкой срока, расписания, квоты мест и необратимости отказа.
     *
     * Читает: group_approvals, invitations, requests. Изменяет: invitations, requests. Может записать уведомления и задания выбранного канала; сеть выполняет отдельный worker.
     *
     * @param string $id Идентификатор строки invitations, принадлежащей текущему студенту; не ID заявки.
     * @param array $input Объект {action:accept|reserve|decline|withdraw}. accept подтверждает основное место, reserve явно соглашается на очередь, decline отказывается впервые, withdraw выходит из основного состава/резерва. Отказ и выход необратимы; id принадлежит текущему студенту. Запись, резерв и выход возможны только до начала; повтор того же принятого accept/reserve безопасен.
     * @return array Текущее приглашение в формате invitationView() после ответа и автозамены.
     * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function respond(string $id, array $input): array
    {
        require_role($this->viewer, 'student');
        $i = row($this->db, 'SELECT * FROM invitations WHERE id = ? AND user_id = ?', [$id, $this->viewer['id']]);
        if (!$i) problem(404, 'NOT_FOUND', 'Приглашение не найдено.');
        $action = $input['action'] ?? null;
        if (!in_array($action, ['accept', 'reserve', 'decline', 'withdraw'], true)) problem(422, 'VALIDATION_ERROR', 'Неизвестное действие.');
        $r = $this->requestRow($i['request_id']);
        $approval = row($this->db, 'SELECT decision FROM group_approvals WHERE request_id = ? AND group_id = ?', [$r['id'], $i['group_id']]);
        if ($r['lifecycle'] !== 'active' || ($approval['decision'] ?? null) !== 'approved') problem(409, 'STATE_CHANGED', 'Приглашение больше недоступно.');
        if ($this->eventEnded($r)) problem(409, 'EVENT_ENDED', 'Время мероприятия уже закончилось.');
        if (in_array($action, ['accept', 'reserve', 'withdraw'], true) && $this->eventStarted($r)) {
            problem(409, 'EVENT_STARTED', 'Мероприятие уже началось. Записаться, встать в резерв или отменить участие можно только до его начала.');
        }
        if (($action === 'accept' && $i['response'] === 'accepted') || ($action === 'reserve' && $i['response'] === 'reserved')) return $this->invitationView($i);
        if (($action === 'withdraw' && !in_array($i['response'], ['accepted', 'reserved'], true)) || ($action !== 'withdraw' && $i['response'] !== 'pending')) {
            problem(409, 'STATE_CHANGED', 'Ответ уже изменился.');
        }
        if (in_array($action, ['accept', 'reserve'], true)) {
            $this->requireFreeStudent($r, $this->viewer['id']);
            if ($action === 'accept' && $r['participant_limit'] !== null && $this->participantCount($r['id']) >= (int)$r['participant_limit']) problem(409, 'CAPACITY_FULL', 'Мест больше нет.');
            $conflict = row($this->db, "SELECT i.id FROM invitations i JOIN requests r ON r.id = i.request_id WHERE i.user_id = ? AND i.response = 'accepted' AND r.lifecycle = 'active' AND r.id <> ? AND r.starts_at < ? AND r.ends_at > ? LIMIT 1", [$this->viewer['id'], $r['id'], $r['ends_at'], $r['starts_at']]);
            if ($conflict) problem(409, 'TIME_CONFLICT', 'У вас уже есть участие в это время.');
        }
        if ($action === 'reserve') {
            execute_sql($this->db, "UPDATE invitations SET response = 'reserved', reserved_at = UTC_TIMESTAMP(6) WHERE id = ?", [$id]);
            $this->promoteReserved($r['id'], $i['user_id']);
            $current = row($this->db, 'SELECT * FROM invitations WHERE id = ?', [$id]);
            if ($current['response'] === 'reserved') notify_user($this->db, $i['user_id'], $r['id'], 'Вы в резерве', $r['title'] . ': место будет подтверждено автоматически, когда освободится.', 'reservation:' . $id, ['kind' => 'invitation', 'id' => $id]);
            if ($r['participant_limit'] !== null && $this->participantCount($r['id']) >= (int)$r['participant_limit']) notify_request_full($this->db, $r);
            notify_user($this->db, $r['author_id'], $r['id'], 'Обновились ответы участников', $r['title'] . ': проверьте отчёт в личном кабинете.', 'response:' . new_id());
            return $this->invitationView($current);
        }
        $response = ['accept' => 'accepted', 'decline' => 'declined', 'withdraw' => 'withdrawn'][$action];
        if ($action === 'withdraw') $this->cancelReservationNotices($id);
        execute_sql($this->db, 'UPDATE invitations SET response = ?, reserved_at = NULL WHERE id = ?', [$response, $id]);
        if ($action === 'withdraw' && $i['response'] === 'accepted') {
            execute_sql($this->db, 'UPDATE requests SET needs_refill = 1, updated_at = UTC_TIMESTAMP() WHERE id = ?', [$r['id']]);
            $this->promoteReserved($r['id']);
        }
        if ($action === 'accept') {
            $this->declineConflictingInvitations($i['user_id'], $r);
            if ($r['participant_limit'] !== null && $this->participantCount($r['id']) >= (int)$r['participant_limit']) execute_sql($this->db, 'UPDATE requests SET needs_refill = 0 WHERE id = ?', [$r['id']]);
        }
        notify_user($this->db, $r['author_id'], $r['id'], 'Обновились ответы участников', $r['title'] . ': проверьте отчёт в личном кабинете.', 'response:' . new_id());
        if ($action === 'accept' && $r['participant_limit'] !== null && $this->participantCount($r['id']) >= (int)$r['participant_limit']) {
            notify_request_full($this->db, $r);
        }
        return $this->invitationView(row($this->db, 'SELECT * FROM invitations WHERE id = ?', [$id]));
    }
}
