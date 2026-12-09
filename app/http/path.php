<?php
declare(strict_types=1);

/**
 * Проверяет исходный префикс API, сохраняя пользовательское имя функции.
 * @param array<int,string> $splice Части URI после explode('/').
 * @return bool Начинается ли путь с /api.
 */
function CheckURI(array $splice): bool { return ($splice[1] ?? null) === 'api'; }
/**
 * Проверяет явную версию API вместо неявного выбора совместимого обработчика.
 * @param array<int,string> $splice Части URI.
 * @param int $currentV Поддерживаемая числовая версия.
 * @return bool Совпала ли версия API.
 */
function CheckV(array $splice, int $currentV): bool { return ($splice[2] ?? null) === ('v' . $currentV); }
/**
 * Отсекает неизвестный верхний раздел до разбора команды.
 * @param array<int,string> $splice Части URI.
 * @param array<int,string> $types Разрешённые имена разделов.
 * @return bool Известен ли раздел. Полномочия эта проверка не предоставляет.
 */
function CheckType(array $splice, array $types): bool { return in_array($splice[3] ?? null, $types, true); }

/**
 * Разбирает путь запроса и отсекает неизвестные версии до обработки тела.
 * @return array{0:string,1:string} HTTP метод и путь без query string.
 * @throws ApiProblem 400 при повреждённом URI; 404 при неизвестном разделе.
 */
function api_request_path(): array
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (!is_string($path)) problem(400, 'BAD_REQUEST', 'Некорректный путь.');
    if (onec_teacher_path($path) !== null) return [$method, $path];
    $parts = explode('/', $path);
    $types = ['auth', 'workspace', 'requests', 'group-approvals', 'invitations', 'admin', 'profile', 'max', 'feedback', 'integrations'];
    if (!CheckURI($parts) || !CheckV($parts, 1) || !CheckType($parts, $types)) problem(404, 'NOT_FOUND', 'Маршрут не найден.');
    return [$method, $path];
}

/**
 * Ограничивает локальное создание/правку заявок профилем SDO, не меняя бизнес-сервис 1С.
 * @param array<string,mixed> $viewer Пользователь из current_user(), не входящий JSON.
 * @return void В legacy действует прежняя модель; в SDO требуется admin.
 * @throws ApiProblem 403 для преподавательских операций через сайт без admin.
 */
function api_require_request_editor(array $viewer): void
{
    if ((app_config()['portal']['mode'] ?? '') === 'sdo' && !in_array('admin', $viewer['roles'], true)) {
        problem(403, 'EXTERNAL_TEACHER_PORTAL', 'Преподаватель создаёт заявки через 1С:Университет.');
    }
}
