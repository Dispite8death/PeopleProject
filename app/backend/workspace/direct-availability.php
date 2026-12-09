<?php
declare(strict_types=1);

/** Подбор direct-групп по реальному составу источника и расписанию, независимо от прежнего согласования. */
trait WorkspaceDirectAvailability
{
    /**
     * Пересекает подтверждённый сервером каталог с существующими группами и активным student-составом.
     * @param list<string> $catalogueGroupIds Внутренние IDs из read-only source mapping, не произвольный ввод клиента.
     * @return list<string> Группы хотя бы с одним active+directory_enabled пользователем с ролью student.
     * @throws LogicException При ошибочном серверном списке. Только SELECT; старост/кураторов/status не читает.
     */
    public function directGroupIds(array $catalogueGroupIds): array
    {
        if (!array_is_list($catalogueGroupIds) || count($catalogueGroupIds) > 5000) throw new LogicException('Invalid direct catalogue scope.');
        foreach ($catalogueGroupIds as $id) {
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $id)) throw new LogicException('Invalid direct catalogue identifier.');
        }
        $ids = array_values(array_unique($catalogueGroupIds));
        if (!$ids) return [];
        $marks = implode(',', array_fill(0, count($ids), '?'));
        return array_column(rows($this->db, "SELECT DISTINCT g.id FROM study_groups g JOIN group_memberships m ON m.group_id=g.id
            JOIN users u ON u.id=m.user_id JOIN user_roles ur ON ur.user_id=u.id AND ur.role='student'
            WHERE g.id IN ($marks) AND u.active=1 AND u.directory_enabled=1 ORDER BY g.id", $ids), 'id');
    }

    /**
     * Даёт аналог legacy availability для direct-каталога, в том числе групп draft без ответственных.
     * @param array $input startsAt/endsAt: ISO8601 с offset, интервал не более31суток; null запрещён.
     * @param list<string> $catalogueGroupIds Серверный allowlist источника.
     * @return array groups/eligibleGroupIds/hasKnownSchedule; неизвестное расписание остаётся unknown.
     * @throws ApiProblem При правах/интервале. Читает расписания/состав/пересекающиеся принятые участия; ничего не пишет.
     */
    public function availabilityDirect(array $input, array $catalogueGroupIds): array
    {
        if (!array_intersect(['teacher', 'admin'], $this->viewer['roles'])) problem(403, 'FORBIDDEN', 'Подбор доступен преподавателю или администратору.');
        reject_unknown_fields($input, ['startsAt', 'endsAt']);
        $start = utc_date($input, 'startsAt');
        $end = utc_date($input, 'endsAt');
        if ($end <= $start || strtotime($end . ' UTC') - strtotime($start . ' UTC') > 31 * 86400) {
            problem(422, 'VALIDATION_ERROR', 'Для подбора выберите интервал от одной секунды до31суток.');
        }
        return analytics_read($this->db, function () use ($start, $end, $catalogueGroupIds): array {
            $groups = [];
            $eligible = [];
            $known = false;
            foreach ($this->directGroupIds($catalogueGroupIds) as $id) {
                $calendar = schedule_availability($this->db, $id, $start, $end, false);
                $students = $this->groupInvitationStudents($id);
                $available = 0;
                if ($calendar['status'] !== 'unknown') $known = true;
                if ($calendar['status'] === 'free') foreach ($students as $student) {
                    if ($this->studentInvitationEligible(['id' => '', 'audience' => 'free', 'workflow' => 'direct', 'starts_at' => $start, 'ends_at' => $end], $student['id'])) ++$available;
                }
                if ($calendar['status'] === 'free' && $available > 0) $eligible[] = $id;
                $group = row($this->db, 'SELECT name FROM study_groups WHERE id=?', [$id]);
                $groups[] = ['groupId' => $id, 'name' => $group['name'], 'status' => $calendar['status'],
                    'reason' => $calendar['status'] === 'free' && !$available ? 'Свободных активных студентов сейчас нет.' : $calendar['reason'],
                    'availableStudents' => $available, 'totalStudents' => count($students)];
            }
            return ['groups' => $groups, 'eligibleGroupIds' => $eligible, 'hasKnownSchedule' => $known];
        });
    }
}
