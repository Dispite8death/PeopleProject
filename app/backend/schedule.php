<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

/** These operations use WorkspaceService::command(), including its common mutex. */
function schedule_error(string $path, string $message): never
{
    problem(422, 'VALIDATION_ERROR', 'Проверьте расписание.', [$path => $message]);
}

function schedule_object(mixed $value, string $path): array
{
    if (!is_array($value) || ($value !== [] && array_is_list($value))) schedule_error($path, 'Ожидается объект.');
    return $value;
}

function schedule_keys(array $value, array $allowed, string $path): void
{
    $unknown = array_diff(array_keys($value), $allowed);
    if ($unknown) schedule_error($path, 'Непредусмотренные поля: ' . implode(', ', array_slice($unknown, 0, 10)));
}

function schedule_list(mixed $value, string $path, int $max): array
{
    if (!is_array($value) || !array_is_list($value) || count($value) > $max) schedule_error($path, "Ожидается список: не более $max элементов.");
    return $value;
}

function schedule_bool(mixed $value, string $path): bool
{
    if (!is_bool($value)) schedule_error($path, 'Ожидается true или false.');
    return $value;
}

function schedule_int(mixed $value, string $path, int $min, int $max): int
{
    if (!is_int($value) || $value < $min || $value > $max) schedule_error($path, "Ожидается целое число от $min до $max.");
    return $value;
}

function schedule_text(mixed $value, string $path, int $max = 500, bool $nullable = false): ?string
{
    if ($nullable && $value === null) return null;
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) schedule_error($path, 'Ожидается текст.');
    $value = trim($value);
    if (mb_strlen($value) > $max || (!$nullable && $value === '')) schedule_error($path, "Укажите текст длиной до $max символов.");
    return $value === '' && $nullable ? null : $value;
}

function schedule_date(mixed $value, string $path): string
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) schedule_error($path, 'Ожидается дата YYYY-MM-DD.');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d') !== $value || $value < '2000-01-01' || $value > '2100-12-31') schedule_error($path, 'Некорректная дата; допустимы годы 2000–2100.');
    return $value;
}

function schedule_time(mixed $value, string $path): string
{
    if (!is_string($value) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $value)) schedule_error($path, 'Ожидается время HH:MM от 00:00 до 23:59.');
    return $value;
}

function schedule_default_settings(): array
{
    return ['revision' => 0, 'timezone' => 'Asia/Magadan', 'weekMode' => 'single', 'anchorDate' => null, 'anchorType' => null, 'bells' => []];
}

function schedule_settings(PDO $db): array
{
    $stored = row($db, 'SELECT revision, settings_json FROM schedule_settings WHERE id = 1');
    if (!$stored) return schedule_default_settings();
    $settings = json_decode($stored['settings_json'], true, 32, JSON_THROW_ON_ERROR);
    $settings['revision'] = (int)$stored['revision'];
    return $settings;
}

function schedule_validate_settings(array $input): array
{
    schedule_keys($input, ['revision', 'timezone', 'weekMode', 'anchorDate', 'anchorType', 'bells'], 'settings');
    $revision = schedule_int($input['revision'] ?? null, 'revision', 0, 2147483646);
    $timezone = schedule_text($input['timezone'] ?? null, 'timezone', 100);
    if (!in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) && $timezone !== 'UTC') schedule_error('timezone', 'Выберите действительный часовой пояс IANA.');
    $mode = $input['weekMode'] ?? null;
    if (!in_array($mode, ['single', 'alternating'], true)) schedule_error('weekMode', 'Выберите single или alternating.');
    $anchorDate = $input['anchorDate'] ?? null;
    $anchorType = $input['anchorType'] ?? null;
    if ($mode === 'alternating') {
        $anchorDate = schedule_date($anchorDate, 'anchorDate');
        if ((new DateTimeImmutable($anchorDate))->format('N') !== '1') schedule_error('anchorDate', 'Опорная дата должна быть понедельником.');
        if (!in_array($anchorType, ['numerator', 'denominator'], true)) schedule_error('anchorType', 'Укажите числитель или знаменатель опорной недели.');
    } elseif ($anchorDate !== null || $anchorType !== null) {
        schedule_error('anchorDate', 'При отключённом чередовании опорная дата и тип недели должны быть null.');
    }
    $bells = [];
    foreach (schedule_list($input['bells'] ?? null, 'bells', 20) as $index => $bell) {
        $path = "bells.$index";
        $bell = schedule_object($bell, $path);
        schedule_keys($bell, ['period', 'start', 'end'], $path);
        $period = schedule_int($bell['period'] ?? null, "$path.period", 1, 20);
        if (isset($bells[$period])) schedule_error("$path.period", 'Номер пары повторяется.');
        $start = schedule_time($bell['start'] ?? null, "$path.start");
        $end = schedule_time($bell['end'] ?? null, "$path.end");
        if ($end <= $start) schedule_error("$path.end", 'Окончание должно быть позже начала в тот же день.');
        foreach ($bells as $other) if ($start < $other['end'] && $end > $other['start']) schedule_error($path, 'Интервалы пар пересекаются.');
        $bells[$period] = ['period' => $period, 'start' => $start, 'end' => $end];
    }
    if (!$bells) schedule_error('bells', 'Добавьте хотя бы одну пару.');
    ksort($bells);
    $previousEnd = null;
    foreach ($bells as $bell) {
        if ($previousEnd !== null && $bell['start'] < $previousEnd) schedule_error('bells', 'Время должно возрастать вместе с номером пары.');
        $previousEnd = $bell['end'];
    }
    return ['revision' => $revision, 'timezone' => $timezone, 'weekMode' => $mode, 'anchorDate' => $anchorDate, 'anchorType' => $anchorType, 'bells' => array_values($bells)];
}

function schedule_empty_group(array $group): array
{
    return ['groupId' => $group['id'], 'groupName' => $group['name'], 'exists' => false,
        'revision' => 0, 'status' => 'draft', 'validFrom' => null, 'validTo' => null,
        'days' => schedule_unknown_days(), 'datedLessons' => [], 'reviewNotes' => [], 'reviewConfirmed' => false];
}

function schedule_get(PDO $db, string $groupId): array
{
    $group = row($db, 'SELECT id, name FROM study_groups WHERE id = ?', [$groupId]);
    if (!$group) problem(404, 'NOT_FOUND', 'Группа не найдена.');
    $stored = row($db, 'SELECT * FROM group_schedules WHERE group_id = ?', [$groupId]);
    if (!$stored) return schedule_empty_group($group);
    $doc = json_decode($stored['document_json'], true, 32, JSON_THROW_ON_ERROR);
    return array_merge($doc, ['groupId' => $groupId, 'groupName' => $group['name'], 'exists' => true,
        'revision' => (int)$stored['revision'], 'status' => $stored['status'],
        'validFrom' => $stored['valid_from'], 'validTo' => $stored['valid_to'], 'updatedAt' => str_replace(' ', 'T', $stored['updated_at']) . 'Z']);
}

