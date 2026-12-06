<?php
declare(strict_types=1);

/** Часть сервиса рабочего пространства: Catalogue. Использует db/viewer основного WorkspaceService. */
trait WorkspaceCatalogue
{
    /**
     * Возвращает доступный пользователю каталог групп; черновики видны авторам, но не участвуют в назначении.
     *
     * Читает: invitations, study_groups.
     *
     * @return list<array> Карточки групп id/name/faculty/curatorId/leaderId/status в пределах видимости.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function groups(): array
    {
        // Авторы видят и черновики, чтобы понимать причину недоступности группы.
        // Назначение в заявки и подбор отдельно допускают только active.
        $admin = in_array('admin', $this->viewer['roles'], true);
        $teacher = in_array('teacher', $this->viewer['roles'], true);
        $sql = 'SELECT DISTINCT g.* FROM study_groups g';
        $params = [];
        if (!$admin && !$teacher) {
            $sql .= " WHERE g.status = 'active'";
            $sql .= ' AND (g.id = ? OR g.curator_id = ? OR (g.curator_id IS NULL AND g.leader_id = ?) OR g.id IN (SELECT group_id FROM invitations WHERE user_id = ?))';
            $params = [$this->viewer['groupId'], $this->viewer['id'], $this->viewer['id'], $this->viewer['id']];
        }
        return array_map(fn($g) => [
            'id' => $g['id'], 'name' => $g['name'], 'faculty' => $g['faculty'],
            'curatorId' => $g['curator_id'], 'leaderId' => $g['leader_id'], 'status' => $g['status'],
        ], rows($this->db, $sql . ' ORDER BY g.name', $params));
    }

    /**
     * Читает сырую запись заявки либо возвращает единообразную ошибку отсутствия.
     *
     * Читает: requests.
     *
     * @param string $id Идентификатор заявки или предмета операции, выбранный маршрутом API.
     * @return array Сырая строка requests; отсутствие приводит к 404, а не к null.
     * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function requestRow(string $id): array
    {
        $request = row($this->db, 'SELECT * FROM requests WHERE id = ?', [$id]);
        if (!$request) problem(404, 'NOT_FOUND', 'Заявка не найдена.');
        return $request;
    }

    /**
     * Считает только подтверждённых участников заявки, не включая резерв.
     *
     * Читает: invitations.
     *
     * @param string $id Идентификатор заявки или предмета операции, выбранный маршрутом API.
     * @return int Количество приглашений response=accepted; резерв и отказы не включаются.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function participantCount(string $id): int
    {
        return (int)row($this->db, "SELECT COUNT(*) AS n FROM invitations WHERE request_id = ? AND response = 'accepted'", [$id])['n'];
    }

    /**
     * Считает ожидающих в резерве заявки отдельно от подтверждённого состава.
     *
     * Читает: invitations.
     *
     * @param string $id Идентификатор заявки или предмета операции, выбранный маршрутом API.
     * @return int Целочисленный счётчик результата.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function reservedCount(string $id): int
    {
        return (int)row($this->db, "SELECT COUNT(*) AS n FROM invitations WHERE request_id = ? AND response = 'reserved'", [$id])['n'];
    }

    /**
     * Выбирает одного ответственного группы: куратора, а при его отсутствии старосту.
     *
     * Читает: study_groups.
     *
     * @param string $groupId Идентификатор существующей учебной группы.
     * @return ?string Строка результата либо null, если применимого значения нет.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function responsible(string $groupId): ?string
    {
        $group = row($this->db, 'SELECT curator_id, leader_id FROM study_groups WHERE id = ?', [$groupId]);
        return $group ? ($group['curator_id'] ?? $group['leader_id']) : null;
    }

    /**
     * Сравнивает конец мероприятия с текущим UTC-временем для запрета просроченных действий.
     *
     * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
     *
     * @param array $request Запись requests из БД: id, author_id, lifecycle, starts_at, ends_at, participant_limit и содержимое заявки.
     * @return bool true означает успешную проверку/обработку; false — отсутствие разрешённого результата.
     */
    public function eventEnded(array $request): bool
    {
        return strtotime($request['ends_at'] . ' UTC') <= time();
    }

    /**
     * Фиксирует границу начала мероприятия, после которой запись, резерв и отмена участия закрыты.
     *
     * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
     *
     * @param array $request Запись requests из БД: id, author_id, lifecycle, starts_at, ends_at, participant_limit и содержимое заявки.
     * @return bool true означает успешную проверку/обработку; false — отсутствие разрешённого результата.
     */
    public function eventStarted(array $request): bool
    {
        return strtotime($request['starts_at'] . ' UTC') <= time();
    }
}
