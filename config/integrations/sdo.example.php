<?php
/** Только примеры. URL и токены согласует администратор университетских систем. */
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
        'enabled' => false,                   // Приём от «1С:Университет» включается после согласования.
        'source' => 'onec-university',         // Постоянный ключ источника входящих заявок.
        'authorProvider' => 'svgu-directory',  // Автор ищется по внешнему ID справочника, не email.
        'token' => getenv('POKEMON_ONEC_TOKEN') ?: '', // Сервисный Bearer-secret >=32 байт.
        'allowLoopbackHttp' => false,         // Никакого открытого HTTP вне loopback-разработки.
    ],
    'cas' => [
        'enabled' => false,                   // CAS предположен, но вузом ещё не подтверждён.
        'serverUrl' => '',                    // Например https://sso.example.edu/cas, без query.
        'serviceUrl' => '',                   // Точный согласованный URL callback этого приложения.
        'provider' => 'svgu-directory',        // Привязка CAS-login к существующей directory_users.
        'allowLoopbackHttp' => false,         // Только изолированные протокольные тесты.
    ],
];
