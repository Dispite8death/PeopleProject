<?php
declare(strict_types=1);

namespace PeopleProject\Events;

use PeopleProject\Events\Contracts\EventsGateway;
use PeopleProject\Events\Contracts\HostContext;
use PeopleProject\Events\Contracts\Renderer;
use PeopleProject\Events\Contracts\SourceSettings;
use PeopleProject\Events\Controllers\AdminController;
use PeopleProject\Events\Controllers\EventsController;
use PeopleProject\Events\Infrastructure\PhpRenderer;
use PeopleProject\Events\Models\EventsModel;

/** Composition root: зависимости передаются хостом явно; конфиги/сессия/подключения не угадываются. */
final class ModuleFactory
{
    /**
     * Соединяет готовые порты с MVC-контроллерами и собственной декларацией маршрутов.
     * @param EventsGateway $gateway Доступ к проверенной бизнес-логике/личным приглашениям.
     * @param HostContext $host Актуальная серверная личность/CSRF/полномочия ЛК.
     * @param SourceSettings $source Отдельные настройки внешней lkstudent, не собственная БД событий.
     * @param string $basePath Согласованный с движком локальный префикс.
     * @param ?Renderer $renderer null использует PHP partial; оболочку добавляет движок.
     * @return EventsModule Собранный модуль; ничего не регистрирует автоматически.
     * @throws \InvalidArgumentException При неверном basePath.
     */
    public static function compose(
        EventsGateway $gateway,
        HostContext $host,
        SourceSettings $source,
        string $basePath = '/events',
        ?Renderer $renderer = null
    ): EventsModule {
        $renderer ??= new PhpRenderer();
        return new EventsModule(
            new EventsController(new EventsModel($gateway), $host, $renderer, $basePath),
            new AdminController($source, $host, $renderer, $basePath),
            $renderer,
            $basePath
        );
    }
}
