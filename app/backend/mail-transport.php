<?php
declare(strict_types=1);

/**
 * Фасад почтового транспорта: сохраняет прежний API для очереди и диагностики.
 * Подмодули разделяют контракт, настройки, MIME, сокет и SMTP-аутентификацию.
 * Загрузка файла не создаёт сетевых соединений и не требует Composer-пакетов.
 */
require_once dirname(__DIR__) . '/bootstrap.php';
require_once __DIR__ . '/mail-template.php';
require_once __DIR__ . '/mail/contracts.php';
require_once __DIR__ . '/mail/settings.php';
require_once __DIR__ . '/mail/message.php';
require_once __DIR__ . '/mail/connection.php';
require_once __DIR__ . '/mail/session.php';
require_once __DIR__ . '/mail/transport.php';
