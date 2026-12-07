<?php
/**
 * Комментированный пример настроек MVC-модуля. Сам по себе ничего не подключает.
 * Реальную копию хранить вне web-root/Git; сборка показана в examples/portal/compose.php.
 * Файл не содержит догадок о $_SESSION, API движка или связи CAS с lkstudent.guid.
 * HostContext с callbacks личности/CSRF/прав передаётся отдельно сервером ЛК, не полями формы.
 */
return [
    'enabled' => false,                       // Включается после явного подключения проверенного HostContext.
    'basePath' => '/events',                   // Рабочий пример маршрута; регистрация в движке ещё не выполнена.
    'assets' => [
        'module' => '/assets/js/portal-events/index.js', // Хост вызывает mount/unmount по своему lifecycle.
        'style' => '/assets/css/portal-events.css',      // Селекторы ограничены контейнером модуля.
    ],
    'externalStudents' => [
        'settingsFile' => null,               // Абсолютный закрытый путь, например .local/portal/source.json.
        'allowedHosts' => [],                 // Пустой список запрещает любые подключения, включая ручную проверку.
        'caFile' => null,                     // Серверный CA-файл; не задаётся студентом или произвольным URL.
        'allowPlaintextLoopback' => false,    // Только отдельный локальный синтетический стенд, не внешний сервер.
    ],
];