function schedule_validate_document(array $input, array $settings): array
{
    schedule_keys($input, ['revision', 'status', 'validFrom', 'validTo', 'days', 'datedLessons', 'reviewNotes', 'reviewConfirmed', 'source'], 'schedule');
    $revision = schedule_int($input['revision'] ?? null, 'revision', 0, 2147483646);
    $status = $input['status'] ?? null;
    if (!in_array($status, ['draft', 'published'], true)) schedule_error('status', 'Выберите draft или published.');
    $from = schedule_date($input['validFrom'] ?? null, 'validFrom');
    $to = schedule_date($input['validTo'] ?? null, 'validTo');
    if ($to < $from || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 730) schedule_error('validTo', 'Период должен быть от одного дня до двух лет.');
    $knownBells = array_column($settings['bells'], null, 'period');
    $days = [];
    foreach (schedule_list($input['days'] ?? null, 'days', 7) as $index => $day) {
        $path = "days.$index";
        $day = schedule_object($day, $path);
        schedule_keys($day, ['weekday', 'known', 'dayOff', 'lessons'], $path);
        $weekday = schedule_int($day['weekday'] ?? null, "$path.weekday", 1, 7);
        if (isset($days[$weekday])) schedule_error("$path.weekday", 'День недели повторяется.');
        $known = schedule_bool($day['known'] ?? null, "$path.known");
        $dayOff = schedule_object($day['dayOff'] ?? ['numerator' => false, 'denominator' => false], "$path.dayOff");
        schedule_keys($dayOff, ['numerator', 'denominator'], "$path.dayOff");
        $off = ['numerator' => schedule_bool($dayOff['numerator'] ?? null, "$path.dayOff.numerator"), 'denominator' => schedule_bool($dayOff['denominator'] ?? null, "$path.dayOff.denominator")];
        $lessons = [];
        foreach (schedule_list($day['lessons'] ?? null, "$path.lessons", 20) as $lessonIndex => $lesson) {
            $cell = "$path.lessons.$lessonIndex";
            $lesson = schedule_object($lesson, $cell);
            $period = schedule_int($lesson['period'] ?? null, "$cell.period", 1, 20);
            if (isset($lessons[$period])) schedule_error("$cell.period", 'Пара в этом дне повторяется.');
            if (!isset($knownBells[$period])) schedule_error("$cell.period", 'Номер пары отсутствует в расписании звонков.');
            $split = schedule_bool($lesson['split'] ?? null, "$cell.split");
            if ($split) {
                schedule_keys($lesson, ['period', 'split', 'numerator', 'denominator'], $cell);
                if (!array_key_exists('numerator', $lesson) || !array_key_exists('denominator', $lesson)) schedule_error($cell, 'Укажите обе половины, пустую — как null.');
                $numerator = schedule_text($lesson['numerator'], "$cell.numerator", 500, true);
                $denominator = schedule_text($lesson['denominator'], "$cell.denominator", 500, true);
                if ($numerator === null && $denominator === null) schedule_error($cell, 'Полностью пустую пару удалите из списка.');
                if ($settings['weekMode'] === 'single' && $numerator !== $denominator) schedule_error($cell, 'Чередование недель выключено: объедините разные половины явно.');
                $normalized = ['period' => $period, 'split' => true, 'numerator' => $numerator, 'denominator' => $denominator];
            } else {
                schedule_keys($lesson, ['period', 'split', 'subject'], $cell);
                $numerator = $denominator = schedule_text($lesson['subject'] ?? null, "$cell.subject", 500);
                $normalized = ['period' => $period, 'split' => false, 'subject' => $numerator];
            }
            if (!$known) schedule_error($cell, 'У неизвестного дня не может быть подтверждённых пар.');
            if (($off['numerator'] && $numerator !== null) || ($off['denominator'] && $denominator !== null)) schedule_error($cell, 'ДСР противоречит указанным занятиям.');
            $lessons[$period] = $normalized;
        }
        if (!$known && ($off['numerator'] || $off['denominator'])) schedule_error("$path.dayOff", 'Неизвестный день нельзя объявить свободным.');
        ksort($lessons);
        $days[$weekday] = ['weekday' => $weekday, 'known' => $known, 'dayOff' => $off, 'lessons' => array_values($lessons)];
    }
    if (!isset($days[7])) $days[7] = schedule_default_sunday();
    ksort($days);
    $dated = [];
    $seenDated = [];
    $datedIntervals = [];
    foreach (schedule_list($input['datedLessons'] ?? [], 'datedLessons', 1500) as $index => $lesson) {
        $path = "datedLessons.$index";
        $lesson = schedule_object($lesson, $path);
        schedule_keys($lesson, ['date', 'period', 'startTime', 'endTime', 'subject'], $path);
        $date = schedule_date($lesson['date'] ?? null, "$path.date");
        if ($date < $from || $date > $to) schedule_error("$path.date", 'Дата занятия вне срока действия расписания.');
        $subject = schedule_text($lesson['subject'] ?? null, "$path.subject", 500);
        if (isset($lesson['period'])) {
            if (array_key_exists('startTime', $lesson) || array_key_exists('endTime', $lesson)) schedule_error($path, 'Выберите номер пары либо точное время, не оба варианта.');
            $period = schedule_int($lesson['period'], "$path.period", 1, 20);
            if (!isset($knownBells[$period])) schedule_error("$path.period", 'Номер пары отсутствует в звонках.');
            $normalized = ['date' => $date, 'period' => $period, 'subject' => $subject];
            $key = "$date:$period";
            $intervalStart = $knownBells[$period]['start'];
            $intervalEnd = $knownBells[$period]['end'];
        } else {
            $start = schedule_time($lesson['startTime'] ?? null, "$path.startTime");
            $end = $lesson['endTime'] ?? null;
            if ($end === null && $status === 'draft') {
                $normalized = ['date' => $date, 'startTime' => $start, 'endTime' => null, 'subject' => $subject];
            } else {
                $end = schedule_time($end, "$path.endTime");
                if ($end <= $start) schedule_error("$path.endTime", 'Конец занятия должен быть позже начала.');
                $normalized = ['date' => $date, 'startTime' => $start, 'endTime' => $end, 'subject' => $subject];
            }
            $key = "$date:$start";
            $intervalStart = $start;
            $intervalEnd = $end;
        }
        if (isset($seenDated[$key])) schedule_error($path, 'Занятие на эту дату и пару/время повторяется; объедините подгруппы в одном названии.');
        if ($intervalEnd !== null) {
            foreach ($datedIntervals[$date] ?? [] as [$otherStart, $otherEnd]) {
                if ($intervalStart < $otherEnd && $intervalEnd > $otherStart) schedule_error($path, 'Датированные занятия пересекаются. Объедините одновременно занятые подгруппы в одной записи.');
            }
            $datedIntervals[$date][] = [$intervalStart, $intervalEnd];
        }
        $seenDated[$key] = true;
        $dated[] = $normalized;
    }
    $notes = [];
    foreach (schedule_list($input['reviewNotes'] ?? [], 'reviewNotes', 100) as $index => $note) $notes[] = schedule_text($note, "reviewNotes.$index", 1000);
    $confirmed = schedule_bool($input['reviewConfirmed'] ?? false, 'reviewConfirmed');
    if ($status === 'published') {
        if (!$settings['bells']) schedule_error('status', 'Сначала настройте звонки.');
        if ($notes && !$confirmed) schedule_error('reviewConfirmed', 'Проверьте отмеченные неоднозначности и подтвердите результат.');
        if (!array_filter($days, fn($day) => $day['known']) && !$dated) schedule_error('days', 'Для публикации нужен хотя бы один известный день или датированное занятие.');
    }
    return ['revision' => $revision, 'status' => $status, 'validFrom' => $from, 'validTo' => $to,
        'days' => array_values($days), 'datedLessons' => $dated, 'reviewNotes' => array_values(array_unique($notes)), 'reviewConfirmed' => $confirmed,
        'source' => schedule_text($input['source'] ?? null, 'source', 500, true)];
}

