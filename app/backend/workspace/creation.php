<?php
declare(strict_types=1);

/** Часть сервиса рабочего пространства: Creation. Использует db/viewer основного WorkspaceService. */
trait WorkspaceCreation
{
    /**
     * Создаёт заявку от текущего доверенного автора и запросы согласования только действующим выбранным группам.
     *
     * Изменяет: group_approvals, requests. Может записать уведомления и задания выбранного канала; сеть выполняет отдельный worker.
     *
     * @param array $input Объект {title:string(1..160),description:string(1..5000),type:help|event,location?:string(0..255),startsAt:string,endsAt:string,audience:selected|all|free,groupIds?:list<string>,limit:int|null}. Даты ISO 8601 с секундами и Z/offset; endsAt позже startsAt. groupIds обязателен для selected, для all/free вычисляется сервером. limit: ключ обязателен; null = без ограничения, целое 1..2147483647 = предел; 0 и пустая строка запрещены. authorId не принимается; автор из доверенного viewer.
     * @return array Созданная заявка в формате requestView(); согласования сохранены той же транзакцией.
     * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function create(array $input): array
    {
        if (!array_intersect(['teacher', 'admin'], $this->viewer['roles'])) problem(403, 'FORBIDDEN', 'Создание заявки доступно преподавателю или администратору.');
        $title = text_field($input, 'title', 160);
        $description = text_field($input, 'description', 5000);
        $location = text_field($input, 'location', 255, false);
        $type = $input['type'] ?? null;
        $audience = $input['audience'] ?? null;
        if (!in_array($type, ['help', 'event'], true) || !in_array($audience, ['selected', 'all', 'free'], true)) {
            problem(422, 'VALIDATION_ERROR', 'Неизвестный тип или аудитория.');
        }
        $startsAt = utc_date($input, 'startsAt');
        $endsAt = utc_date($input, 'endsAt');
        if ($endsAt <= $startsAt) problem(422, 'VALIDATION_ERROR', 'Конец должен быть позже начала.', ['endsAt' => 'Измените время.']);
        $limit = limit_field($input);
        $available = array_column(array_filter($this->groups(), fn($group) => $group['status'] === 'active'), 'id');
        if ($audience === 'free') {
            if (strtotime($startsAt . ' UTC') <= time()) problem(422, 'VALIDATION_ERROR', 'Для автоматического подбора начало должно быть в будущем.', ['startsAt' => 'Выберите будущее время.']);
            $selection = $this->availability(['startsAt' => str_replace(' ', 'T', $startsAt) . 'Z', 'endsAt' => str_replace(' ', 'T', $endsAt) . 'Z']);
            if (!$selection['hasKnownSchedule']) problem(503, 'SCHEDULE_UNAVAILABLE', 'На выбранный интервал нет проверенных расписаний активных групп.');
            $groupIds = $selection['eligibleGroupIds'];
            if (!$groupIds) problem(409, 'NO_FREE_GROUPS', 'В выбранное время нет групп со свободными студентами.');
        } else {
            $groupIds = $audience === 'all' ? $available : ($input['groupIds'] ?? []);
        }
        if (!is_array($groupIds) || !array_is_list($groupIds) || !$groupIds) problem(422, 'VALIDATION_ERROR', 'Выберите группы.', ['groupIds' => 'Нужна хотя бы одна группа.']);
        foreach ($groupIds as $groupId) {
            if (!is_string($groupId) || !in_array($groupId, $available, true)) problem(422, 'VALIDATION_ERROR', 'Недоступная группа.');
        }
        $id = new_id();
        execute_sql($this->db, 'INSERT INTO requests (id, author_id, title, description, type, location, starts_at, ends_at, audience, participant_limit) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $id, $this->viewer['id'], $title, $description, $type, $location, $startsAt, $endsAt, $audience, $limit,
        ]);
        foreach (array_unique($groupIds) as $groupId) {
            $approvalId = new_id();
            execute_sql($this->db, 'INSERT INTO group_approvals (id, request_id, group_id) VALUES (?, ?, ?)', [$approvalId, $id, $groupId]);
            $responsible = $this->responsible($groupId);
            if ($responsible) notify_user($this->db, $responsible, $id, 'Требуется согласование', $title, 'approval:' . $id . ':' . $groupId, ['kind' => 'approval', 'id' => $approvalId]);
        }
        return $this->requestView($this->requestRow($id));
    }
}
