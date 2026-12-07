<?php
declare(strict_types=1);

use PeopleProject\Events\Contracts\HostContext;
use PeopleProject\Events\EventsModule;
use PeopleProject\Events\Infrastructure\SourceSettings\ExternalSourceSettings;
use PeopleProject\Events\Infrastructure\SourceSettings\FileSettingsStore;
use PeopleProject\Events\Infrastructure\SourceSettings\SourceConnectionFactory;
use PeopleProject\Events\Infrastructure\SourceSettings\SourceConnectionPolicy;
use PeopleProject\Events\Infrastructure\WorkspaceGateway;
use PeopleProject\Events\ModuleFactory;

require_once dirname(__DIR__, 2) . '/app/modules/events/autoload.php';

/**
 * Пример серверной сборки: не открывает endpoint, не запускает сессию и не вызывает сам себя.
 * @param PDO $moduleDb Уже открытая собственная БД мероприятий; не внешняя lkstudent.
 * @param HostContext $host Проверенный адаптер личности ЛК с явным ID mapping, CSRF и полномочиями.
 * @param array $options Закрытая копия config/modules/events.example.php; enabled=false возвращает null.
 * @param string $publicRoot Настоящий document root хоста для защиты файла внешних реквизитов.
 * @return ?EventsModule Не отправленный HTTP-ответ; маршруты/оболочку/ресурсы регистрирует хост.
 * @throws InvalidArgumentException При незаданном приватном пути после явного включения.
 * Внешняя сеть отложена до разрешённого test()/чтения каталога. Миграций/рассылок/импорта нет.
 */
return static function (PDO $moduleDb, HostContext $host, array $options, string $publicRoot): ?EventsModule {
    if (($options['enabled'] ?? false) !== true) return null;
    $source = $options['externalStudents'] ?? [];
    if (!is_string($source['settingsFile'] ?? null)) {
        throw new InvalidArgumentException('Укажите закрытый абсолютный путь настроек внешней БД.');
    }
    $store = new FileSettingsStore($source['settingsFile'], $publicRoot);
    $policy = new SourceConnectionPolicy($source['allowedHosts'] ?? [], $source['allowPlaintextLoopback'] ?? false, $source['caFile'] ?? null);
    $settings = new ExternalSourceSettings($store, new SourceConnectionFactory($policy));
    return ModuleFactory::compose(new WorkspaceGateway($moduleDb, $host), $host, $settings, $options['basePath'] ?? '/events');
};