function schedule_save_settings(PDO $db, array $viewer, array $input): array
{
    require_role($viewer, 'admin');
    $next = schedule_validate_settings($input);
    $current = schedule_settings($db);
    if ($next['revision'] !== $current['revision']) problem(409, 'SCHEDULE_CHANGED', 'Настройки уже изменены. Обновите страницу.');
    $conflicts = [];
    foreach (rows($db, 'SELECT s.group_id, s.document_json, g.name FROM group_schedules s JOIN study_groups g ON g.id = s.group_id') as $saved) {
        $doc = json_decode($saved['document_json'], true, 32, JSON_THROW_ON_ERROR);
        try { schedule_validate_document($doc, $next); }
        catch (ApiProblem $error) {
            $conflicts[] = ['groupId' => $saved['group_id'], 'groupName' => $saved['name'], 'fields' => $error->fields];
        }
    }
    if ($conflicts) problem(409, 'SCHEDULE_SETTINGS_CONFLICT', 'Новые звонки или режим недель несовместимы с сохранёнными расписаниями. Сначала исправьте их.', ['groupId' => $conflicts[0]['groupId'], 'conflicts' => $conflicts]);
    $next['revision']++;
    execute_sql($db, 'INSERT INTO schedule_settings (id, revision, settings_json, updated_by) VALUES (1, ?, ?, ?) ON DUPLICATE KEY UPDATE revision = VALUES(revision), settings_json = VALUES(settings_json), updated_by = VALUES(updated_by), updated_at = UTC_TIMESTAMP()', [$next['revision'], json_encode($next, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $viewer['id']]);
    return $next;
}

function schedule_store_group(PDO $db, array $viewer, string $groupId, array $doc): array
{
    $doc['revision']++;
    execute_sql($db, 'INSERT INTO group_schedules (group_id, revision, status, valid_from, valid_to, document_json, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE revision = VALUES(revision), status = VALUES(status), valid_from = VALUES(valid_from), valid_to = VALUES(valid_to), document_json = VALUES(document_json), updated_by = VALUES(updated_by), updated_at = UTC_TIMESTAMP()',
        [$groupId, $doc['revision'], $doc['status'], $doc['validFrom'], $doc['validTo'], json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $viewer['id']]);
    return schedule_get($db, $groupId);
}

function schedule_save_group(PDO $db, array $viewer, string $groupId, array $input): array
{
    require_role($viewer, 'admin');
    $current = schedule_get($db, $groupId);
    $doc = schedule_validate_document($input, schedule_settings($db));
    if (!array_key_exists('source', $input)) $doc['source'] = $current['source'] ?? null;
    if ($doc['revision'] !== $current['revision']) problem(409, 'SCHEDULE_CHANGED', 'Расписание уже изменено. Обновите страницу.');
    // Source review markers cannot disappear merely by omitting them in a form.
    if ($current['reviewNotes'] && !$current['reviewConfirmed'] && !$doc['reviewConfirmed']) {
        $doc['reviewNotes'] = array_values(array_unique(array_merge($current['reviewNotes'], $doc['reviewNotes'])));
        if ($doc['status'] === 'published') schedule_error('reviewConfirmed', 'Подтвердите проверку замечаний исходника.');
    }
    return schedule_store_group($db, $viewer, $groupId, $doc);
}

function schedule_admin_overview(PDO $db): array
{
    $groups = [];
    $counts = ['groups' => 0, 'published' => 0, 'draft' => 0, 'missing' => 0];
    foreach (rows($db, 'SELECT g.id, g.name, g.status, s.status AS schedule_status, s.revision, s.valid_from, s.valid_to, s.document_json FROM study_groups g LEFT JOIN group_schedules s ON s.group_id = g.id ORDER BY g.name') as $g) {
        $exists = $g['revision'] !== null;
        $doc = $exists ? json_decode($g['document_json'], true, 32, JSON_THROW_ON_ERROR) : [];
        $review = !empty($doc['reviewNotes']) && !($doc['reviewConfirmed'] ?? false);
        $groups[] = ['id' => $g['id'], 'name' => $g['name'], 'status' => $g['status'], 'hasSchedule' => $exists,
            'scheduleStatus' => $g['schedule_status'], 'revision' => $exists ? (int)$g['revision'] : 0,
            'validFrom' => $g['valid_from'], 'validTo' => $g['valid_to'], 'requiresReview' => $review];
        $counts['groups']++;
        $counts[$exists ? $g['schedule_status'] : 'missing']++;
    }
    return ['settings' => schedule_settings($db), 'groups' => $groups, 'counts' => $counts];
}

function schedule_status(PDO $db): array
{
    $settings = schedule_settings($db);
    $count = (int)row($db, "SELECT COUNT(*) AS n FROM group_schedules s JOIN study_groups g ON g.id = s.group_id WHERE s.status = 'published' AND g.status = 'active'")['n'];
    return ['connected' => (bool)$settings['bells'] && $count > 0, 'demoAvailable' => false,
        'publishedGroups' => $count, 'timezone' => $settings['timezone'], 'weekMode' => $settings['weekMode']];
}

function schedule_week_type(array $settings, DateTimeImmutable $date): ?string
{
    if ($settings['weekMode'] === 'single') return 'single';
    if (!$settings['anchorDate'] || !in_array($settings['anchorType'], ['numerator', 'denominator'], true)) return null;
    $zone = new DateTimeZone($settings['timezone']);
    // Calendar-day arithmetic deliberately does not depend on DST seconds or ISO parity.
    $anchor = new DateTimeImmutable($settings['anchorDate'], $zone);
    $monday = $date->setTimezone($zone)->setTime(0, 0)->modify('monday this week');
    $difference = (int)$anchor->diff($monday)->format('%r%a');
    $same = (abs(intdiv($difference, 7)) % 2) === 0;
    return $same ? $settings['anchorType'] : ($settings['anchorType'] === 'numerator' ? 'denominator' : 'numerator');
}

function schedule_local_interval(string $date, string $start, string $end, DateTimeZone $zone): ?array
{
    $a = new DateTimeImmutable("$date $start:00", $zone);
    $b = new DateTimeImmutable("$date $end:00", $zone);
    if ($a->format('Y-m-d H:i') !== "$date $start" || $b->format('Y-m-d H:i') !== "$date $end" || $b <= $a) return null;
    // During an autumn DST transition one wall-clock time can identify two instants.
    $naive = new DateTimeImmutable("$date 12:00:00", new DateTimeZone('UTC'));
    $offsets = array_unique(array_column($zone->getTransitions($naive->getTimestamp() - 172800, $naive->getTimestamp() + 172800) ?: [], 'offset'));
    foreach ([$start, $end] as $time) {
        $clock = (new DateTimeImmutable("$date $time:00", new DateTimeZone('UTC')))->getTimestamp();
        $matches = 0;
        foreach ($offsets as $offset) if ((new DateTimeImmutable('@' . ($clock - $offset)))->setTimezone($zone)->format('Y-m-d H:i') === "$date $time") $matches++;
        if (count($offsets) && $matches !== 1) return null;
    }
    return [$a, $b];
}

/** Pure evaluator, also used by isolated tests; accepted event intervals are [start,end). */
function schedule_evaluate(array $settings, ?array $doc, string $startsAt, string $endsAt): array
{
    $unknown = static fn(string $reason): array => ['status' => 'unknown', 'reason' => $reason];
    if (!$doc || ($doc['status'] ?? null) !== 'published') return $unknown('Для группы нет опубликованного расписания.');
    if (!empty($doc['reviewNotes']) && !($doc['reviewConfirmed'] ?? false)) return $unknown('Данные исходника требуют проверки.');
    if (!$settings['bells']) return $unknown('Не настроено время пар.');
    try {
        $zone = new DateTimeZone($settings['timezone']);
        foreach ([$startsAt, $endsAt] as $value) if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value)) return $unknown('Некорректный интервал.');
        $start = new DateTimeImmutable($startsAt, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors && ($errors['warning_count'] || $errors['error_count'])) return $unknown('Некорректный интервал.');
        $end = new DateTimeImmutable($endsAt, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors && ($errors['warning_count'] || $errors['error_count'])) return $unknown('Некорректный интервал.');
    } catch (Exception) { return $unknown('Некорректный интервал.'); }
    if ($end <= $start || $end->getTimestamp() - $start->getTimestamp() > 31 * 86400) return $unknown('Подбор по расписанию доступен для интервала до 31 суток.');
    $start = $start->setTimezone($zone);
    $end = $end->setTimezone($zone);
    $last = $end->modify('-1 microsecond')->format('Y-m-d');
    if ($start->format('Y-m-d') < $doc['validFrom'] || $last > $doc['validTo']) return $unknown('Интервал выходит за срок действия расписания.');
    $bells = array_column($settings['bells'], null, 'period');
    $days = array_column($doc['days'], null, 'weekday');
    if (!isset($days[7])) $days[7] = schedule_default_sunday();
    $unknownReason = null;
    for ($date = $start->setTime(0, 0); $date->format('Y-m-d') <= $last; $date = $date->modify('+1 day')) {
        $isoDate = $date->format('Y-m-d');
        $type = schedule_week_type($settings, $date);
        if ($type === null) return $unknown('Не задана привязка недель к календарю.');
        $day = $days[(int)$date->format('N')] ?? null;
        if (!$day || !$day['known']) $unknownReason = 'Для одного из дней расписание неизвестно.';
        $intervals = [];
        if ($day && $day['known']) foreach ($day['lessons'] as $lesson) {
            if ($lesson['split'] && $type === 'single' && $lesson['numerator'] !== $lesson['denominator']) return $unknown('Половины недельной пары не объединены.');
            $subject = $lesson['split'] ? ($type === 'single' ? ($lesson['numerator'] === $lesson['denominator'] ? $lesson['numerator'] : null) : $lesson[$type]) : $lesson['subject'];
            if ($subject === null) continue;
            $bell = $bells[$lesson['period']] ?? null;
            if (!$bell) return $unknown('Не найдено время одной из пар.');
            $intervals[] = ['start' => $bell['start'], 'end' => $bell['end'], 'period' => $lesson['period'], 'subject' => $subject];
        }
        foreach ($doc['datedLessons'] as $lesson) {
            if ($lesson['date'] !== $isoDate) continue;
            if (isset($lesson['period'])) {
                $bell = $bells[$lesson['period']] ?? null;
                if (!$bell) return $unknown('Не найдено время датированного занятия.');
                $intervals[] = ['start' => $bell['start'], 'end' => $bell['end'], 'period' => $lesson['period'], 'subject' => $lesson['subject']];
            } else {
                if (!$lesson['endTime']) return $unknown('Неизвестно окончание датированного занятия.');
                $intervals[] = ['start' => $lesson['startTime'], 'end' => $lesson['endTime'], 'subject' => $lesson['subject']];
            }
        }
        foreach ($intervals as $interval) {
            $local = schedule_local_interval($isoDate, $interval['start'], $interval['end'], $zone);
            if (!$local) return $unknown('Время занятия неоднозначно в выбранном часовом поясе.');
            if ($start < $local[1] && $end > $local[0]) return ['status' => 'busy', 'reason' => 'В это время у группы занятие.', 'date' => $isoDate,
                'startsAt' => $local[0]->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'endsAt' => $local[1]->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')];
        }
    }
    return $unknownReason !== null ? $unknown($unknownReason) : ['status' => 'free', 'reason' => 'Занятий в указанном интервале нет.'];
}

