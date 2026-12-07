<?php
declare(strict_types=1);

namespace PeopleProject\Events\Infrastructure;

use Closure;
use PeopleProject\Events\Contracts\HostContext;
use PeopleProject\Events\Http\ModuleProblem;
use RuntimeException;

/** Серверный мост к движку ЛК: реализацию callback задаёт интегратор, а не браузер. */
final readonly class CallbackHostContext implements HostContext
{
    private Closure $readViewer;
    private Closure $readCsrf;
    private Closure $verifyCsrf;
    private Closure $checkPermission;

    /**
     * Подключает согласованный контракт движка без чтения/изменения его сессии модулем.
     * @param callable $readViewer Возвращает свежий viewer с явно сопоставленным внутренним id/roles.
     * @param callable $readCsrf Возвращает текущий строковый CSRF движка для собственной формы.
     * @param callable $verifyCsrf Принимает строку токена, возвращает строго true либо отклоняет её.
     * @param callable $checkPermission Принимает код events.view/events.manageSettings, возвращает bool.
     * @return void Только сохраняет callback; БД, сеть и $_SESSION не изменяются.
     */
    public function __construct(callable $readViewer, callable $readCsrf, callable $verifyCsrf, callable $checkPermission)
    {
        $this->readViewer = Closure::fromCallable($readViewer);
        $this->readCsrf = Closure::fromCallable($readCsrf);
        $this->verifyCsrf = Closure::fromCallable($verifyCsrf);
        $this->checkPermission = Closure::fromCallable($checkPermission);
    }

    /**
     * Снова получает личность, в том числе при повторном вызове внутри транзакции.
     * @return array<string,mixed> Доверенный viewer; id относится к явной локальной привязке.
     * @throws RuntimeException При неверном серверном контракте. Гость отклоняется callback хоста.
     * Не берёт user_id/роли из query/body/header и не создаёт профиль автоматически.
     */
    public function viewer(): array
    {
        $viewer = ($this->readViewer)();
        if (!is_array($viewer) || !is_string($viewer['id'] ?? null) || $viewer['id'] === ''
            || !is_array($viewer['roles'] ?? null) || !array_is_list($viewer['roles'])) {
            throw new RuntimeException('Не задан проверенный контракт личности ЛК.');
        }
        return $viewer;
    }

    /**
     * Получает CSRF, не создавая новую сессию и не перезаписывая существующий токен.
     * @return string Непустой токен движка; выводится только в собственной форме.
     * @throws RuntimeException При незаданном или повреждённом контракте хоста.
     */
    public function csrfToken(): string
    {
        $token = ($this->readCsrf)();
        if (!is_string($token) || $token === '' || strlen($token) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $token)) {
            throw new RuntimeException('Не задан проверенный контракт CSRF ЛК.');
        }
        return $token;
    }

    /**
     * Делегирует проверку CSRF серверному механизму ЛК; отсутствие не означает разрешение.
     * @param string $token Значение из собственной POST-формы/заголовка запроса.
     * @return void Только при явном true; состояние сессии модуль не меняет.
     * @throws ModuleProblem 403 при неверном токене; исключение хоста может быть переведено его мостом.
     */
    public function assertCsrf(string $token): void
    {
        if ($token === '' || strlen($token) > 4096 || ($this->verifyCsrf)($token) !== true) {
            ModuleProblem::raise(403, 'CSRF_FAILED', 'Обновите страницу и повторите действие.');
        }
    }

    /**
     * Проверяет заранее согласованное полномочие по актуальным правилам движка.
     * @param string $permission Серверный код разрешения, а не значение из тела запроса.
     * @return bool Разрешено только точным true; неизвестное полномочие должно давать false.
     */
    public function hasPermission(string $permission): bool
    {
        return ($this->checkPermission)($permission) === true;
    }
}
