<?php
declare(strict_types=1);

namespace PeopleProject\Svgu\Bridge;

use PDO;
use RuntimeException;
use Throwable;

/** 1С server-to-server вход: не использует личность/cookie/CSRF браузера и не вызывает родной layout/Model/Db. */
final class NativeOnecService
{
    /**
     * Соединяет закрытый конфиг моста с общим teacherAPI; PDO создаётся только после сервисной аутентификации.
     * @return void JSON ok/data/error; нативный index мог уже открыть сессию, но её содержимое игнорируется.
     * Не меняет окружение/сессию, не редактирует движок и не запускает workers.
     */
    public static function run(): void
    {
        try {
            $config = PortalRuntime::configuration();
            if (($config['onecService']['enabled'] ?? false) !== true) throw new RuntimeException('Сервисный вход выключен.');
            $domain = LegacyGateway::loadDomain($config);
            $settings = $domain['integrations']['onec'] ?? [];
            \onec_teacher_http(is_array($settings) ? $settings : [], static fn(): PDO => LegacyGateway::openDatabase($config));
        } catch (Throwable $error) {
            error_log('Native 1C service: ' . get_class($error));
            http_response_code(503);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            echo '{"ok":false,"error":{"code":"SERVICE_UNAVAILABLE","message":"Сервис 1С пока не подключён.","fields":{}}}';
        }
    }
}