function schedule_availability(PDO $db, string $groupId, string $startsAt, string $endsAt): array
{
    // Stored request timestamps are UTC DATETIME, whereas external intervals use ISO 8601.
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $startsAt)) $startsAt = str_replace(' ', 'T', $startsAt) . 'Z';
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $endsAt)) $endsAt = str_replace(' ', 'T', $endsAt) . 'Z';
    $group = row($db, 'SELECT status FROM study_groups WHERE id = ?', [$groupId]);
    if (!$group || $group['status'] !== 'active') return ['status' => 'unknown', 'reason' => 'Группа отсутствует или ещё не активирована.'];
    $stored = row($db, 'SELECT document_json FROM group_schedules WHERE group_id = ?', [$groupId]);
    return schedule_evaluate(schedule_settings($db), $stored ? json_decode($stored['document_json'], true, 32, JSON_THROW_ON_ERROR) : null, $startsAt, $endsAt);
}

function schedule_student_availability(PDO $db, string $userId, string $startsAt, string $endsAt): array
{
    $membership = row($db, 'SELECT group_id FROM group_memberships WHERE user_id = ?', [$userId]);
    if (!$membership) return ['status' => 'unknown', 'reason' => 'У студента не указана учебная группа.'];
    return schedule_availability($db, $membership['group_id'], $startsAt, $endsAt) + ['groupId' => $membership['group_id']];
}

