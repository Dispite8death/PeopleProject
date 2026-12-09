<?php
declare(strict_types=1);
require_once __DIR__ . '/teacher-read.php';
require_once __DIR__ . '/teacher-audience.php';
require_once dirname(__DIR__, 3) . '/API/V1/student-tasks.php';

/**
 * Принимает существующий create-контракт, сохраняя обе прежние границы идемпотентности.
 * @param PDO $db БД вне транзакции. @param array $settings Проверенный источник.
 * @param array $input schemaVersion/externalId/instructorExternalId/request. @param string $key Idempotency-Key.
 * @return array{status:int,data:array} 201/200 и узкая карточка, не прежний широкий DTO.
 * @throws ApiProblem 404 для занятого чужого ID; 409 при конфликте ключа/пакета. Уведомления только в очередь БД.
 */
function onec_teacher_create(PDO $db, array $settings, array $input, string $key): array
{
    $input['instructorExternalId'] = onec_teacher_validate($input, ['externalId', 'request'], $settings);
    unset($input['instructorName']); // ФИО — текущая личность, не часть прежнего create-контракта/бизнес-ID заявки.
    onec_validate($input);
    $guard = static function (PDO $connection, array $author) use ($settings, $input): void {
        $origin = row($connection, 'SELECT x.instructor_external_id,r.author_id FROM integration_requests x
            JOIN requests r ON r.id=x.request_id WHERE x.provider_id=? AND x.external_id=?', [$settings['source'], $input['externalId']]);
        if ($origin && ($origin['instructor_external_id'] !== $input['instructorExternalId'] || $origin['author_id'] !== $author['id'])) {
            problem(404, 'NOT_FOUND', 'Заявка не найдена.');
        }
        if ($origin === null) onec_teacher_audience_guard($connection, $settings, $author, $input['request']);
    };
    $legacySettings = $settings;
    $legacySettings['authorProvider'] = $settings['groupProvider'];
    $resolver = static fn(PDO $connection, string $id): array => onec_teacher_viewer($connection, $settings, $id);
    $creator = static fn(WorkspaceService $service, array $fields): array => $service->createDirect($fields, onec_teacher_catalogue_ids($service->db, $settings));
    $result = onec_receive($db, $legacySettings, $input, $key, $guard, $resolver, $creator);
    $viewer = onec_teacher_viewer($db, $settings, $input['instructorExternalId']);
    $request = onec_teacher_origin($db, $settings, $viewer, $input['instructorExternalId'], $input['externalId']);
    return ['status' => $result['status'], 'data' => onec_teacher_request_dto(new WorkspaceService($db, $viewer), $request)];
}

/**
 * Правит разрешённые поля либо закрывает собственную заявку общей доменной командой/блокировкой.
 * @param PDO $db БД. @param array $settings source/provider. @param array $input Версия/teacher/externalId/request либо action.
 * @param string $key Idempotency-Key. @param string $operation Только update/lifecycle из фиксированного dispatcher.
 * @return array{status:int,data:array} Узкая карточка, повтор безопасен; права и владение проверяются до cached-result под mutex.
 * @throws ApiProblem При чужом ID, отзыве роли/каталога, конфликте/закрытом состоянии/неразрешённых полях.
 */
function onec_teacher_mutate(PDO $db, array $settings, array $input, string $key, string $operation): array
{
    $teacher = onec_teacher_validate($input, ['externalId', $operation === 'update' ? 'request' : 'action'], $settings);
    $externalId = integration_id($input['externalId'] ?? null, 'externalId');
    onec_teacher_mutation_input($input, $operation);
    $resolver = static function (PDO $connection) use ($settings, $teacher, $externalId): array {
        $viewer = onec_teacher_viewer($connection, $settings, $teacher);
        onec_teacher_origin($connection, $settings, $viewer, $teacher, $externalId);
        return $viewer;
    };
    $service = new WorkspaceService($db, $resolver($db), $resolver);
    $commandInput = $input;
    unset($commandInput['instructorName']);
    $commandInput['instructorExternalId'] = $teacher;
    $signature = integration_hash(['contract' => 'teacher-v1', 'source' => $settings['source'], 'operation' => $operation, 'input' => $commandInput]);
    return $service->command($key, $signature, 200, function () use ($service, $settings, $teacher, $externalId, $input, $operation): array {
        $request = onec_teacher_origin($service->db, $settings, $service->viewer, $teacher, $externalId);
        if ($operation === 'update') updateRequest($service, $request['id'], $input['request']);
        else changeRequestLifecycle($service, $request['id'], $input['action']);
        return onec_teacher_request_dto($service, onec_teacher_origin($service->db, $settings, $service->viewer, $teacher, $externalId));
    });
}

/**
 * Проверяет тело изменения до общей транзакции; отсутствующие PATCH-поля сохраняются, limit=null снимает предел.
 * @param array $input request:{title?,description?,location?,limit?} либо action:cancel|complete.
 * @param string $operation update/lifecycle. @return void Не меняет БД; время/аудитория/тип не редактируются доменом.
 * @throws ApiProblem 422 при неизвестном поле/типе/действии.
 */
function onec_teacher_mutation_input(array $input, string $operation): void
{
    if ($operation === 'update') {
        if (!is_array($input['request'] ?? null) || array_is_list($input['request'])) problem(422, 'VALIDATION_ERROR', 'request должен быть непустым объектом.');
        reject_unknown_fields($input['request'], ['title', 'description', 'location', 'limit']);
    } elseif ($operation !== 'lifecycle' || !in_array($input['action'] ?? null, ['cancel', 'complete'], true)) {
        problem(422, 'VALIDATION_ERROR', 'Допустимы действия cancel или complete.');
    }
}
