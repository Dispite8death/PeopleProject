<?php
declare(strict_types=1);

/** Часть сервиса рабочего пространства: Views. Использует db/viewer основного WorkspaceService. */
trait WorkspaceViews
{
    /**
     * Преобразует запись заявки в DTO кабинета со счётчиками групп, участников, резерва и разрешённых действий.
     *
     * Читает: group_approvals.
     *
     * @param array $r Запись requests из БД: id, author_id, lifecycle, starts_at, ends_at, participant_limit и содержимое заявки.
     * @return array DTO заявки с автором, содержимым, временем, группами, статусами, счётчиками, резервом и allowedActions.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function requestView(array $r): array
    {
        $approvals = rows($this->db, 'SELECT group_id, decision FROM group_approvals WHERE request_id = ? ORDER BY group_id', [$r['id']]);
        $count = $this->participantCount($r['id']);
        $limit = $r['participant_limit'] === null ? null : (int)$r['participant_limit'];
        $approved = count(array_filter($approvals, fn($a) => $a['decision'] === 'approved'));
        $groupDecisionCounts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
        foreach ($approvals as $approval) $groupDecisionCounts[$approval['decision']]++;
        $recruitment = $limit !== null && $count >= $limit ? 'full'
            : ((bool)$r['needs_refill'] ? 'refill' : ($approved ? 'open' : 'awaiting_approvals'));
        $own = $r['author_id'] === $this->viewer['id'];
        return [
            'id' => $r['id'], 'authorId' => $r['author_id'], 'workflow' => $r['workflow'] ?? 'approval',
            'title' => $r['title'], 'description' => $r['description'],
            'type' => $r['type'], 'location' => $r['location'],
            'startsAt' => str_replace(' ', 'T', $r['starts_at']) . 'Z',
            'endsAt' => str_replace(' ', 'T', $r['ends_at']) . 'Z',
            'audience' => $r['audience'], 'groupIds' => array_column($approvals, 'group_id'),
            'limit' => $limit, 'lifecycle' => $r['lifecycle'], 'recruitment' => $recruitment,
            'status' => $r['lifecycle'] === 'active' ? $recruitment : $r['lifecycle'],
            'participantCount' => $count, 'reservedCount' => $this->reservedCount($r['id']), 'approvalsCount' => $approved,
            'groupsCount' => count($approvals), 'needsRefill' => (bool)$r['needs_refill'],
            'groupDecisionCounts' => $groupDecisionCounts,
            'allowedActions' => $own && $r['lifecycle'] === 'active' ? ['edit', 'cancel', 'complete'] : [],
        ];
    }

    /**
     * Готовит согласование группы с актуальными действиями ответственного и объяснением ограничений расписания.
     *
     * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
     *
     * @param array $a Запись group_approvals с request_id/group_id/decision/decided_by.
     * @return array id/requestId/groupId/decision/decidedBy/request/allowedActions/scheduleAvailability.
     */
    public function approvalView(array $a): array
    {
        $r = $this->requestRow($a['request_id']);
        $allowed = ($r['workflow'] ?? 'approval') !== 'direct' && $this->responsible($a['group_id']) === $this->viewer['id']
            && (bool)array_intersect(['curator', 'leader'], $this->viewer['roles'])
            && $a['decision'] === 'pending' && $r['lifecycle'] === 'active' && !$this->eventEnded($r);
        $calendar = ($r['workflow'] ?? 'approval') !== 'direct' && $r['audience'] === 'free' && $a['decision'] === 'pending'
            ? schedule_availability($this->db, $a['group_id'], $r['starts_at'], $r['ends_at']) : null;
        $actions = $allowed ? ['approve', 'reject'] : [];
        if ($this->eventStarted($r) || ($calendar !== null && $calendar['status'] !== 'free')) $actions = array_values(array_diff($actions, ['approve']));
        return [
            'id' => $a['id'], 'requestId' => $a['request_id'], 'groupId' => $a['group_id'],
            'decision' => $a['decision'], 'decidedBy' => $a['decided_by'],
            'request' => $this->requestView($r), 'allowedActions' => $actions, 'scheduleAvailability' => $calendar,
        ];
    }

    /**
     * Готовит собственное приглашение студента, позицию резерва и только допустимые сейчас кнопки.
     *
     * Читает: group_approvals, invitations.
     *
     * @param array $i Запись invitations с request_id/user_id/group_id/response/reserved_at.
     * @return array id/requestId/userId/groupId/response/state/reservationPosition/reservedAt/request/allowedActions/scheduleAvailability.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function invitationView(array $i): array
    {
        $request = $this->requestRow($i['request_id']);
        $r = $this->requestView($request);
        $approval = row($this->db, 'SELECT decision FROM group_approvals WHERE request_id = ? AND group_id = ?', [$i['request_id'], $i['group_id']]);
        $state = $r['lifecycle'] !== 'active' ? $r['lifecycle']
            : ($i['response'] === 'pending' && $r['recruitment'] === 'full' ? 'full' : $i['response']);
        $allowed = [];
        if ($i['user_id'] === $this->viewer['id'] && in_array('student', $this->viewer['roles'], true)
            && $r['lifecycle'] === 'active' && !$this->eventEnded($request) && ($approval['decision'] ?? null) === 'approved') {
            if ($this->eventStarted($request)) {
                $allowed = $i['response'] === 'pending' ? ['decline'] : [];
            } else {
                $allowed = in_array($i['response'], ['accepted', 'reserved'], true) ? ['withdraw']
                    : ($i['response'] === 'pending' ? ($state === 'full' ? ['reserve', 'decline'] : ['accept', 'decline']) : []);
            }
        }
        $calendar = null;
        if ($request['audience'] === 'free' && $i['response'] === 'pending') {
            $calendar = schedule_student_availability($this->db, $i['user_id'], $request['starts_at'], $request['ends_at'], ($request['workflow'] ?? 'approval') !== 'direct');
            if ($calendar['status'] !== 'free') $allowed = array_values(array_diff($allowed, ['accept', 'reserve']));
        }
        $position = $i['response'] === 'reserved' ? (int)row($this->db, "SELECT COUNT(*) AS n FROM invitations WHERE request_id = ? AND response = 'reserved' AND (reserved_at < ? OR (reserved_at = ? AND id <= ?))", [$i['request_id'], $i['reserved_at'], $i['reserved_at'], $i['id']])['n'] : null;
        return [
            'id' => $i['id'], 'requestId' => $i['request_id'], 'userId' => $i['user_id'],
            'groupId' => $i['group_id'], 'response' => $i['response'], 'state' => $state,
            'reservationPosition' => $position, 'scheduleAvailability' => $calendar,
            'reservedAt' => $i['response'] === 'reserved' && $i['reserved_at'] !== null ? str_replace(' ', 'T', $i['reserved_at']) . 'Z' : null,
            'request' => $r, 'allowedActions' => $allowed,
        ];
    }
}
