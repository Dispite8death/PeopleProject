<?php
declare(strict_types=1);

/** Прямые приглашения целевого ЛК: ответственные групп не участвуют, legacy create() остаётся отдельным. */
trait WorkspaceDirectCreation
{
    /**
     * Создаёт direct-заявку и немедленно личные приглашения активным студентам выбранного состава.
     * @param array $input title/description/type/location?/startsAt/endsAt/audience/groupIds?/limit; workflow/authorId запрещены.
     * @param list<string> $catalogueGroupIds Серверный allowlist внутренних групп подтверждённого источника, не поле HTTP.
     * @return array requestView с workflow=direct. Одной транзакцией пишет requests/реестр групп/invitations/очередь уведомлений.
     * @throws LogicException Если вызывающий код не держит общую command-транзакцию/блокировку.
     * @throws ApiProblem При отсутствии прав, будущего интервала, состава/подтверждённого расписания.
     */
    public function createDirect(array $input, array $catalogueGroupIds): array
    {
        if (!$this->db->inTransaction()) throw new LogicException('Direct creation requires command transaction.');
        if (!array_intersect(['teacher', 'admin'], $this->viewer['roles'])) problem(403, 'FORBIDDEN', 'Создание заявки доступно преподавателю или администратору.');
        $fields = $this->directRequestFields($input);
        $groupIds = $this->directSelection($input, $fields, $catalogueGroupIds);
        $id = new_id();
        execute_sql($this->db, "INSERT INTO requests (id,author_id,title,description,type,location,starts_at,ends_at,audience,participant_limit,workflow)
            VALUES (?,?,?,?,?,?,?,?,?,?,'direct')", [$id, $this->viewer['id'], $fields['title'], $fields['description'], $fields['type'],
            $fields['location'], $fields['startsAt'], $fields['endsAt'], $fields['audience'], $fields['limit']]);
        $request = $this->requestRow($id);
        foreach ($groupIds as $groupId) {
            execute_sql($this->db, "INSERT INTO group_approvals (id,request_id,group_id,decision,decided_by,decided_role,decided_at)
                VALUES (?,?,?,'approved',NULL,NULL,NULL)", [new_id(), $id, $groupId]);
            $this->issueGroupInvitations($request, $groupId);
        }
        return $this->requestView($request);
    }

    /**
     * Проверяет содержимое прямой заявки; отсутствие location допустимо, limit обязан присутствовать (null — без ограничения).
     * @param array $input Только документированные поля формы; время ISO8601 с явным offset.
     * @return array Нормализованные поля, время UTC для БД; не выполняет SQL/HTTP.
     * @throws ApiProblem 422 при неизвестных полях, неверных значениях или уже начавшемся интервале.
     */
    private function directRequestFields(array $input): array
    {
        reject_unknown_fields($input, ['title', 'description', 'type', 'location', 'startsAt', 'endsAt', 'audience', 'groupIds', 'limit']);
        $fields = ['title' => text_field($input, 'title', 160), 'description' => text_field($input, 'description', 5000),
            'location' => text_field($input, 'location', 255, false), 'type' => $input['type'] ?? null,
            'audience' => $input['audience'] ?? null, 'startsAt' => utc_date($input, 'startsAt'),
            'endsAt' => utc_date($input, 'endsAt'), 'limit' => limit_field($input)];
        if (!in_array($fields['type'], ['help', 'event'], true) || !in_array($fields['audience'], ['selected', 'all', 'free'], true)) {
            problem(422, 'VALIDATION_ERROR', 'Неизвестный тип или аудитория.');
        }
        if ($fields['endsAt'] <= $fields['startsAt']) problem(422, 'VALIDATION_ERROR', 'Конец должен быть позже начала.');
        if (strtotime($fields['startsAt'] . ' UTC') <= time()) problem(422, 'VALIDATION_ERROR', 'Приглашать студентов можно только на будущий интервал.', ['startsAt' => 'Выберите будущее время.']);
        return $fields;
    }

    /**
     * Вычисляет аудиторию только внутри серверного каталога, без требования старосты/куратора/status=active.
     * @param array $input selected.groupIds; для all/free список вычисляет сервер.
     * @param array $fields Проверенные UTC-даты/аудитория. @param list<string> $catalogue Серверные внутренние group IDs.
     * @return list<string> Непустые уникальные группы с допустимым студенческим составом.
     * @throws ApiProblem 422/409/503; отсутствие расписания никогда не означает свободность.
     */
    private function directSelection(array $input, array $fields, array $catalogue): array
    {
        $available = $this->directGroupIds($catalogue);
        if ($fields['audience'] === 'free') {
            $selection = $this->availabilityDirect(['startsAt' => str_replace(' ', 'T', $fields['startsAt']) . 'Z',
                'endsAt' => str_replace(' ', 'T', $fields['endsAt']) . 'Z'], $catalogue);
            if (!$selection['hasKnownSchedule']) problem(503, 'SCHEDULE_UNAVAILABLE', 'На выбранный интервал нет проверенных расписаний групп.');
            if (!$selection['eligibleGroupIds']) problem(409, 'NO_FREE_GROUPS', 'В выбранное время нет групп со свободными студентами.');
            return $selection['eligibleGroupIds'];
        }
        $selected = $fields['audience'] === 'all' ? $available : ($input['groupIds'] ?? []);
        if (!is_array($selected) || !array_is_list($selected) || !$selected) problem(422, 'VALIDATION_ERROR', 'Выберите группы с активными студентами.', ['groupIds' => 'Нужна хотя бы одна группа.']);
        foreach ($selected as $id) {
            if (!is_string($id) || !in_array($id, $available, true)) problem(422, 'VALIDATION_ERROR', 'Группа отсутствует в доступном составе источника.');
        }
        return array_values(array_unique($selected));
    }
}
