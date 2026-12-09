<?php
declare(strict_types=1);

/** Часть сервиса рабочего пространства: Reserve. Использует db/viewer основного WorkspaceService. */
trait WorkspaceReserve
{
    /**
     * Отзывает пересекающиеся приглашения и резерв после принятия другого мероприятия, сохраняя историю причин.
     *
     * Читает: invitations, requests. Изменяет: invitations. Может записать уведомления и задания выбранного канала; сеть выполняет отдельный worker.
     *
     * @param string $userId Внутренний идентификатор пользователя платформы, не MAX-id и не внешний логин.
     * @param array $request Запись requests из БД: id, author_id, lifecycle, starts_at, ends_at, participant_limit и содержимое заявки.
     * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    private function declineConflictingInvitations(string $userId, array $request): void
    {
        $affected = rows($this->db, "SELECT i.id, i.response, r.id AS request_id, r.author_id, r.title FROM invitations i JOIN requests r ON r.id = i.request_id WHERE i.user_id = ? AND i.response IN ('pending', 'reserved') AND r.lifecycle = 'active' AND r.id <> ? AND r.starts_at < ? AND r.ends_at > ?", [$userId, $request['id'], $request['ends_at'], $request['starts_at']]);
        foreach ($affected as $item) {
            if ($item['response'] === 'reserved') $this->cancelReservationNotices($item['id']);
            execute_sql($this->db, "UPDATE invitations SET response = 'declined', reserved_at = NULL WHERE id = ?", [$item['id']]);
            if ($item['response'] === 'reserved') notify_user($this->db, $userId, $item['request_id'], 'Резерв больше недоступен', $item['title'] . ': проверьте свои мероприятия и приглашения.', 'reservation-unavailable:' . $item['id']);
            notify_user($this->db, $item['author_id'], $item['request_id'], 'Обновились ответы участников', $item['title'] . ': проверьте отчёт в личном кабинете.', 'response:' . new_id());
        }
    }

    /**
     * Отменяет ещё не отправленные сообщения об уже изменившемся состоянии конкретного резерва.
     *
     * Читает: notifications.
     *
     * @param string $invitationId Идентификатор персонального приглашения/строки резерва.
     * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    private function cancelReservationNotices(string $invitationId): void
    {
        foreach (['max_outbox', 'email_outbox'] as $table) {
            execute_sql($this->db, "UPDATE $table o JOIN notifications n ON n.id = o.notification_id SET o.state = 'cancelled' WHERE o.state = 'pending' AND n.event_key IN (?, ?)", ['reservation:' . $invitationId, 'reservation-promoted:' . $invitationId]);
        }
    }

    /**
     * После изменения календаря повторно проверяет резерв активных будущих заявок и запускает допустимые повышения.
     *
     * Читает: group_memberships, invitations, requests. Может записать уведомления и задания выбранного канала; сеть выполняет отдельный worker.
     *
     * @param ?string $groupId Идентификатор существующей учебной группы. null снимает ограничение по группе.
     * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
     * @throws PDOException Не удалось прочитать или изменить БД.
     * @throws LogicException Операция не может быть выполнена по проверенному внутреннему контракту.
     */
    public function refreshScheduleReservations(?string $groupId = null): void
    {
        if (!$this->db->inTransaction()) throw new LogicException('Calendar reserve refresh requires command transaction.');
        $sql = "SELECT DISTINCT r.id FROM requests r JOIN invitations i ON i.request_id = r.id JOIN group_memberships m ON m.user_id = i.user_id WHERE r.audience = 'free' AND r.lifecycle = 'active' AND r.starts_at > UTC_TIMESTAMP() AND i.response = 'reserved'";
        $params = [];
        if ($groupId !== null) { $sql .= ' AND m.group_id = ?'; $params[] = $groupId; }
        foreach (rows($this->db, $sql . ' ORDER BY r.id', $params) as $request) {
            $before = [$this->participantCount($request['id']), $this->reservedCount($request['id'])];
            $this->promoteReserved($request['id']);
            if ($before !== [$this->participantCount($request['id']), $this->reservedCount($request['id'])]) {
                $current = $this->requestRow($request['id']);
                notify_user($this->db, $current['author_id'], $current['id'], 'Обновились ответы участников', $current['title'] . ': состав изменился после перепроверки расписания. Проверьте отчёт в личном кабинете.', 'schedule-response:' . new_id());
            }
        }
    }

