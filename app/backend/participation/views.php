<?php
declare(strict_types=1);

/** Профили участия по завершённым мероприятиям. Внутренний модуль «views»; загружается фасадом ../participation-profiles.php. */

/**
 * Возвращает SQL-агрегаты исходов приглашений без смешения резерва с отсутствием ответа.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function participation_response_sql(): string
{
    return "COUNT(*) AS total, SUM(i.response='accepted') AS accepted,
        SUM(i.response IN ('declined','withdrawn')) AS declined,
        SUM(i.response='declined') AS declined_only, SUM(i.response='withdrawn') AS withdrawn,
        SUM(i.response='pending') AS pending, SUM(i.response='reserved') AS reserved";
}

/**
 * Нормализует счётчики приглашений; объединённые отказы включают отдельно показываемый выход из участия.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param ?array $record Строка внутреннего SELECT/агрегации; ожидаемые столбцы читаются по явным ключам ниже. Читаемые ключи: accepted, declined, declined_only, pending, reserved, total, withdrawn.
 * @return array{total:int,accepted:int,declined:int,declinedOnly:int,withdrawn:int,pending:int,reserved:int} Исторические исходы приглашений; declined включает отдельно показанные withdrawn.
 */
function participation_response_counts(?array $record): array
{
    $record ??= [];
    return ['total' => (int)($record['total'] ?? 0), 'accepted' => (int)($record['accepted'] ?? 0),
        'declined' => (int)($record['declined'] ?? 0), 'declinedOnly' => (int)($record['declined_only'] ?? 0),
        'withdrawn' => (int)($record['withdrawn'] ?? 0), 'pending' => (int)($record['pending'] ?? 0),
        'reserved' => (int)($record['reserved'] ?? 0)];
}

/**
 * Нормализует счётчики согласований групп независимо от согласий отдельных студентов.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param ?array $record Строка внутреннего SELECT/агрегации; ожидаемые столбцы читаются по явным ключам ниже. Читаемые ключи: approved, decisions_pending, decisions_total, rejected.
 * @return array{total:int,approved:int,rejected:int,pending:int} Исторические решения представителей групп по завершённым заявкам.
 */
function participation_decision_counts(?array $record): array
{
    $record ??= [];
    return ['total' => (int)($record['decisions_total'] ?? 0), 'approved' => (int)($record['approved'] ?? 0),
        'rejected' => (int)($record['rejected'] ?? 0), 'pending' => (int)($record['decisions_pending'] ?? 0)];
}

/**
 * Преобразует профиль студента в безопасные данные списка с текущей группой и историческими итогами.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $record Строка внутреннего SELECT/агрегации; ожидаемые столбцы читаются по явным ключам ниже. Читаемые ключи: active, current_group_id, current_group_name, id, name.
 * @return array{id:string,name:string,active:bool,currentGroup:?array,summary:array} Текущая группа и исторические participation_response_counts(); посещение этим не доказывается.
 */
function participation_student_view(array $record): array
{
    return ['id' => $record['id'], 'name' => $record['name'], 'active' => (bool)$record['active'],
        'currentGroup' => ($record['current_group_id'] ?? null) === null ? null
            : ['id' => $record['current_group_id'], 'name' => $record['current_group_name']],
        'summary' => participation_response_counts($record)];
}

/**
 * Готовит карточку группы с отдельной статистикой её представителя и студентов.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $record Строка внутреннего SELECT/агрегации; ожидаемые столбцы читаются по явным ключам ниже. Читаемые ключи: faculty, id, name, status.
 * @return array{id:string,name:string,faculty:string,status:string,summary:array} В summary раздельно decisions и students, без смешения единиц подсчёта.
 */
function participation_group_view(array $record): array
{
    return ['id' => $record['id'], 'name' => $record['name'], 'faculty' => $record['faculty'], 'status' => $record['status'],
        'summary' => ['decisions' => participation_decision_counts($record), 'students' => participation_response_counts($record)]];
}
