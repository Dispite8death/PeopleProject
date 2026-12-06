<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/common/http.php';
require_once __DIR__ . '/apply.php';

/**
 * Получает канонический JSON из согласованного read-only экспорта вуза.
 * @return array<string,mixed> Документ выгрузки; данные не сохраняются до preview/apply.
 * @throws ApiProblem 503 при выключенной/недоступной интеграции, 422 при другом provider.
 * @throws JsonException При повреждённом JSON.
 */
function directory_fetch(): array
{
    $settings = integration_settings('directory');
    if (($settings['enabled'] ?? false) !== true || !is_string($settings['endpoint'] ?? null) || $settings['endpoint'] === '') {
        problem(503, 'INTEGRATION_NOT_CONFIGURED', 'Экспорт университетского справочника ещё не настроен.');
    }
    $headers = [];
    if (is_string($settings['token'] ?? null) && $settings['token'] !== '') $headers['Authorization'] = 'Bearer ' . $settings['token'];
    $document = json_decode(integration_http_get($settings['endpoint'], $headers, $settings), true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($document) || array_is_list($document)) problem(422, 'VALIDATION_ERROR', 'Экспорт должен быть JSON-объектом.');
    if (($document['provider'] ?? null) !== ($settings['provider'] ?? null)) problem(422, 'DIRECTORY_SOURCE_MISMATCH', 'Ответ пришёл от другого источника.');
    return $document;
}

/**
 * Показывает администратору состояние обмена без URL, секретов или сырых ПДн.
 * @param PDO $db БД приложения.
 * @param array<string,mixed> $viewer Действующий пользователь с ролью admin.
 * @return array<string,mixed> Счётчики привязок и последние 20 сводок синхронизации.
 * @throws ApiProblem 403 при отсутствии административных прав.
 */
function directory_status(PDO $db, array $viewer): array
{
    require_role($viewer, 'admin');
    $settings = integration_settings('directory');
    $provider = $settings['provider'] ?? 'svgu-directory';
    return ['provider' => $provider, 'enabled' => ($settings['enabled'] ?? false) === true,
        'usersMapped' => (int)row($db, 'SELECT COUNT(*) AS n FROM directory_users WHERE provider_id=?', [$provider])['n'],
        'groupsMapped' => (int)row($db, 'SELECT COUNT(*) AS n FROM directory_groups WHERE provider_id=?', [$provider])['n'],
        'missingPolicy' => 'retain', 'runs' => rows($db, 'SELECT snapshot_id,summary_json,created_at,generated_at FROM directory_sync_runs WHERE provider_id=? ORDER BY created_at DESC LIMIT 20', [$provider])];
}

/**
 * Убирает исходный нормализованный документ из публичного preview, чтобы его не приняли за новое тело apply.
 * @param array<string,mixed> $plan Внутренний план directory_preview().
 * @return array<string,mixed> Хеш, действия, конфликты и счётчики без копии ПДн.
 */
function directory_public_plan(array $plan): array
{
    unset($plan['document']);
    return $plan;
}
