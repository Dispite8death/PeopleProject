<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/database.php';
require dirname(__DIR__, 2) . '/app/backend/service.php';
if (PHP_SAPI !== 'cli' || !str_ends_with(app_config()['database']['name'], '_test')) exit(1);
$db = database();
$input = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
$days = schedule_unknown_days();
foreach ($days as &$day) {
    $day['known'] = true;
    $day['dayOff'] = ['numerator' => false, 'denominator' => false];
}
unset($day);
$settings = schedule_default_settings();
$settings['bells'] = [['period' => 1, 'start' => '10:00', 'end' => '11:00']];
$document = ['revision' => 1, 'status' => 'published', 'validFrom' => $input['validFrom'], 'validTo' => $input['validTo'],
    'days' => $days, 'datedLessons' => [], 'reviewNotes' => [], 'reviewConfirmed' => true];
if (($input['mode'] ?? '') === 'busy') {
    $document['datedLessons'] = [['date' => $input['day'], 'startTime' => '10:00', 'endTime' => '11:00', 'subject' => 'Synthetic-only class']];
}
execute_sql($db, 'INSERT INTO schedule_settings(id,revision,settings_json,updated_by) VALUES(1,1,?,?)
    ON DUPLICATE KEY UPDATE settings_json=VALUES(settings_json)', [json_encode($settings, JSON_THROW_ON_ERROR), 'admin']);
execute_sql($db, "INSERT INTO group_schedules(group_id,revision,status,valid_from,valid_to,document_json,updated_by)
    VALUES('g1',1,'published',?,?,?,'admin') ON DUPLICATE KEY UPDATE document_json=VALUES(document_json)",
    [$input['validFrom'], $input['validTo'], json_encode($document, JSON_THROW_ON_ERROR)]);
echo "Synthetic schedule fixture prepared\n";
