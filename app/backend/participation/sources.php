<?php
declare(strict_types=1);

/** Профили участия по завершённым мероприятиям. Внутренний модуль «sources»; загружается фасадом ../participation-profiles.php. */

/**
 * Возвращает фиксированный SQL-источник профилей студентов с их текущим необязательным членством.
 *
 * Читает: group_memberships, invitations, requests, study_groups, users.
 *
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function participation_student_source(): string
{
    return " FROM users u LEFT JOIN group_memberships m ON m.user_id=u.id
        LEFT JOIN study_groups g ON g.id=m.group_id
        LEFT JOIN (SELECT i.user_id, " . participation_response_sql() . " FROM invitations i
            JOIN requests r ON r.id=i.request_id WHERE r.lifecycle='completed' GROUP BY i.user_id) s ON s.user_id=u.id";
}

/**
 * Описывает SQL-признак студента: текущая роль либо сохранённая история приглашений после её снятия.
 *
 * Читает: invitations, user_roles.
 *
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function participation_student_eligible(): string
{
    return "(EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id=u.id AND ur.role='student')
        OR EXISTS (SELECT 1 FROM invitations history WHERE history.user_id=u.id))";
}

/**
 * Возвращает SQL-источник групп с независимыми агрегатами решений и студенческих ответов.
 *
 * Читает: group_approvals, invitations, requests, study_groups.
 *
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function participation_group_source(): string
{
    return " FROM study_groups g
        LEFT JOIN (SELECT a.group_id, COUNT(*) AS decisions_total, SUM(a.decision='approved') AS approved,
            SUM(a.decision='rejected') AS rejected, SUM(a.decision='pending') AS decisions_pending
            FROM group_approvals a JOIN requests r ON r.id=a.request_id
            WHERE r.lifecycle='completed' GROUP BY a.group_id) d ON d.group_id=g.id
        LEFT JOIN (SELECT i.group_id, " . participation_response_sql() . " FROM invitations i
            JOIN requests r ON r.id=i.request_id WHERE r.lifecycle='completed' GROUP BY i.group_id) s ON s.group_id=g.id";
}
