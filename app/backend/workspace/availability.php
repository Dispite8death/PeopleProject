<?php
declare(strict_types=1);

/** Часть сервиса рабочего пространства: Availability. Использует db/viewer основного WorkspaceService. */
trait WorkspaceAvailability
{
    /**
     * Даёт автору предварительную выборку свободных групп и студентов с учётом расписания и уже принятых участий.
     *
     * Читает: group_memberships, invitations, requests, user_roles, users.
     *
     * @param array $input Объект startsAt/endsAt; допустим интервал до 31 суток.
     * @return array{groups:array,eligibleGroupIds:array,hasKnownSchedule:bool} По каждой активной группе: groupId/name/status/reason/availableStudents/totalStudents; неизвестное расписание не считается свободным.
     * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function availability(array $input): array
    {
        if (!array_intersect(['teacher', 'admin'], $this->viewer['roles'])) problem(403, 'FORBIDDEN', 'Подбор доступен преподавателю или администратору.');
        reject_unknown_fields($input, ['startsAt', 'endsAt']);
        $start = utc_date($input, 'startsAt');
        $end = utc_date($input, 'endsAt');
        if ($end <= $start || strtotime($end . ' UTC') - strtotime($start . ' UTC') > 31 * 86400) {
            problem(422, 'VALIDATION_ERROR', 'Для подбора выберите интервал от одной секунды до 31 суток.', ['endsAt' => 'Конец должен быть позже начала, не более чем на 31 сутки.']);
        }
        return analytics_read($this->db, function () use ($start, $end): array {
            $groups = [];
            $eligible = [];
            $known = false;
            foreach ($this->groups() as $group) {
                if ($group['status'] !== 'active') continue;
                $calendar = schedule_availability($this->db, $group['id'], $start, $end);
                $students = rows($this->db, "SELECT u.id FROM users u JOIN group_memberships m ON m.user_id = u.id JOIN user_roles ur ON ur.user_id = u.id AND ur.role = 'student' WHERE m.group_id = ? AND u.active = 1 AND u.directory_enabled = 1", [$group['id']]);
                $available = 0;
                if ($calendar['status'] !== 'unknown') $known = true;
                if ($calendar['status'] === 'free') foreach ($students as $student) {
                    $conflict = row($this->db, "SELECT i.id FROM invitations i JOIN requests r ON r.id = i.request_id WHERE i.user_id = ? AND i.response = 'accepted' AND r.lifecycle = 'active' AND r.starts_at < ? AND r.ends_at > ? LIMIT 1", [$student['id'], $end, $start]);
                    if (!$conflict) $available++;
                }
                if ($calendar['status'] === 'free' && $available > 0) $eligible[] = $group['id'];
                $groups[] = ['groupId' => $group['id'], 'name' => $group['name'], 'status' => $calendar['status'],
                    'reason' => $calendar['status'] === 'free' && !$available ? 'Занятий нет, но свободных активных студентов сейчас нет.' : $calendar['reason'],
                    'availableStudents' => $available, 'totalStudents' => count($students)];
            }
            return ['groups' => $groups, 'eligibleGroupIds' => $eligible, 'hasKnownSchedule' => $known];
        });
    }

    /**
     * Повторно проверяет расписание перед записью или повышением студента для заявки с автоматическим подбором.
     *
     * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
     *
     * @param array $request Запись requests из БД: id, author_id, lifecycle, starts_at, ends_at, participant_limit и содержимое заявки.
     * @param string $userId Внутренний идентификатор пользователя платформы, не MAX-id и не внешний логин.
     * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
     * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
     */
    private function requireFreeStudent(array $request, string $userId): void
    {
        if ($request['audience'] !== 'free') return;
        $calendar = schedule_student_availability($this->db, $userId, $request['starts_at'], $request['ends_at'], ($request['workflow'] ?? 'approval') !== 'direct');
        if ($calendar['status'] !== 'free') problem(409, $calendar['status'] === 'busy' ? 'SCHEDULE_CONFLICT' : 'SCHEDULE_UNAVAILABLE', $calendar['reason']);
    }
}
