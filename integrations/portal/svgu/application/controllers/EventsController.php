<?php
declare(strict_types=1);

namespace application\controllers;

use application\core\Controller;
use application\core\View;
use PeopleProject\Events\Http\ModuleProblem;
use PeopleProject\Svgu\Bridge\HttpInput;
use PeopleProject\Svgu\Bridge\PortalRuntime;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__, 2) . '/modules/peopleproject-events/bootstrap.php';

/** Нативный контроллер ЛК: не меняет движок, не вызывает его Model/Db и не создаёт отдельный вход. */
class EventsController extends Controller
{
    /**
     * Принимает точную сигнатуру родного Router, обходя конструктор с автоматическим созданием чужой модели.
     * @param array<string,mixed> $route controller/action и lowercase-захваты родного маршрутизатора.
     * @return void Создаёт только настоящий View для собственного partial; сессию/БД/конфиг не открывает.
     */
    public function __construct($route)
    {
        $this->route = $route;
        $this->view = new View(['controller' => 'events', 'action' => 'module']);
    }

    /**
     * Вход родного Router без аргументов; методы/CSRF/личность проверяются собственным мостом.
     * @return void Отправляет status/headers/body; успешный HTML оборачивает настоящим View/layout ЛК.
     * Сеть и доменная БД возможны только после явных callbacks; приватные ошибки браузеру не выводятся.
     */
    public function dispatchAction()
    {
        try {
            $kernel = PortalRuntime::kernel();
            $raw = file_get_contents('php://input', false, null, 0, 65537);
            $request = HttpInput::request($_SERVER, $_POST, $raw === false ? '' : $raw);
            $response = $kernel->handle($_SERVER['REQUEST_URI'] ?? '', $request);
            $wrapLayout = $response->status < 400 && str_starts_with($response->headers['Content-Type'] ?? '', 'text/html');
            if ($wrapLayout && !$kernel->layoutReady()) throw new RuntimeException('Родная оболочка ЛК не подготовлена.');
            http_response_code($response->status);
            foreach ($response->headers as $key => $value) header($key . ': ' . $value);
            if ($wrapLayout) {
                $this->view->render('Мероприятия', ['eventsContent' => $response->body, 'eventsAssets' => $kernel->assets()]);
            } else {
                echo $response->body;
            }
        } catch (ModuleProblem $error) {
            $this->failedInput($error);
        } catch (Throwable $error) {
            $this->unavailable();
        }
    }

    /**
     * Завершает неподключённый вход безопасным ответом, не вызывая общий layout с отсутствующим профилем.
     * @return void HTTP 503 без файловых путей/секретов и без попытки авторизации по session.authorized.
     */
    private function unavailable(): void
    {
        http_response_code(503);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        if (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false) {
            header('Content-Type: application/json; charset=utf-8');
            echo '{"ok":false,"error":{"code":"SERVICE_UNAVAILABLE","message":"Раздел пока не подключён.","fields":{}}}';
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<p>Раздел пока не подключён.</p>';
        }
    }

    /**
     * Возвращает только безопасную ошибку разбора собственного HTTP-входа.
     * @param ModuleProblem $error 400/413/415 от HttpInput; текст не содержит тело запроса или настройки.
     * @return void Не выполняет callbacks/БД; без JSON выводит экранированное сообщение.
     */
    private function failedInput(ModuleProblem $error): void
    {
        http_response_code($error->status);
        header('Cache-Control: no-store');
        if (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => ['code' => $error->errorCode,
                'message' => $error->getMessage(), 'fields' => (object)[]]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<p>' . htmlspecialchars($error->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
        }
    }
}
