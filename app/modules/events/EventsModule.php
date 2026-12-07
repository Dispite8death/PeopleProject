<?php
declare(strict_types=1);

namespace PeopleProject\Events;

use PeopleProject\Events\Contracts\Renderer;
use PeopleProject\Events\Controllers\AdminController;
use PeopleProject\Events\Controllers\EventsController;
use PeopleProject\Events\Http\Request;
use PeopleProject\Events\Http\Response;

/** Локальный dispatcher декларации маршрутов; реальный движок может регистрировать контроллеры напрямую. */
final class EventsModule
{
    /**
     * Собирает известные контроллеры без автоматической правки меню/маршрутизатора университета.
     * @param EventsController $events Контроллер персональных приглашений.
     * @param AdminController $admin Контроллер настроек внешнего источника.
     * @param Renderer $renderer Представление безопасных ошибок без общей оболочки.
     * @param string $basePath Согласуемый локальный префикс, например /events или /account/events.
     * @return void Не открывает сессию, БД или сеть.
     * @throws \InvalidArgumentException При небезопасном префиксе.
     */
    public function __construct(
        private readonly EventsController $events,
        private readonly AdminController $admin,
        private readonly Renderer $renderer,
        private readonly string $basePath = '/events'
    ) {
        if (!preg_match('~^/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+$~D', $basePath)) {
            throw new \InvalidArgumentException('Нужен локальный префикс маршрутов модуля.');
        }
    }

    /**
     * Возвращает декларации для интегратора, заменяя только собственный пример префикса.
     * @return list<array{method:string,path:string,controller:string,action:string,permission:string}> Маршруты.
     * Файл manifest принадлежит модулю; HTTP-параметр никогда не выбирает PHP-файл.
     */
    public function routes(): array
    {
        $routes = require __DIR__ . '/manifest.php';
        foreach ($routes as &$route) $route['path'] = $this->basePath . substr($route['path'], strlen('/events'));
        unset($route);
        return $routes;
    }

    /**
     * Вызывает действие разрешённого маршрута в локальном стенде или тонком адаптере хоста.
     * @param string $path Только path без query/host из серверного маршрутизатора.
     * @param Request $request HTTP-оболочка; пользовательские params заменяются совпавшим маршрутом.
     * @return Response Фрагмент/JSON/303 либо безопасные 404/405; ничего сам не отправляет.
     */
    public function handle(string $path, Request $request): Response
    {
        $allowed = [];
        foreach ($this->routes() as $route) {
            $params = $this->match($route['path'], $path);
            if ($params === null) continue;
            $allowed[] = $route['method'];
            if ($route['method'] !== $request->method) continue;
            $controller = $route['controller'] === 'events' ? $this->events : $this->admin;
            $routed = new Request($request->method, $request->input, $params, $request->headers);
            return $controller->{$route['action']}($routed);
        }
        return $allowed ? $this->error($request, 405, 'METHOD_NOT_ALLOWED', 'Метод не поддерживается.', ['Allow' => implode(', ', array_unique($allowed))])
            : $this->error($request, 404, 'NOT_FOUND', 'Раздел не найден.');
    }

    /**
     * Сопоставляет только статические сегменты и объявленные внутренние идентификаторы.
     * @param string $template Доверенный путь manifest с {requestId}/{invitationId}.
     * @param string $path Запрошенный путь; закодированные разделители не декодируются в имя действия.
     * @return ?array<string,string> Параметры совпадения либо null.
     */
    private function match(string $template, string $path): ?array
    {
        $parts = [];
        foreach (explode('/', $template) as $segment) {
            $parts[] = preg_match('/^\{([A-Za-z]+)\}$/D', $segment, $name)
                ? '(?P<' . $name[1] . '>[A-Za-z0-9_-]{1,36})' : preg_quote($segment, '~');
        }
        if (!preg_match('~^' . implode('/', $parts) . '$~D', $path, $matches)) return null;
        return array_filter($matches, static fn($key): bool => is_string($key), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Формирует собственную ошибку маршрутизации без вызова сессии или вывода исключения.
     * @param Request $request Формат ответа определяется только Accept.
     * @param int $status 404 или 405.
     * @param string $code Стабильный код ошибки.
     * @param string $message Безопасный текст из исходника модуля.
     * @param array<string,string> $headers Необязательный Allow.
     * @return Response Готовое значение для адаптера движка.
     */
    private function error(Request $request, int $status, string $code, string $message, array $headers = []): Response
    {
        $response = $request->wantsJson() ? Response::json(['ok' => false, 'error' => ['code' => $code, 'message' => $message, 'fields' => []]], $status)
            : Response::html($this->renderer->render('error', ['basePath' => $this->basePath, 'message' => $message]), $status);
        return new Response($response->status, array_merge($response->headers, $headers), $response->body);
    }
}
