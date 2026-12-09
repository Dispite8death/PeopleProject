<?php
/**
 * Примеры интеграций CAS и «1С:Университет ПРОФ», подтверждённых администратором вуза.
 * Подтверждение продуктов не задаёт URL, версию протокола, метаданные или права.
 * Все адаптеры выключены до согласования этих параметров и тестового подключения.
 */
return [
    'directory' => [
        'enabled' => false,                   // Не подключаться к неизвестной системе автоматически.
        'provider' => 'svgu-directory',        // Постоянное имя источника для внешних идентификаторов.
        'label' => 'Университетский справочник',
        'endpoint' => '',                     // Согласованный HTTPS JSON-export общего каталога.
        'token' => getenv('POKEMON_DIRECTORY_TOKEN') ?: '',
        'allowLoopbackHttp' => false,         // Только для fake-server тестов на 127.0.0.1.
        'maxBytes' => 2097152, 'timeout' => 15,// Ограничения ответа; переходы на другие URL запрещены.
    ],
    'onec' => [
        'enabled' => false,                   // Приём от «1С:Университет ПРОФ» после согласования обмена.
        'source' => 'onec-university',         // Постоянный ключ источника входящих заявок.
        'authorProvider' => 'svgu-directory',  // Только прежний unversioned endpoint: ID автора из каталога.
        'groupProvider' => 'svgu-directory',   // Новый teacherAPI: явный источник directory_groups, отдельно от UUID пользователя 1С.
        'provisionPolicy' => 'disabled',       // После согласования: admitted-platform-users (все допущенные 1С) либо explicit-bindings.
        'allowAdapterInstructorIds' => false, // По умолчанию только canonical UUID платформы; нестандартный ID требует явной политики.
        'token' => getenv('POKEMON_ONEC_TOKEN') ?: '', // Сервисный Bearer-secret >=32 байт.
        'allowLoopbackHttp' => false,         // Никакого открытого HTTP вне loopback-разработки.
    ],
    'cas' => [
        'enabled' => false,                   // CAS подтверждён; параметры подключения пока не заданы.
        'serverUrl' => '',                    // Например https://sso.example.edu/cas, без query.
        'serviceUrl' => '',                   // Точный согласованный URL callback этого приложения.
        'provider' => 'svgu-directory',        // CAS principal связывается с directory_users.login_id.
        'allowLoopbackHttp' => false,         // Только изолированные протокольные тесты.
    ],
];
