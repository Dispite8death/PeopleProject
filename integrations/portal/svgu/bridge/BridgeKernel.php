<?php
declare(strict_types=1);

namespace PeopleProject\Svgu\Bridge;

use PeopleProject\Events\Contracts\EventsGateway;
use PeopleProject\Events\Http\ModuleProblem;
use PeopleProject\Events\Http\Request;
use PeopleProject\Events\Http\Response;
use PeopleProject\Events\ModuleFactory;
use Throwable;

/** Соединяет настоящий родной контроллер с независимым модулем; чужую модель/БД не создаёт. */
final class BridgeKernel
{
    private readonly array $config;

    /**
     * Принимает настройки оператора и необязательный порт только для отдельного синтетического стенда.
     * @param array<string,mixed> $config Серверные настройки; enabled=false закрывает вход.
     * @param ?EventsGateway $gateway null требует явную legacy-проекцию users, а не угадывает guid.
     * @return void Не выполняет callbacks/SQL/сетевых обращений и не запускает сессию.
     */
    public function __construct(array $config, private readonly ?EventsGateway $gateway = null)
    {
        $this->config = ModuleConfig::normalize($config);
    }

    /**
     * Выполняет только три персональных маршрута; административные пути отсутствуют независимо от роли.
     * @param string $uri REQUEST_URI с необязательной query. @param Request $request Собственный HTTP-вход.
     * @return Response HTML-fragment/JSON/303; все ошибки без реквизитов, исключений движка и ПДн.
     */
    public function handle(string $uri, Request $request): Response
    {
        try {
            $path = HttpInput::path($uri);
            if (!$this->personalPath($path)) return $this->failure($request, 404, 'NOT_FOUND', 'Раздел не найден.');
            $method = str_ends_with($path, '/respond') ? 'POST' : 'GET';
            if ($request->method !== $method) {
                $failure = $this->failure($request, 405, 'METHOD_NOT_ALLOWED', 'Метод не поддерживается.');
                return new Response(405, $failure->headers + ['Allow' => $method], $failure->body);
            }
            if ($this->config['enabled'] !== true) return $this->failure($request, 503, 'MODULE_DISABLED', 'Раздел пока не подключён.');
            $host = new TrustedHost($this->config, new SessionCsrf());
            $host->viewer();
            if (!$host->hasPermission('events.view')) ModuleProblem::raise(403, 'FORBIDDEN', 'Недостаточно прав для этого раздела.');
            $gateway = $this->gateway ?? LegacyGateway::create($this->config, $host);
            $module = ModuleFactory::compose($gateway, $host, new DisabledSettings(), $this->config['basePath']);
            return $module->handle($path, $request);
        } catch (ModuleProblem $error) {
            return $this->failure($request, $error->status, $error->errorCode, $error->getMessage());
        } catch (Throwable $error) {
            error_log('SVGU events bridge: ' . get_class($error));
            return $this->failure($request, 503, 'SERVICE_UNAVAILABLE', 'Раздел временно недоступен.');
        }
    }

    /** @return array<string,string> Только проверенные локальные пути собственных ресурсов; приватный конфиг не передаётся в View. */
    public function assets(): array
    {
        $result = [];
        foreach (['style', 'script'] as $key) {
            $path = $this->config['assets'][$key] ?? null;
            if (is_string($path) && preg_match('~^/[A-Za-z0-9_./-]+$~D', $path) && !str_contains($path, '..') && !str_starts_with($path, '//')) {
                $result[$key] = $path;
            }
        }
        return $result;
    }

    /**
     * Просит владельца ЛК подтвердить готовность родного layout до передачи ему успешного HTML.
     * @return bool Только явное true callback; null/false/неверный тип оставляют оболочку недоступной.
     * Не является авторизацией, не читает/не заполняет session.user и не требуется для JSON/303.
     */
    public function layoutReady(): bool
    {
        $resolver = $this->config['layoutReadyResolver'] ?? null;
        return is_callable($resolver) && $resolver() === true;
    }

    /** @param string $path URI без query. @return bool Только index/detail/respond, без нативных административных маршрутов. */
    private function personalPath(string $path): bool
    {
        $base = preg_quote($this->config['basePath'], '~');
        return (bool)preg_match('~^' . $base . '(?:/requests/[A-Za-z0-9_-]{1,36}|/invitations/[A-Za-z0-9_-]{1,36}/respond)?$~D', $path);
    }

    /**
     * Формирует безопасную ошибку, не вызывая общий layout, которому может требоваться готовый профиль.
     * @param Request $request Формат Accept. @param int $status HTTP-код. @param string $code Стабильный код.
     * @param string $message Безопасный текст. @return Response Без реквизитов/стека/чужих session-данных.
     */
    private function failure(Request $request, int $status, string $code, string $message): Response
    {
        if ($request->wantsJson()) return Response::json(['ok' => false, 'error' => ['code' => $code, 'message' => $message, 'fields' => (object)[]]], $status);
        return Response::html('<section data-events-module><p>' . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p></section>', $status);
    }
}
