<?php
declare(strict_types=1);

/**
 * Только наш отдельный prefix. Родной Router читает новый файл, оригинальные routes не меняются.
 * Преподавательский UUID/токен передаются сервером 1С в закрытом обмене, не URL/query.
 * Native handler проверяет версию, фиксированный action, POST, TLS/Bearer и явный directory mapping.
 */
return [
    'events/service/onec/v1(?:/[a-z/]+)?(?:\?[^\r\n]*)?' => ['controller' => 'onecevents', 'action' => 'dispatch'],
];
