<?php
declare(strict_types=1);
require_once __DIR__ . '/requests.php';
require_once __DIR__ . '/teacher-identity.php';

/**
 * Проверяет версионированную оболочку teacherAPI без браузерного authorId/principal.
 * @param array $input JSON schemaVersion=1/instructorExternalId и поля конкретной команды.
 * @param list<string> $fields Допустимые поля действия; отсутствующее необязательное поле сохраняет default.
 * @param array $settings allowAdapterInstructorIds=false по умолчанию; это серверная настройка.
 * @return string Канонический UUID, подтверждать который обязан сервер 1С, не клиент формы.
 * @throws ApiProblem 422 при неизвестном поле/версии/ID; БД и сессия не изменяются.
 */
function onec_teacher_validate(array $input, array $fields, array $settings = []): string
{
    reject_unknown_fields($input, ['schemaVersion', 'instructorExternalId', 'instructorName', ...$fields]);
    if (($input['schemaVersion'] ?? null) !== 1) problem(422, 'VALIDATION_ERROR', 'Поддерживается schemaVersion=1.');
    return onec_teacher_platform_id($input['instructorExternalId'] ?? null, ($settings['allowAdapterInstructorIds'] ?? false) === true);
}

/**
 * Проверяет серверное ФИО текущего пользователя 1С отдельно от его технического UUID.
 * @param array $settings Приватный сервисный конфиг. @param array $input instructorName обязателен: строка 1..120 без control-символов.
 * @return array Настройки запроса с проверенным display name; совпадение имени не связывает профили.
 * @throws ApiProblem 422 при null/пустом имени; не читает и не изменяет БД.
 */
function onec_teacher_actor_settings(array $settings, array $input): array
{
    if (!is_string($input['instructorName'] ?? null) || preg_match('/[\x00-\x1f\x7f]/u', $input['instructorName'])) {
        problem(422, 'VALIDATION_ERROR', 'Нужно полное имя текущего пользователя 1С.');
    }
    $settings['_trustedInstructorName'] = text_field($input, 'instructorName', 120);
    return $settings;
}

/**
 * Ограничивает страницу, не приводя строки/булевы/null к числам.
 * @param array $input offset?:int=0,limit?:int=100; явный null запрещён.
 * @return array{offset:int,limit:int} offset 0..100000, limit 1..100.
 * @throws ApiProblem 422 при неверных значениях; не читает/не меняет БД.
 */
function onec_teacher_page(array $input): array
{
    $offset = array_key_exists('offset', $input) ? $input['offset'] : 0;
    $limit = array_key_exists('limit', $input) ? $input['limit'] : 100;
    if (!is_int($offset) || $offset < 0 || $offset > 100000 || !is_int($limit) || $limit < 1 || $limit > 100) {
        problem(422, 'VALIDATION_ERROR', 'offset: целое 0..100000; limit: целое 1..100.');
    }
    return ['offset' => $offset, 'limit' => $limit];
}

/**
 * Повторно разрешает источник/UUID по выбранной серверной политике, сохраняя смысл external-only профиля.
 * @param PDO $db БД мероприятий. @param array $settings Серверные source/provisionPolicy и проверенное имя.
 * @param string $externalId Подтверждённый 1С ID. @return array Service-viewer с действующим внешним доступом.
 * active=true действует только здесь: локальная активация пароля не требуется и users.active НЕ изменяется.
 * @throws ApiProblem При directory_enabled=0, запрещённом provisioning или снятой роли в explicit-bindings; admin не добавляется.
 */
function onec_teacher_viewer(PDO $db, array $settings, string $externalId): array
{
    return onec_teacher_identity($db, $settings, $externalId);
}

/**
 * Находит только origin данного сервера 1С, преподавателя и текущего локального автора.
 * @param PDO $db БД. @param array $settings Доверенный source. @param array $viewer Проверенный teacher.
 * @param string $teacher Внешний ID преподавателя. @param string $externalId Постоянный ID заявки 1С.
 * @return array Сырая requests + external_id; наружу только отдельный DTO.
 * @throws ApiProblem 404 для чужой/неизвестной/перепривязанной заявки, без раскрытия её существования.
 */
function onec_teacher_origin(PDO $db, array $settings, array $viewer, string $teacher, string $externalId): array
{
    $request = row($db, 'SELECT r.*, x.external_id FROM integration_requests x JOIN requests r ON r.id=x.request_id
        WHERE x.provider_id=? AND x.external_id=? AND x.instructor_external_id=? AND r.author_id=?',
        [$settings['source'], $externalId, $teacher, $viewer['id']]);
    if (!$request) problem(404, 'NOT_FOUND', 'Заявка не найдена.');
    return $request;
}
