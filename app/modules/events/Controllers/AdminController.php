<?php
declare(strict_types=1);

namespace PeopleProject\Events\Controllers;

use PeopleProject\Events\Contracts\HostContext;
use PeopleProject\Events\Contracts\Renderer;
use PeopleProject\Events\Contracts\SourceSettings;
use PeopleProject\Events\Http\Request;
use PeopleProject\Events\Http\Response;

/** Административный контроллер внешней MySQL: права проверяются сервером до чтения/записи/сети. */
final class AdminController extends ModuleController
{
    /**
     * Получает закрытый сервис настройки источника; PDO собственной БД ему не подменяется.
     * @param SourceSettings $settings Конфиг/кандидат подключения без раскрытия пароля.
     * @param HostContext $host Явные полномочия и CSRF движка ЛК.
     * @param Renderer $renderer Partial settings/error модуля.
     * @param string $basePath Локальный префикс раздела, по умолчанию /events.
     * @return void Чтение хранилища/сети отложено до проверенного действия.
     */
    public function __construct(SourceSettings $settings, HostContext $host, Renderer $renderer, string $basePath = '/events')
    {
        parent::__construct($host, $renderer, $basePath);
        $this->settings = $settings;
    }

    private readonly SourceSettings $settings;

    /**
     * Показывает администратору настройки внешнего источника без значения пароля.
     * @param Request $request GET; разрешение events.manageSettings обязательно.
     * @return Response HTML формы с publicSettings/hasPassword и собственными адресами команд.
     */
    public function index(Request $request): Response
    {
        return $this->execute($request, function () use ($request): Response {
            $this->authorize($request, 'GET', 'events.manageSettings');
            return $this->settingsPage();
        });
    }

    /**
     * Сохраняет проверенный конфиг только после серверных полномочий и CSRF.
     * @param Request $request POST; поля SourceSettings и метаданные формы _csrf/operationKey.
     * @return Response JSON перехода либо 303; значение пароля в ответ не копируется.
     */
    public function save(Request $request): Response
    {
        return $this->execute($request, function () use ($request): Response {
            $this->authorize($request, 'POST', 'events.manageSettings');
            $this->settings->save($this->sourceInput($request));
            return $this->success($request, $this->basePath . '/admin/source');
        });
    }

    /**
     * Проверяет кандидат внешнего подключения без сохранения или изменения внешней БД.
     * @param Request $request POST; разрешённый серверным allowlist адрес и поля SourceSettings.
     * @return Response JSON ok/result либо HTML формы с результатом; сырой PDO-текст не возвращается.
     */
    public function test(Request $request): Response
    {
        return $this->execute($request, function () use ($request): Response {
            $this->authorize($request, 'POST', 'events.manageSettings');
            $result = $this->settings->test($this->sourceInput($request));
            $message = 'Проверка внешнего источника выполнена. Настройки не изменены.';
            if ($request->wantsJson()) return Response::json(['ok' => true, 'message' => $message, 'result' => $result]);
            return $this->settingsPage($message, $result, $result['settings'] ?? null);
        });
    }

    /**
     * Строит safe view с существующими, а не непроверенными секретными полями запроса.
     * @param ?string $message Необязательное сообщение результата.
     * @param array<string,mixed> $result Безопасный результат проверки без записей студентов.
     * @param ?array<string,mixed> $candidate Нормализованный публичный кандидат test(); null читает сохранённый конфиг.
     * @return Response HTML настроек; password отсутствует в publicSettings.
     */
    private function settingsPage(?string $message = null, array $result = [], ?array $candidate = null): Response
    {
        return $this->page('settings', ['settings' => $candidate ?? $this->settings->publicSettings(), 'message' => $message,
            'result' => $result, 'saveUrl' => $this->basePath . '/admin/source',
            'testUrl' => $this->basePath . '/admin/source/test', 'operationKey' => bin2hex(random_bytes(16))]);
    }

    /**
     * Убирает только известные метаданные формы перед строгой валидацией источника.
     * @param Request $request Разобранные поля POST; неизвестные поля сохраняются для отклонения SourceSettings.
     * @return array<string,mixed> Настройки кандидата без _csrf/operationKey.
     * Значения формы checkbox/port преобразуются только для application/x-www-form-urlencoded, JSON остаётся строгим.
     */
    private function sourceInput(Request $request): array
    {
        $input = $request->input;
        unset($input['_csrf'], $input['operationKey']);
        $type = strtolower(trim(explode(';', $request->header('Content-Type'))[0]));
        if ($type === 'application/x-www-form-urlencoded') {
            foreach (['enabled', 'tls', 'clearPassword'] as $key) {
                if (!array_key_exists($key, $input)) $input[$key] = false;
                elseif ($input[$key] === '1' || $input[$key] === '0') $input[$key] = $input[$key] === '1';
            }
            if (is_string($input['port'] ?? null) && preg_match('/^[0-9]{1,5}$/D', $input['port'])) {
                $input['port'] = (int)$input['port'];
            }
        }
        return $input;
    }
}
