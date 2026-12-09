<?php
declare(strict_types=1);

namespace application\controllers;

use application\core\Controller;
use PeopleProject\Svgu\Bridge\NativeOnecService;

require_once dirname(__DIR__, 2) . '/modules/peopleproject-events/bootstrap.php';

/** Собственный сервисный контроллер ЛК; регистрируется новым route-файлом без изменения движка. */
class OneceventsController extends Controller
{
    /**
     * Сохраняет только маршрут, обходя автоматическое создание чужой модели/БД/View.
     * @param array $route Родной Router; никакие route-параметры не выбирают личность/конфиг.
     * @return void Без сессии/БД/сети; родной index может открыть свою сессию независимо.
     */
    public function __construct($route)
    {
        $this->route = $route;
    }

    /** @return void Единственный JSON-вход teacherAPI с отдельным Bearer; собственного HTML/layout/CSRF нет. */
    public function dispatchAction()
    {
        NativeOnecService::run();
    }
}
