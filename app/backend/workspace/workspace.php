<?php
declare(strict_types=1);

/** Часть сервиса рабочего пространства: Workspace. Использует db/viewer основного WorkspaceService. */
trait WorkspaceWorkspace
{
    /**
     * Собирает рабочий кабинет текущего пользователя с ограниченными справочниками, заявками, согласованиями и приглашениями.
     *
     * Читает: group_approvals, invitations, requests, study_groups, users.
     *
     * @return array viewer/max/notificationDelivery/groups/users/requests/approvals/invitations/schedule/notifications/mode.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function workspace(): array
    {
        $users = [];
        if (in_array('admin', $this->viewer['roles'], true)) {
            $users = array_map(fn($u) => user_view($this->db, $u), rows($this->db, 'SELECT id, name, email, active FROM users ORDER BY name'));
        }
        $approvals = rows($this->db, "SELECT a.* FROM group_approvals a JOIN study_groups g ON g.id=a.group_id JOIN requests r ON r.id=a.request_id WHERE r.workflow='approval' AND COALESCE(g.curator_id,g.leader_id)=?", [$this->viewer['id']]);
        return [
            'viewer' => $this->viewer, 'max' => max_status($this->db, $this->viewer['id']), 'notificationDelivery' => notification_status($this->db, $this->viewer['id']), 'groups' => $this->groups(), 'users' => $users,
            'requests' => array_map(fn($r) => $this->requestView($r), rows($this->db, 'SELECT * FROM requests WHERE author_id = ? ORDER BY created_at DESC, id', [$this->viewer['id']])),
            'approvals' => array_map(fn($a) => $this->approvalView($a), $approvals),
            'invitations' => array_map(fn($i) => $this->invitationView($i), rows($this->db, 'SELECT * FROM invitations WHERE user_id = ? ORDER BY id', [$this->viewer['id']])),
            'schedule' => schedule_status($this->db),
            'notifications' => notification_views($this->db, $this->viewer['id']), 'mode' => 'http',
        ];
    }

    /**
     * Возвращает подробности заявки в объёме прав автора либо безопасное представление для участника и ответственного.
     *
     * Читает: group_approvals, invitations, study_groups, users.
     *
     * @param string $id Идентификатор заявки или предмета операции, выбранный маршрутом API.
     * @return array Разрешённые по роли данные заявки; для автора включает request_report(), для участника только личный контекст.
     * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function detail(string $id): array
    {
        return analytics_read($this->db, function () use ($id): array {
            $r = $this->requestRow($id);
            $own = $r['author_id'] === $this->viewer['id'];
            $representative = ($r['workflow'] ?? 'approval') === 'direct' ? null : row($this->db, 'SELECT a.id FROM group_approvals a JOIN study_groups g ON g.id = a.group_id WHERE a.request_id = ? AND COALESCE(g.curator_id, g.leader_id) = ?', [$id, $this->viewer['id']]);
            $invited = row($this->db, 'SELECT id FROM invitations WHERE request_id = ? AND user_id = ?', [$id, $this->viewer['id']]);
            if (!$own && !$representative && !$invited) problem(404, 'NOT_FOUND', 'Заявка не найдена.');
            if ($own) return request_report($this, $r);
            return [
                'request' => $this->requestView($r),
                'author' => row($this->db, 'SELECT name FROM users WHERE id = ?', [$r['author_id']])['name'],
                'approvals' => [], 'responses' => [],
            ];
        });
    }
}
