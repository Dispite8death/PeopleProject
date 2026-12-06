<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «settings»; загружается фасадом ../schedule.php. */

/**
 * Создаёт исходные настройки часового пояса, режима недель и пустого списка звонков.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return array{revision:int,timezone:string,weekMode:string,anchorDate:?string,anchorType:?string,bells:array} Начальные настройки общих звонков и недель.
 */
function schedule_default_settings(): array
{
    return ['revision' => 0, 'timezone' => 'Asia/Magadan', 'weekMode' => 'single', 'anchorDate' => null, 'anchorType' => null, 'bells' => []];
}

/**
 * Читает общие настройки расписаний и дополняет отсутствующие значения безопасными начальными полями.
 *
 * Читает: schedule_settings.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @return array{revision:int,timezone:string,weekMode:string,anchorDate:?string,anchorType:?string,bells:array} Настройки из БД либо начальные значения.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function schedule_settings(PDO $db): array
{
    $stored = row($db, 'SELECT revision, settings_json FROM schedule_settings WHERE id = 1');
    if (!$stored) return schedule_default_settings();
    $settings = json_decode($stored['settings_json'], true, 32, JSON_THROW_ON_ERROR);
    $settings['revision'] = (int)$stored['revision'];
    return $settings;
}

/**
 * Проверяет версию, часовой пояс, опорную неделю и непересекающиеся интервалы звонков.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Объект revision/timezone/weekMode/anchorDate/anchorType/bells; реальные ключи проверяются явно.
 * @return array{revision:int,timezone:string,weekMode:string,anchorDate:?string,anchorType:?string,bells:array} Проверенные настройки с упорядоченными звонками.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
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
