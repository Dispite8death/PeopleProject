<?php
declare(strict_types=1);

/**
 * Закрытая серверная настройка контроллера СВГУ; этот пример ничего не подключает.
 * Рабочую копию хранить вне HTTP-корня и Git. Путь указывает только собственный config-location.php.
 * В присланном движке нет подтверждённого admin/CSRF-контракта; session.authorized недостаточно.
 * Callback личности предоставляет владелец ЛК: внутренний users.id и актуальные роли модуля.
 */
return [
    'enabled' => false, // false: контроллер возвращает 503, БД и callbacks не вызываются.
    'basePath' => '/events', // При изменении также обновить собственный routes.events.php.
    'projectRoot' => null, // Абсолютный путь к отдельному коду ПОКЕМОН вне documentRoot.
    'documentRoot' => null, // Реальный HTTP-корень ЛК; в полученном образце это каталог index.php.
    'appConfigFile' => null, // Приватный JSON БД мероприятий; серверный POKEMON_CONFIG обязан указывать тот же файл.
    'trustedIdentityResolver' => null, // callable():array{id:string,roles:list<string>,active:bool}; null запрещает вход.
    'permissionResolver' => null, // callable(string,array):bool; null запрещает доступ, браузер не задаёт права.
    'layoutReadyResolver' => null, // callable():bool; владелец подтверждает готовность родного layout, это НЕ авторизация.
    'assets' => [
        'style' => '/assets/css/portal-events.css', // Только собственные scoped-стили модуля.
        'script' => '/modules/peopleproject-events/public/mount.js', // Собственное улучшение форм, не lifecycle движка.
    ],
    'profiles' => [
        'students' => [ // Отдельный read-only источник lkstudent, не собственная БД мероприятий.
            'enabled' => false,
            'settingsFile' => null, // Приватный JSON SourceConfig вне HTTP-корня; пароль не выводится.
            'allowedHosts' => [], // Пустой список запрещает любые подключения.
            'caFile' => null, // Абсолютный путь CA для проверки TLS MySQL.
            'allowPlaintextLoopback' => false, // Только отдельный синтетический loopback-стенд.
        ],
        'lk' => [ // Отдельный read-only профиль структуры ЛК; конфиг движка не читается.
            'enabled' => false,
            'settingsFile' => null,
            'allowedHosts' => [],
            'caFile' => null,
            'allowPlaintextLoopback' => false,
        ],
        'schedule' => [ // Схема расписания не получена: выполнять запросы по догадке запрещено.
            'enabled' => false,
            'schemaKnown' => false,
        ],
    ],
];