function schedule_document_fields(array $doc): array
{
    return array_intersect_key($doc, array_flip(['revision', 'status', 'validFrom', 'validTo', 'days', 'datedLessons', 'reviewNotes', 'reviewConfirmed', 'source']));
}

function schedule_default_sunday(): array
{
    return ['weekday' => 7, 'known' => true, 'dayOff' => ['numerator' => true, 'denominator' => true], 'lessons' => []];
}

/** Weekdays require source data; Sunday is a confirmed default day off. */
function schedule_unknown_days(): array
{
    return array_map(fn($weekday) => $weekday === 7 ? schedule_default_sunday() : ['weekday' => $weekday, 'known' => false,
        'dayOff' => ['numerator' => false, 'denominator' => false], 'lessons' => []], range(1, 7));
}

function schedule_import_issue(string $code, string $message, ?string $group = null, string $severity = 'warning', ?string $path = null): array
{
    return ['code' => $code, 'message' => $message, 'group' => $group, 'severity' => $severity, 'path' => $path];
}

/** The supplied extraction format is input data, never executable import instructions. */
function schedule_import_normalize(array $document, array $options, array &$issues): array
{
    $entries = [];
    $from = $options['validFrom'];
    $to = $options['validTo'];
    if (($document['schemaVersion'] ?? null) === '1.0') {
        schedule_keys($document, ['schemaVersion', 'settings', 'groups', 'exportedAt'], 'document');
        foreach (schedule_list($document['groups'] ?? null, 'document.groups', 300) as $index => $item) {
            $item = schedule_object($item, "document.groups.$index");
            schedule_keys($item, ['groupName', 'groupId', 'exists', 'updatedAt', 'revision', 'status', 'validFrom', 'validTo', 'days', 'datedLessons', 'reviewNotes', 'reviewConfirmed', 'source'], "document.groups.$index");
            $name = schedule_text($item['groupName'] ?? null, "document.groups.$index.groupName", 60);
            $doc = schedule_document_fields($item);
            $doc['revision'] = 0;
            $entries[] = ['sourceName' => $name, 'document' => $doc, 'appendDates' => false];
        }
        return $entries;
    }
    if (($document['schema_version'] ?? null) !== '1.0') schedule_error('document.schemaVersion', 'Поддерживается canonical schemaVersion 1.0 либо исходный schema_version 1.0.');
    if ($from === null || $to === null) schedule_error('validFrom', 'Для исходного формата укажите начало и конец действия расписания.');
    if (($document['schedule_type'] ?? null) === 'dated_attestation') {
        schedule_keys($document, ['schema_version', 'schedule_type', 'group', 'source_file_name', 'source_page', 'events', 'note'], 'document');
        $name = schedule_text($document['group'] ?? null, 'document.group', 60);
        if (isset($document['source_page'])) schedule_int($document['source_page'], 'document.source_page', 1, 10000);
        if (isset($document['note'])) schedule_text($document['note'], 'document.note', 2000, true);
        $notes = [];
        $dated = [];
        foreach (schedule_list($document['events'] ?? null, 'document.events', 300) as $index => $event) {
            $event = schedule_object($event, "document.events.$index");
            schedule_keys($event, ['date', 'day', 'subject', 'start_time', 'end_time', 'period'], "document.events.$index");
            $date = schedule_date($event['date'] ?? null, "document.events.$index.date");
            $weekdays = ['Понедельник' => 1, 'Вторник' => 2, 'Среда' => 3, 'Четверг' => 4, 'Пятница' => 5, 'Суббота' => 6, 'Воскресенье' => 7];
            if (isset($event['day']) && (!is_string($event['day']) || ($weekdays[$event['day']] ?? null) !== (int)(new DateTimeImmutable($date))->format('N'))) schedule_error("document.events.$index.day", 'Дата аттестации не соответствует дню недели.');
            if ($date < $from || $date > $to) {
                $issues[] = schedule_import_issue('DATE_OUTSIDE_PERIOD', 'Датированное событие вне выбранного периода пропущено.', $name);
                continue;
            }
            $subject = schedule_text($event['subject'] ?? null, "document.events.$index.subject");
            if (isset($event['period'])) {
                if (isset($event['start_time']) || isset($event['end_time'])) schedule_error("document.events.$index", 'Для аттестации укажите номер пары либо точное время.');
                $dated[] = ['date' => $date, 'period' => $event['period'], 'subject' => $subject];
            } else {
                $dated[] = ['date' => $date, 'startTime' => $event['start_time'] ?? null, 'endTime' => $event['end_time'] ?? null, 'subject' => $subject];
                if (!isset($event['end_time'])) $notes[] = 'Для аттестации в исходнике не указана длительность. Уточните окончание каждого события.';
            }
        }
        $doc = ['revision' => 0, 'status' => 'draft', 'validFrom' => $from, 'validTo' => $to,
            'days' => schedule_unknown_days(), 'datedLessons' => $dated, 'reviewNotes' => array_values(array_unique($notes)), 'reviewConfirmed' => false,
            'source' => schedule_text($document['source_file_name'] ?? null, 'document.source_file_name', 500, true)];
        return [['sourceName' => $name, 'document' => $doc, 'appendDates' => true]];
    }
    schedule_keys($document, ['schema_version', 'semester', 'week_cycle', 'rules', 'sources', 'groups'], 'document');
    if (isset($document['semester'])) schedule_text($document['semester'], 'document.semester', 200);
    $sources = [];
    foreach (schedule_list($document['sources'] ?? [], 'document.sources', 100) as $index => $source) {
        $source = schedule_object($source, "document.sources.$index");
        schedule_keys($source, ['source_id', 'file_name', 'sha256', 'page_count', 'duplicate_file_names'], "document.sources.$index");
        $sourceId = schedule_text($source['source_id'] ?? null, "document.sources.$index.source_id", 100);
        if (isset($sources[$sourceId])) schedule_error('document.sources', 'Источник повторяется.');
        $fileName = schedule_text($source['file_name'] ?? null, "document.sources.$index.file_name", 250);
        $hash = $source['sha256'] ?? null;
        if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) schedule_error("document.sources.$index.sha256", 'Укажите SHA-256 исходника.');
        $pageCount = schedule_int($source['page_count'] ?? null, "document.sources.$index.page_count", 1, 10000);
        foreach (schedule_list($source['duplicate_file_names'] ?? [], "document.sources.$index.duplicate_file_names", 100) as $file) schedule_text($file, 'duplicate_file_names', 250);
        $sources[$sourceId] = ['file' => $fileName, 'hash' => $hash, 'pages' => $pageCount];
    }
    $weekdays = ['Понедельник' => 1, 'Вторник' => 2, 'Среда' => 3, 'Четверг' => 4, 'Пятница' => 5, 'Суббота' => 6, 'Воскресенье' => 7];
    foreach (schedule_list($document['groups'] ?? null, 'document.groups', 300) as $index => $raw) {
        $raw = schedule_object($raw, "document.groups.$index");
        schedule_keys($raw, ['group', 'source_id', 'source_page', 'source_column', 'group_name_verified', 'group_name_candidates', 'days'], "document.groups.$index");
        $name = schedule_text($raw['group'] ?? null, "document.groups.$index.group", 60);
        $sourceId = schedule_text($raw['source_id'] ?? null, "document.groups.$index.source_id", 100, true);
        $sourcePage = isset($raw['source_page']) ? schedule_int($raw['source_page'], "document.groups.$index.source_page", 1, 10000) : null;
        $sourceColumn = isset($raw['source_column']) ? schedule_int($raw['source_column'], "document.groups.$index.source_column", 1, 300) : null;
        if ($sourceId !== null && $sources && !isset($sources[$sourceId])) schedule_error("document.groups.$index.source_id", 'Неизвестный источник.');
        if ($sourceId !== null && isset($sources[$sourceId]) && $sourcePage > $sources[$sourceId]['pages']) schedule_error("document.groups.$index.source_page", 'Страница за пределами исходника.');
        $notes = [];
        if (array_key_exists('group_name_verified', $raw) && !schedule_bool($raw['group_name_verified'], "document.groups.$index.group_name_verified")) {
            $candidates = [];
            foreach (schedule_list($raw['group_name_candidates'] ?? [], 'group_name_candidates', 20) as $candidate) $candidates[] = schedule_text($candidate, 'group_name_candidates', 60);
            $notes[] = 'Подтвердите обозначение группы: ' . implode(' / ', $candidates ?: [$name]) . '.';
        }
        $days = [];
        $dated = [];
        $skippedDates = 0;
        foreach (schedule_list($raw['days'] ?? null, "document.groups.$index.days", 7) as $dayIndex => $day) {
            $day = schedule_object($day, "groups.$index.days.$dayIndex");
            schedule_keys($day, ['day', 'day_off', 'lessons'], "groups.$index.days.$dayIndex");
            if (!is_string($day['day'] ?? null) || !isset($weekdays[$day['day']])) schedule_error('day', 'Неизвестный день недели в исходном формате.');
            $weekday = $weekdays[$day['day']];
            if (isset($days[$weekday])) schedule_error('day', 'День недели повторяется.');
            $lessons = [];
            $rawPeriods = [];
            foreach (schedule_list($day['lessons'] ?? null, 'lessons', 20) as $lessonIndex => $lesson) {
                $lesson = schedule_object($lesson, 'lesson');
                schedule_keys($lesson, ['period', 'numerator', 'denominator', 'date_variants', 'requires_review', 'note'], 'lesson');
                $period = schedule_int($lesson['period'] ?? null, 'period', 1, 20);
                if (isset($rawPeriods[$period])) schedule_error('period', 'Номер пары повторяется.');
                $rawPeriods[$period] = true;
                if (array_key_exists('date_variants', $lesson)) {
                    if (array_key_exists('numerator', $lesson) || array_key_exists('denominator', $lesson)) schedule_error('lesson', 'Даты и недельное повторение в одной ячейке несовместимы.');
                    foreach (schedule_list($lesson['date_variants'], 'date_variants', 20) as $variant) {
                        $variant = schedule_object($variant, 'date_variants');
                        schedule_keys($variant, ['subject', 'dates', 'dates_complete'], 'date_variants');
                        $subject = schedule_text($variant['subject'] ?? null, 'subject');
                        if (!schedule_bool($variant['dates_complete'] ?? null, 'dates_complete')) $notes[] = "$name: {$day['day']}, пара $period — часть дат в исходнике обрезана.";
                        $seen = [];
                        foreach (schedule_list($variant['dates'] ?? null, 'dates', 366) as $date) {
                            $date = schedule_date($date, 'dates');
                            if ((int)(new DateTimeImmutable($date))->format('N') !== $weekday) schedule_error('dates', 'Дата не соответствует дню недели исходной ячейки.');
                            if (isset($seen[$date])) schedule_error('dates', 'Дата в одном варианте повторяется.');
                            $seen[$date] = true;
                            if ($date < $from || $date > $to) { $skippedDates++; continue; }
                            $key = "$date:$period";
                            if (isset($dated[$key])) $dated[$key]['subject'] .= ' / ' . $subject;
                            else $dated[$key] = ['date' => $date, 'period' => $period, 'subject' => $subject];
                        }
                    }
                    if (isset($lesson['requires_review']) && schedule_bool($lesson['requires_review'], 'requires_review')) $notes[] = "$name: {$day['day']}, пара $period — проверьте исходную ячейку.";
                } else {
                    if (!array_key_exists('numerator', $lesson) || !array_key_exists('denominator', $lesson)) schedule_error('lesson', 'Нужны обе половины недельной пары.');
                    $n = schedule_text($lesson['numerator'], 'numerator', 500, true);
                    $d = schedule_text($lesson['denominator'], 'denominator', 500, true);
                    if ($n === null && $d === null) continue;
                    $lessons[] = $n === $d ? ['period' => $period, 'split' => false, 'subject' => $n]
                        : ['period' => $period, 'split' => true, 'numerator' => $n, 'denominator' => $d];
                    if (isset($lesson['requires_review']) && schedule_bool($lesson['requires_review'], 'requires_review')) $notes[] = "$name: {$day['day']}, пара $period — проверьте исходную ячейку.";
                }
                if (isset($lesson['note'])) $notes[] = schedule_text($lesson['note'], 'lesson.note', 1000);
            }
            $days[$weekday] = ['weekday' => $weekday, 'known' => true, 'dayOff' => $day['day_off'] ?? ['numerator' => false, 'denominator' => false], 'lessons' => $lessons];
        }
        foreach (schedule_unknown_days() as $day) if (!isset($days[$day['weekday']])) $days[$day['weekday']] = $day;
        ksort($days);
        if ($skippedDates) $issues[] = schedule_import_issue('DATES_OUTSIDE_PERIOD', "$skippedDates датированных занятий вне выбранного периода пропущено.", $name);
        $source = implode(', ', array_filter([$sourceId, $sourcePage !== null ? 'стр. ' . $sourcePage : '', $sourceColumn !== null ? 'столбец ' . $sourceColumn : '', $sourceId !== null && isset($sources[$sourceId]) ? $sources[$sourceId]['file'] . ' SHA-256 ' . $sources[$sourceId]['hash'] : '']));
        $entries[] = ['sourceName' => $name, 'appendDates' => false,
            'document' => ['revision' => 0, 'status' => $notes ? 'draft' : 'published', 'validFrom' => $from, 'validTo' => $to,
                'days' => array_values($days), 'datedLessons' => array_values($dated), 'reviewNotes' => array_values(array_unique($notes)), 'reviewConfirmed' => false, 'source' => $source ?: null]];
    }
    return $entries;
}

