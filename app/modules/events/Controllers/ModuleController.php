<?php
declare(strict_types=1);

namespace PeopleProject\Events\Controllers;

use ApiProblem;
use PeopleProject\Events\Contracts\HostContext;
use PeopleProject\Events\Contracts\Renderer;
use PeopleProject\Events\Http\Request;
use PeopleProject\Events\Http\Response;
use PeopleProject\Events\Http\ModuleProblem;
use Throwable;

/** Общие проверки контроллеров и формат безопасного ответа, без управления сессией/общим layout. */
abstract class ModuleController
{
    /**
     * Сохраняет зависимости движка и локальный префикс собственного раздела.
     * @param HostContext $host Явный серверный адаптер личности/CSRF/полномочий.
     * @param Renderer $renderer Собственные HTML-фрагменты модуля.
     * @param string $basePath Локальный путь раздела без query/fragment, например /modules/events.
     * @return void Никаких подключений к БД/сети и изменений сессии.
     * @throws \InvalidArgumentException При небезопасном префиксе маршрутов.
     */
    public function __construct(
        protected readonly HostContext $host,
        protected readonly Renderer $renderer,
        protected readonly string $basePath = '/events'
    ) {
        if (strlen($basePath) > 160 || !preg_match('~^/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+$~D', $basePath)) {
            throw new \InvalidArgumentException('Module basePath must be a local path without trailing slash.');
        }
    }

    /**
     * Выполняет действие и переводит ошибки в безопасный HTML/JSON.
     * @param Request $request Запрос, созданный адаптером движка.
     * @param callable():Response $operation Действие с собственными проверками прав и входа.
     * @return Response Доменная ошибка сохраняет статус; неожиданная становится общим 503.
     */
    protected function execute(Request $request, callable $operation): Response
    {
        try {
            return $operation();
        } catch (ModuleProblem | ApiProblem $error) {
            return $this->failure($request, $error);
        } catch (Throwable $error) {
            error_log('Events module failure: ' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine());
            return $this->failure($request, new ModuleProblem(503, 'SERVICE_UNAVAILABLE', 'Раздел временно недоступен.'));
        }
    }

    /**
     * Проверяет метод, актуальную личность и разрешение; для POST дополнительно CSRF движка.
     * @param Request $request Вход контроллера; личность не берётся из input/params/headers.
     * @param string $method Единственный допустимый HTTP-метод действия.
     * @param string $permission Полномочие events.view либо events.manageSettings.
     * @return void Успех разрешает дальнейшее чтение/изменение; сессия не меняется.
     * directoryEnabled необязателен; присутствующий флаг обязан быть строго true.
     * @throws ModuleProblem 401/403/405 при недопустимом запросе.
     */
    protected function authorize(Request $request, string $method, string $permission): void
    {
        if ($request->method !== $method) ModuleProblem::raise(405, 'METHOD_NOT_ALLOWED', 'Метод запроса не поддерживается.');
        $viewer = $this->host->viewer();
        if (($viewer['active'] ?? false) !== true
            || (array_key_exists('directoryEnabled', $viewer) && $viewer['directoryEnabled'] !== true)) {
            ModuleProblem::raise(401, 'UNAUTHORIZED', 'Необходимо подтвердить доступ в личном кабинете.');
        }
        if (!$this->host->hasPermission($permission)) ModuleProblem::raise(403, 'FORBIDDEN', 'Недостаточно прав для этого раздела.');
        if ($method === 'POST') $this->host->assertCsrf($request->csrf());
    }

    /**
     * Добавляет только безопасный контекст собственных ссылок и форм.
     * @param string $view Фиксированное имя собственного представления.
     * @param array<string,mixed> $data DTO действия; серверные секреты сюда не передаются.
     * @return Response HTML-фрагмент для общей оболочки ЛК.
     */
    protected function page(string $view, array $data): Response
    {
        $links = ['index' => $this->basePath];
        if ($this->host->hasPermission('events.manageSettings')) $links['settings'] = $this->basePath . '/admin/source';
        $common = ['basePath' => $this->basePath, 'csrfToken' => $this->host->csrfToken(), 'errors' => [], 'links' => $links];
        return Response::html($this->renderer->render($view, $data + $common));
    }

    /**
     * Возвращает успешный ответ собственной формы с локальным переходом.
     * @param Request $request Формат Accept, не источник адреса перенаправления.
     * @param string $path Путь из basePath и проверенного внутреннего ID.
     * @return Response JSON {ok:true,redirect} либо 303 для формы без JS.
     */
    protected function success(Request $request, string $path): Response
    {
        return $request->wantsJson() ? Response::json(['ok' => true, 'redirect' => $path]) : Response::redirect($path);
    }

    /**
     * Проверяет ID собственного маршрута до SQL/построения ссылок.
     * @param Request $request Параметры, установленные маршрутизатором.
     * @param string $name requestId либо invitationId.
     * @return string Непустой внутренний ID до 36 символов, не внешний guid студента.
     * @throws ModuleProblem 404 при отсутствующем/недопустимом идентификаторе.
     */
    protected function routeId(Request $request, string $name): string
    {
        $id = $request->params[$name] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $id)) ModuleProblem::raise(404, 'NOT_FOUND', 'Приглашение не найдено.');
        return $id;
    }

    /**
     * Кодирует безопасную ошибку без исходного пароля/SQL/stack trace.
     * @param Request $request Формат ответа.
     * @param ModuleProblem|ApiProblem $error Безопасная ошибка модуля либо адаптированного старого ядра.
     * @return Response JSON error или собственное представление ошибки с тем же статусом.
     */
    private function failure(Request $request, ModuleProblem | ApiProblem $error): Response
    {
        $data = ['code' => $error->errorCode, 'message' => $error->getMessage(), 'fields' => (object)$error->fields];
        if ($request->wantsJson()) return Response::json(['ok' => false, 'error' => $data], $error->status);
        try {
            $body = $this->renderer->render('error', ['basePath' => $this->basePath, 'message' => $data['message'],
                'errors' => $error->fields, 'links' => ['index' => $this->basePath]]);
        } catch (Throwable) {
            $body = '<p>Раздел временно недоступен.</p>';
        }
        return Response::html($body, $error->status);
    }

    /**
     * Отвергает неизвестные поля формы/JSON, не пропуская подставленную личность в модель.
     * @param array<string,mixed> $input Разобранное тело запроса.
     * @param list<string> $allowed Явные поля одного действия.
     * @return void Не изменяет ввод и не обращается к глобальному ядру.
     * @throws ModuleProblem 422 при любом непредусмотренном поле.
     */
    protected function rejectUnknownFields(array $input, array $allowed): void
    {
        if (array_diff_key($input, array_fill_keys($allowed, true))) {
            ModuleProblem::raise(422, 'VALIDATION_ERROR', 'Запрос содержит непредусмотренные поля.');
        }
    }
}
