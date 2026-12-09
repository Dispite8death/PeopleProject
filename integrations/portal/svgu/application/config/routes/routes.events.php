<?php
declare(strict_types=1);

/**
 * Только новые маршруты персонального раздела; существующий Router автоматически читает этот файл.
 * У Router весь REQUEST_URI включает query; собственные regex допускают её, но не используют как путь/личность.
 * Захваты lowercase: родной parser иначе не понимает placeholder. Лимиты ID и методы проверяет наш dispatcher.
 * Административные маршруты и 1С-вход здесь намеренно отсутствуют. Для другого basePath поменять только этот файл.
 */
return [
    'events(?:\?[^\r\n]*)?' => ['controller' => 'events', 'action' => 'dispatch'],
    'events/requests/(?P<requestid>[A-Za-z0-9_-]+)(?:\?[^\r\n]*)?' => ['controller' => 'events', 'action' => 'dispatch'],
    'events/invitations/(?P<invitationid>[A-Za-z0-9_-]+)/respond(?:\?[^\r\n]*)?' => ['controller' => 'events', 'action' => 'dispatch'],
];
