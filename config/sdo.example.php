<?php
/**
 * Профиль SDO: скопируйте в .local/sdo/config.php (0600), задайте POKEMON_CONFIG.
 * PHP-формат выбран ради комментариев. Файл доверенный: не загружать из браузера.
 * В Git остаётся только пример; реальные значения берутся из окружения процесса.
 */
return [
    'mode' => 'http',                         // Нужна настоящая локальная БД, не деморежим.
    'apiBase' => '/api/v1',                    // Относительный префикс API своего сайта.
    'timezone' => 'Asia/Magadan',              // Часовой пояс отображения событий.
    'portal' => ['mode' => 'sdo'],             // Сайт: admin/student/curator/leader; teacher-only из 1С.
    'database' => [
        'host' => '127.0.0.1',                // Отдельная локальная БД приложения, не БД 1С/CAS.
        'port' => 13327,
        'name' => 'peopleproject_sdo',
        'user' => 'peopleproject_sdo',
        'password' => getenv('POKEMON_DB_PASSWORD') ?: '',
    ],
    'mail' => [
        'enabled' => false,                   // Разработка не отправляет настоящую почту.
        'dailyLimit' => null,                 // Университетский SMTP без квоты; missing=300 для старого Яндекса. Очередь/защита от дублей сохраняются.
        'host' => '', 'port' => 465, 'encryption' => 'smtps',
        'username' => '', 'password' => getenv('POKEMON_SMTP_PASSWORD') ?: '',
        'fromAddress' => '', 'fromName' => 'ПОКЕМОН',
        'appUrl' => 'http://127.0.0.1:18085/',
    ],
    'max' => [
        'enabled' => false,                   // MAX также выключен для локальных испытаний.
        'profileLinkingEnabled' => false,     // Кодовая привязка к MAX выключена независимо от SMTP.
        'apiBase' => 'https://platform-api2.max.ru', 'botUsername' => '',
        'botToken' => getenv('POKEMON_MAX_TOKEN') ?: '', 'webhookSecret' => '',
        'caFile' => 'config/certs/russian-trusted-root.pem',
    ],
    'integrations' => require configuration_project_root() . '/config/integrations/sdo.example.php',
];
