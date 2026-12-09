<?php
declare(strict_types=1);

/** Собственные синтетические данные direct-тестов; вызывающий код держит одну rollback-транзакцию. */
function direct_test_fixture(PDO $db): array
{
    $prefix = 'direct-' . bin2hex(random_bytes(4));
    $ids = [];
    foreach (['author', 'a', 'b', 'c', 'inactive', 'disabled', 'nonstudent', 'outsider', 'leader'] as $name) {
        $ids[$name] = $prefix . '-' . $name;
        execute_sql($db, "INSERT INTO users(id,name,email,password_hash,active,directory_enabled) VALUES(?,?,?,'not-a-login',?,?)",
            [$ids[$name], '[ТЕСТ] ' . $name, $ids[$name] . '@example.test', (int)($name !== 'inactive'), (int)($name !== 'disabled')]);
        $role = $name === 'author' ? 'teacher' : ($name === 'nonstudent' ? 'teacher' : 'student');
        execute_sql($db, 'INSERT INTO user_roles(user_id,role) VALUES(?,?)', [$ids[$name], $role]);
    }
    execute_sql($db, "INSERT INTO user_roles(user_id,role) VALUES(?,'admin'),(?,'leader')", [$ids['author'], $ids['leader']]);
    foreach (['group', 'empty', 'outside', 'legacy'] as $name) {
        $ids[$name] = $prefix . '-' . $name;
        execute_sql($db, "INSERT INTO study_groups(id,name,status) VALUES(?,?,'draft')", [$ids[$name], '[ТЕСТ] ' . $ids[$name]]);
    }
    foreach (['a', 'b', 'c', 'inactive', 'disabled', 'nonstudent'] as $name) {
        execute_sql($db, 'INSERT INTO group_memberships(user_id,group_id) VALUES(?,?)', [$ids[$name], $ids['group']]);
    }
    execute_sql($db, 'INSERT INTO group_memberships(user_id,group_id) VALUES(?,?),(?,?)', [$ids['outsider'], $ids['outside'], $ids['leader'], $ids['legacy']]);
    execute_sql($db, "UPDATE study_groups SET status='active',leader_id=? WHERE id=?", [$ids['leader'], $ids['legacy']]);
    return $ids;
}

/** @return WorkspaceService Свежая серверная проекция; не использует browser/session или внешнюю идентификацию. */
function direct_test_service(PDO $db, string $id): WorkspaceService
{
    $resolver = static fn(PDO $connection): array => user_view($connection, row($connection, 'SELECT * FROM users WHERE id=?', [$id]));
    return new WorkspaceService($db, $resolver($db), $resolver);
}

/** @return array Валидная будущая синтетическая заявка с одним местом; groupIds можно дублировать для проверки нормализации. */
function direct_test_input(string $group): array
{
    return ['title' => '[ТЕСТ] Прямое приглашение', 'description' => 'Без реальных студентов и рассылок.', 'type' => 'event',
        'location' => 'Тестовая аудитория', 'startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 172800),
        'endsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 176400), 'audience' => 'selected', 'groupIds' => [$group, $group], 'limit' => 1];
}

/** @return void Подтверждённый all-day-off синтетический календарь; отсутствие календаря тестируется до вызова. */
function direct_test_calendar(PDO $db, array $ids): void
{
    $settings = ['revision' => 1, 'timezone' => 'UTC', 'weekMode' => 'single', 'anchorDate' => null, 'anchorType' => null,
        'bells' => [['period' => 1, 'start' => '08:00', 'end' => '09:00']]];
    execute_sql($db, 'INSERT INTO schedule_settings(id,revision,settings_json) VALUES(1,1,?) ON DUPLICATE KEY UPDATE settings_json=VALUES(settings_json)', [json_encode($settings)]);
    $days = [];
    for ($weekday = 1; $weekday <= 7; ++$weekday) $days[] = ['weekday' => $weekday, 'known' => true, 'dayOff' => ['numerator' => true, 'denominator' => true], 'lessons' => []];
    $document = ['revision' => 1, 'status' => 'published', 'validFrom' => gmdate('Y-m-d', time() - 86400),
        'validTo' => gmdate('Y-m-d', time() + 90 * 86400), 'days' => $days, 'datedLessons' => [], 'reviewNotes' => [], 'reviewConfirmed' => true];
    execute_sql($db, "INSERT INTO group_schedules(group_id,revision,status,valid_from,valid_to,document_json,updated_by) VALUES(?,1,'published',?,?,?,?)",
        [$ids['group'], $document['validFrom'], $document['validTo'], json_encode($document), $ids['author']]);
}
