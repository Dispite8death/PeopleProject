<?php
declare(strict_types=1);

/**
 * Декларация маршрутов модуля для явной регистрации в маршрутизаторе движка.
 * Это не известные пути университета и не автоматическая модификация общего menu/router.
 * base /events локального стенда заменяется в composition root после согласования движка.
 * Все параметры пути — внутренние ID доменной БД, не студентские ФИО/email/guid.
 */
return [
    ['method' => 'GET', 'path' => '/events', 'controller' => 'events', 'action' => 'index', 'permission' => 'events.view'],
    ['method' => 'GET', 'path' => '/events/requests/{requestId}', 'controller' => 'events', 'action' => 'detail', 'permission' => 'events.view'],
    ['method' => 'POST', 'path' => '/events/invitations/{invitationId}/respond', 'controller' => 'events', 'action' => 'respond', 'permission' => 'events.view'],
    ['method' => 'GET', 'path' => '/events/admin/source', 'controller' => 'admin', 'action' => 'index', 'permission' => 'events.manageSettings'],
    ['method' => 'POST', 'path' => '/events/admin/source', 'controller' => 'admin', 'action' => 'save', 'permission' => 'events.manageSettings'],
    ['method' => 'POST', 'path' => '/events/admin/source/test', 'controller' => 'admin', 'action' => 'test', 'permission' => 'events.manageSettings'],
];
