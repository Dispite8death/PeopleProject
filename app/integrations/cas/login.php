<?php
declare(strict_types=1);
require_once __DIR__ . '/validate.php';
require_once dirname(__DIR__, 2) . '/backend/auth.php';

/**
 * Завершает CAS-вход: билет проверяется сервером CAS, а права берутся из локальной БД.
 * @param PDO $db Отдельная БД приложения.
 * @param array<string,mixed> $query Callback ticket/state; параметры не логируются приложением.
 * @return array<string,mixed> viewer/csrfToken, совместимые с обычным входом.
 * @throws ApiProblem При отсутствии настройки, неверном ticket, привязке либо запрете роли.
 * Не создаёт учётки по email и не копирует пароль CAS. Сеть выполняется до блокировки БД.
 */
function cas_complete_login(PDO $db, array $query): array
{
    if (!cas_configured()) problem(503, 'INTEGRATION_NOT_CONFIGURED', 'Единый вход вуза ещё не настроен.');
    $callback = cas_consume_callback($query);
    $settings = integration_settings('cas');
    $url = rtrim($settings['serverUrl'], '/') . '/serviceValidate?' . http_build_query($callback, '', '&', PHP_QUERY_RFC3986);
    $xml = integration_http_get($url, [], array_merge($settings, ['maxBytes' => 65536, 'timeout' => 15]));
    $principal = cas_parse_principal($xml);
    $db->beginTransaction();
    try {
        row($db, 'SELECT id FROM command_mutex WHERE id=1 FOR UPDATE');
        $user = row($db, 'SELECT u.* FROM directory_users d JOIN users u ON u.id=d.user_id WHERE d.provider_id=? AND d.login_id=? AND u.directory_enabled=1', [$settings['provider'], $principal]);
        if (!$user) problem(403, 'DIRECTORY_MAPPING_REQUIRED', 'Для этой учётки ещё нет согласованной привязки справочника.');
        require_portal_access(user_view($db, $user));
        if (!(bool)$user['active']) {
            execute_sql($db, 'UPDATE users SET active=1 WHERE id=?', [$user['id']]);
            $user['active'] = 1;
        }
        $result = auth_establish_session($db, $user);
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