function schedule_canonical_hash(mixed $value): string
{
    $canonicalize = static function (mixed $item) use (&$canonicalize): mixed {
        if (!is_array($item)) return $item;
        if (!array_is_list($item)) ksort($item);
        return array_map($canonicalize, $item);
    };
    return hash('sha256', json_encode($canonicalize($value), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

/** Read-only plan. The token is bound to the input and current target revisions. */
function schedule_import_plan(PDO $db, array $viewer, array $input): array
{
    require_role($viewer, 'admin');
    schedule_keys($input, ['document', 'validFrom', 'validTo', 'missingGroups', 'mappings', 'nameMappings', 'replaceExisting', 'importSettings', 'previewToken'], 'import');
    $document = schedule_object($input['document'] ?? null, 'document');
    if (strlen(json_encode($document, JSON_THROW_ON_ERROR)) > 900000) schedule_error('document', 'Файл расписания превышает допустимый объём.');
    $from = isset($input['validFrom']) ? schedule_date($input['validFrom'], 'validFrom') : null;
    $to = isset($input['validTo']) ? schedule_date($input['validTo'], 'validTo') : null;
    if ($from !== null && $to !== null && ($to < $from || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 730)) schedule_error('validTo', 'Некорректный период импорта.');
    $missing = $input['missingGroups'] ?? 'error';
    if (!in_array($missing, ['error', 'skip', 'createDrafts'], true)) schedule_error('missingGroups', 'Выберите error, skip или createDrafts.');
    if (isset($input['mappings'], $input['nameMappings'])) schedule_error('mappings', 'Не передавайте два поля сопоставления одновременно.');
    $mappings = schedule_object($input['mappings'] ?? $input['nameMappings'] ?? [], 'mappings');
    if (count($mappings) > 300) schedule_error('mappings', 'Слишком много сопоставлений.');
    foreach ($mappings as $name => $groupId) {
        schedule_text($name, 'mappings', 60);
        if (!is_string($groupId) || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $groupId)) schedule_error('mappings', 'Неверный идентификатор целевой группы.');
    }
    $replace = schedule_bool($input['replaceExisting'] ?? false, 'replaceExisting');
    $importSettings = schedule_bool($input['importSettings'] ?? false, 'importSettings');
    $settings = schedule_settings($db);
    $nextSettings = null;
    if ($importSettings) {
        if (!isset($document['settings'])) schedule_error('importSettings', 'В этом файле нет общих настроек.');
        $candidate = schedule_object($document['settings'], 'document.settings');
        $candidate['revision'] = $settings['revision'];
        $nextSettings = schedule_validate_settings($candidate);
    }
    $usedSettings = $nextSettings ?? $settings;
    $issues = [];
    $entries = schedule_import_normalize($document, ['validFrom' => $from, 'validTo' => $to], $issues);
    if (!$entries) schedule_error('document.groups', 'Файл не содержит расписаний.');
    $groups = rows($db, 'SELECT id, name, status FROM study_groups ORDER BY id');
    $byName = [];
    $byId = [];
    foreach ($groups as $group) {
        $byId[$group['id']] = $group;
        $key = mb_strtolower(trim($group['name']));
        $byName[$key][] = $group;
    }
    $items = [];
    $seenNames = [];
    $seenTargets = [];
    $revisions = [];
    $summary = ['total' => count($entries), 'matched' => 0, 'missing' => 0, 'createDrafts' => 0, 'replace' => 0, 'skip' => 0, 'reviewRequired' => 0, 'errors' => 0, 'warnings' => 0, 'settingsChanged' => $nextSettings !== null];
    foreach ($entries as $entry) {
        $name = $entry['sourceName'];
        $key = mb_strtolower(trim($name));
        $item = ['sourceName' => $name, 'groupId' => null, 'action' => 'blocked', 'status' => 'draft', 'requiresReview' => false];
        try {
            if (isset($seenNames[$key])) schedule_error('groupName', 'Обозначение группы повторяется в файле.');
            $seenNames[$key] = true;
            $target = null;
            if (isset($mappings[$name])) {
                $target = $byId[$mappings[$name]] ?? null;
                if (!$target) schedule_error('mappings', 'Указанная целевая группа не существует.');
            } elseif (count($byName[$key] ?? []) === 1) {
                $target = $byName[$key][0];
            } elseif (count($byName[$key] ?? []) > 1) schedule_error('groupName', 'Обозначению соответствуют несколько групп. Укажите сопоставление явно.');
            $doc = $entry['document'];
            if ($target) {
                $summary['matched']++;
                $item['groupId'] = $target['id'];
                if (isset($seenTargets[$target['id']])) schedule_error('mappings', 'Несколько исходных расписаний направлены в одну группу.');
                $seenTargets[$target['id']] = true;
                $current = schedule_get($db, $target['id']);
                $revisions[$target['id']] = $current['revision'];
                $doc['revision'] = $current['revision'];
                if ($current['exists'] && !$replace) schedule_error('replaceExisting', 'У группы уже есть расписание. Для замены требуется явное разрешение.');
                if ($current['exists'] && $entry['appendDates']) {
                    $merged = schedule_document_fields($current);
                    $merged['datedLessons'] = array_merge($merged['datedLessons'], $doc['datedLessons']);
                    $merged['reviewNotes'] = array_values(array_unique(array_merge($merged['reviewNotes'], $doc['reviewNotes'])));
                    $merged['reviewConfirmed'] = false;
                    $merged['status'] = 'draft';
                    $merged['source'] = trim(($merged['source'] ?? '') . '; ' . ($doc['source'] ?? ''), '; ');
                    $doc = $merged;
                }
                $item['action'] = $current['exists'] ? 'replace' : 'create';
                if ($current['exists']) $summary['replace']++;
            } else {
                $summary['missing']++;
                if ($missing === 'skip') {
                    $item['action'] = 'skip';
                    $summary['skip']++;
                    $items[] = $item;
                    $issues[] = schedule_import_issue('GROUP_SKIPPED', 'Группа отсутствует в системе; её расписание будет пропущено.', $name);
                    continue;
                }
                if ($missing === 'error') schedule_error('groupName', 'Группы нет в системе. Сопоставьте её, пропустите или выберите создание черновиков.');
                $item['action'] = 'createDraft';
                $summary['createDrafts']++;
                $issues[] = schedule_import_issue('GROUP_DRAFT', 'Будет создана группа-черновик без старосты. Подбор доступен только после активации группы.', $name);
            }
            $doc = schedule_validate_document($doc, $usedSettings);
            $item['status'] = $doc['status'];
            $item['requiresReview'] = $doc['reviewNotes'] && !$doc['reviewConfirmed'];
            if ($item['requiresReview']) {
                $summary['reviewRequired']++;
                foreach ($doc['reviewNotes'] as $note) $issues[] = schedule_import_issue('REVIEW_REQUIRED', $note, $name);
            }
            $item['_document'] = $doc;
        } catch (ApiProblem $error) {
            $item['action'] = 'blocked';
            foreach ($error->fields ?: ['schedule' => $error->getMessage()] as $path => $message) $issues[] = schedule_import_issue('INVALID_SCHEDULE', $message, $name, 'error', $path);
        }
        $items[] = $item;
    }
    if ($nextSettings !== null) {
        foreach (rows($db, 'SELECT group_id, document_json FROM group_schedules') as $saved) {
            if (isset($seenTargets[$saved['group_id']])) continue;
            try { schedule_validate_document(json_decode($saved['document_json'], true, 32, JSON_THROW_ON_ERROR), $nextSettings); }
            catch (ApiProblem $error) { $issues[] = schedule_import_issue('SETTINGS_CONFLICT', 'Настройки файла несовместимы с другим сохранённым расписанием. Сначала исправьте его.', $byId[$saved['group_id']]['name'] ?? null, 'error'); }
        }
    }
    $summary['errors'] = count(array_filter($issues, fn($issue) => $issue['severity'] === 'error'));
    $summary['warnings'] = count($issues) - $summary['errors'];
    $forHash = $input;
    unset($forHash['previewToken']);
    $allScheduleRevisions = rows($db, 'SELECT group_id, revision FROM group_schedules ORDER BY group_id');
    $token = schedule_canonical_hash(['input' => $forHash, 'settingsRevision' => $settings['revision'], 'groups' => $groups, 'targetRevisions' => $revisions, 'allScheduleRevisions' => $allScheduleRevisions]);
    return ['canApply' => $summary['errors'] === 0, 'previewToken' => $token, 'summary' => $summary, 'issues' => $issues,
        'items' => $items, '_settings' => $nextSettings];
}

function schedule_import_preview(PDO $db, array $viewer, array $input): array
{
    $plan = schedule_import_plan($db, $viewer, $input);
    unset($plan['_settings']);
    foreach ($plan['items'] as &$item) unset($item['_document']);
    unset($item);
    return $plan;
}

function schedule_import_apply(PDO $db, array $viewer, array $input): array
{
    require_role($viewer, 'admin');
    if (!$db->inTransaction()) throw new LogicException('Schedule import requires the command transaction.');
    $token = $input['previewToken'] ?? null;
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) schedule_error('previewToken', 'Сначала выполните предварительную проверку импорта.');
    $plan = schedule_import_plan($db, $viewer, $input);
    if (!hash_equals($plan['previewToken'], $token)) problem(409, 'SCHEDULE_IMPORT_CHANGED', 'Данные файла, групп или расписаний изменились. Повторите предварительную проверку.');
    if (!$plan['canApply']) schedule_error('document', 'Импорт содержит ошибки. Исправьте их до сохранения.');
    if ($plan['_settings'] !== null) {
        $settings = $plan['_settings'];
        $settings['revision']++;
        execute_sql($db, 'INSERT INTO schedule_settings (id, revision, settings_json, updated_by) VALUES (1, ?, ?, ?) ON DUPLICATE KEY UPDATE revision = VALUES(revision), settings_json = VALUES(settings_json), updated_by = VALUES(updated_by), updated_at = UTC_TIMESTAMP()', [$settings['revision'], json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $viewer['id']]);
    }
    $applied = [];
    foreach ($plan['items'] as $item) {
        if ($item['action'] === 'skip') continue;
        $groupId = $item['groupId'];
        if ($item['action'] === 'createDraft') {
            $groupId = new_id();
            execute_sql($db, "INSERT INTO study_groups (id, name, faculty, status) VALUES (?, ?, '', 'draft')", [$groupId, $item['sourceName']]);
        }
        $saved = schedule_store_group($db, $viewer, $groupId, $item['_document']);
        $applied[] = ['sourceName' => $item['sourceName'], 'groupId' => $groupId, 'revision' => $saved['revision'], 'status' => $saved['status']];
    }
    return ['summary' => $plan['summary'], 'items' => $applied, 'overview' => schedule_admin_overview($db)];
}

function schedule_export(PDO $db, array $viewer, ?string $groupId = null): array
{
    require_role($viewer, 'admin');
    $groups = [];
    $source = $groupId === null ? rows($db, 'SELECT group_id FROM group_schedules ORDER BY group_id') : [['group_id' => $groupId]];
    foreach ($source as $record) {
        $doc = schedule_get($db, $record['group_id']);
        if (!$doc['exists']) continue;
        $groups[] = ['groupName' => $doc['groupName']] + schedule_document_fields($doc);
    }
    return ['schemaVersion' => '1.0', 'exportedAt' => gmdate('c'), 'settings' => schedule_settings($db), 'groups' => $groups];
}