    /**
     * Переводит первого подходящего запасного в участники, повторяя проверку роли, согласования, каталога и конфликтов.
     *
     * Читает: group_approvals, invitations, notifications, requests, user_roles, users. Изменяет: invitations, requests. Может записать уведомления и задания выбранного канала; сеть выполняет отдельный worker.
     *
     * @param string $requestId Внутренний идентификатор заявки, а не идентификатор HTTP-запроса.
     * @param ?string $actingUserId Пользователь, чьё собственное действие вызвало повышение; ему не дублируется внешняя реакция.
     * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function promoteReserved(string $requestId, ?string $actingUserId = null): void
    {
        $request = $this->requestRow($requestId);
        if ($request['lifecycle'] !== 'active' || $this->eventStarted($request)) return;
        $count = $this->participantCount($requestId);
        $queue = rows($this->db, "SELECT i.*, u.active, u.directory_enabled, a.decision FROM invitations i JOIN users u ON u.id = i.user_id JOIN group_approvals a ON a.request_id = i.request_id AND a.group_id = i.group_id WHERE i.request_id = ? AND i.response = 'reserved' ORDER BY i.reserved_at, i.id", [$requestId]);
        foreach ($queue as $item) {
            if ($this->eventStarted($request)) break;
            if ($request['participant_limit'] !== null && $count >= (int)$request['participant_limit']) break;
            $student = row($this->db, "SELECT role FROM user_roles WHERE user_id = ? AND role = 'student'", [$item['user_id']]);
            $conflict = row($this->db, "SELECT i.id FROM invitations i JOIN requests r ON r.id = i.request_id WHERE i.user_id = ? AND i.response = 'accepted' AND r.lifecycle = 'active' AND r.id <> ? AND r.starts_at < ? AND r.ends_at > ? LIMIT 1", [$item['user_id'], $requestId, $request['ends_at'], $request['starts_at']]);
            if (!(bool)$item['active'] || !(bool)$item['directory_enabled'] || !$student || $item['decision'] !== 'approved' || $conflict) {
                $this->cancelReservationNotices($item['id']);
                execute_sql($this->db, "UPDATE invitations SET response = 'declined', reserved_at = NULL WHERE id = ?", [$item['id']]);
                notify_user($this->db, $item['user_id'], $requestId, 'Резерв больше недоступен', $request['title'] . ': проверьте свои мероприятия и приглашения.', 'reservation-unavailable:' . $item['id']);
                continue;
            }
            if ($request['audience'] === 'free') {
                $calendar = schedule_student_availability($this->db, $item['user_id'], $request['starts_at'], $request['ends_at'], ($request['workflow'] ?? 'approval') !== 'direct');
                // Временно неизвестное расписание при редактировании не лишает студента позиции в резерве.
                if ($calendar['status'] !== 'free') continue;
            }
            $this->cancelReservationNotices($item['id']);
            execute_sql($this->db, "UPDATE invitations SET response = 'accepted', reserved_at = NULL WHERE id = ?", [$item['id']]);
            $count++;
            $this->declineConflictingInvitations($item['user_id'], $request);
            notify_user($this->db, $item['user_id'], $requestId, 'Место освободилось', $request['title'] . ': ваше участие автоматически подтверждено из резерва.', 'reservation-promoted:' . $item['id'], ['kind' => 'invitation', 'id' => $item['id']], $item['user_id'] !== $actingUserId);
        }
        if ($request['participant_limit'] !== null && $count >= (int)$request['participant_limit']) notify_request_full($this->db, $request);
        if ($request['participant_limit'] === null || $count >= (int)$request['participant_limit']) execute_sql($this->db, 'UPDATE requests SET needs_refill = 0 WHERE id = ?', [$requestId]);
        if ($request['participant_limit'] === null || $count < (int)$request['participant_limit']) {
            foreach (['max_outbox', 'email_outbox'] as $table) {
                execute_sql($this->db, "UPDATE $table o JOIN notifications n ON n.id = o.notification_id SET o.state = 'cancelled', o.last_error = 'CAPACITY_REOPENED' WHERE o.state = 'pending' AND n.request_id = ? AND (n.event_key = ? OR n.event_key LIKE ?)", [$requestId, 'full:' . $requestId, 'full:' . $requestId . ':%']);
            }
        }
    }
}
