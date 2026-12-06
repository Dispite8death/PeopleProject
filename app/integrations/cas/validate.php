<?php
declare(strict_types=1);
require_once __DIR__ . '/settings.php';

/**
 * Извлекает единственную подтверждённую личность из XML serviceValidate CAS.
 * Текущий клиент вызывает CAS 2 endpoint; атрибуты и CAS 3 endpoint здесь не реализованы.
 * @param string $xml Ответ server-side serviceValidate, уже полученный по проверенному TLS.
 * @return string CAS-login; для привязки нужен directory_users.login_id, не email.
 * @throws ApiProblem 403 при ошибке/двусмысленном ответе, 503 при отсутствии DOM.
 * DTD, сущности и сетевые обращения XML-парсера запрещены.
 */
function cas_parse_principal(string $xml): string
{
    if (!class_exists(DOMDocument::class)) problem(503, 'CAS_EXTENSION_MISSING', 'Для CAS требуется стандартное расширение DOM.');
    if (strlen($xml) > 65536 || preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $xml)) {
        problem(403, 'CAS_VALIDATION_FAILED', 'Не удалось подтвердить вход вуза.');
    }
    $old = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET)) problem(403, 'CAS_VALIDATION_FAILED', 'Не удалось подтвердить вход вуза.');
        // Не даём префиксам входного XML переопределить доверенное пространство CAS.
        $xpath = new DOMXPath($document, false);
        $xpath->registerNamespace('cas', 'http://www.yale.edu/tp/cas');
        $success = $xpath->query('/cas:serviceResponse/cas:authenticationSuccess');
        $failure = $xpath->query('/cas:serviceResponse/cas:authenticationFailure');
        $users = $xpath->query('/cas:serviceResponse/cas:authenticationSuccess/cas:user');
        if ($success->length !== 1 || $failure->length !== 0 || $users->length !== 1) {
            problem(403, 'CAS_VALIDATION_FAILED', 'Не удалось подтвердить вход вуза.');
        }
        return integration_id(trim($users->item(0)->textContent), 'cas.user');
    } finally { libxml_clear_errors(); libxml_use_internal_errors($old); }
}

/**
 * Проверяет state и одноразовое окно до обращения к университетскому CAS.
 * @param array<string,mixed> $query Только ticket и state из callback.
 * @return array{ticket:string,service:string} Ticket и service из собственной сессии.
 * @throws ApiProblem 403 при просрочке/подмене state, 422 при лишних параметрах.
 * Состояние потребляется при первой попытке, в том числе неуспешной.
 */
function cas_consume_callback(array $query): array
{
    reject_unknown_fields($query, ['ticket', 'state']);
    $saved = $_SESSION['institutional_login'] ?? null;
    unset($_SESSION['institutional_login']);
    $state = $query['state'] ?? null;
    $ticket = $query['ticket'] ?? null;
    if (!is_array($saved) || !is_string($state) || !hash_equals($saved['state'], $state)
        || $saved['expires'] <= time() || !is_string($ticket) || $ticket === ''
        || strlen($ticket) > 2048 || preg_match('/[\x00-\x20\x7f]/', $ticket)) {
        problem(403, 'CAS_VALIDATION_FAILED', 'Попытка входа истекла. Начните её заново.');
    }
    return ['ticket' => $ticket, 'service' => $saved['service']];
}
