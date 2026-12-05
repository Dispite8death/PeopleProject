<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/backend/schedule.php';

function schedule_test_settings(): array
{
    return ['revision' => 0, 'timezone' => 'Asia/Magadan', 'weekMode' => 'alternating',
        'anchorDate' => '2026-08-31', 'anchorType' => 'numerator',
        'bells' => [
            ['period' => 1, 'start' => '08:30', 'end' => '10:00'],
            ['period' => 2, 'start' => '10:10', 'end' => '11:40'],
            ['period' => 3, 'start' => '11:50', 'end' => '13:20'],
            ['period' => 4, 'start' => '13:50', 'end' => '15:20'],
            ['period' => 5, 'start' => '15:30', 'end' => '17:00'],
            ['period' => 6, 'start' => '17:10', 'end' => '18:40'],
            ['period' => 7, 'start' => '18:50', 'end' => '20:20'],
            ['period' => 8, 'start' => '20:30', 'end' => '22:00'],
        ]];
}

function schedule_test_document(): array
{
    $days = schedule_unknown_days();
    foreach ($days as &$day) $day['known'] = true;
    unset($day);
    $days[0]['lessons'] = [['period' => 1, 'split' => true, 'numerator' => 'Математика / Информатика', 'denominator' => null]];
    return ['revision' => 0, 'status' => 'published', 'validFrom' => '2026-12-01', 'validTo' => '2026-12-31',
        'days' => $days, 'datedLessons' => [], 'reviewNotes' => [], 'reviewConfirmed' => false];
}

function schedule_test_raw(): array
{
    return json_decode(file_get_contents(dirname(__DIR__) . '/docs/item/schedules-2026-12-05/json/schedules_all_groups.json'), true, 32, JSON_THROW_ON_ERROR);
}

function schedule_test_attestation(): array
{
    return json_decode(file_get_contents(dirname(__DIR__) . '/docs/item/schedules-2026-12-05/json/attestation_ps31.json'), true, 32, JSON_THROW_ON_ERROR);
}

function schedule_test_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function schedule_test_problem(callable $action, int $status = 422, ?string $code = null): ApiProblem
{
    try { $action(); }
    catch (ApiProblem $error) {
        schedule_test_assert($error->status === $status, "Expected $status; received {$error->status}: {$error->getMessage()}");
        if ($code !== null) schedule_test_assert($error->errorCode === $code, "Expected $code; received {$error->errorCode}");
        return $error;
    }
    throw new RuntimeException('Expected an ApiProblem.');
}
