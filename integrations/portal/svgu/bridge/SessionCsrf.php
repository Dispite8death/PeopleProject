<?php
declare(strict_types=1);

namespace PeopleProject\Svgu\Bridge;

use PeopleProject\Events\Http\ModuleProblem;

/** Изолированный CSRF собственных действий; использует уже открытую сессию ЛК и только ключ peopleproject_events. */
final class SessionCsrf
{
    /**
     * Получает случайный токен, обновляя его при смене подтверждённого внутреннего субъекта.
     * @param string $principal Внутренний users.id из доверенного callback, не guid из браузера.
     * @return string 64 hex-символа; хранится только в $_SESSION['peopleproject_events'].
     * @throws ModuleProblem 503 если движок не открыл сессию. Другие session-ключи не изменяет.
     */
    public function token(string $principal): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ModuleProblem::raise(503, 'HOST_SESSION_REQUIRED', 'Сессия личного кабинета недоступна.');
        }
        $fingerprint = hash('sha256', $principal);
        $state = $_SESSION['peopleproject_events'] ?? null;
        if (!is_array($state) || ($state['principal'] ?? null) !== $fingerprint
            || !is_string($state['csrf'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $state['csrf'])) {
            $_SESSION['peopleproject_events'] = ['principal' => $fingerprint, 'csrf' => bin2hex(random_bytes(32))];
        }
        return $_SESSION['peopleproject_events']['csrf'];
    }

    /**
     * Проверяет токен без сравнения с данными учётки из запроса.
     * @param string $token Токен скрытого поля/X-CSRF-Token; отсутствие передаётся пустой строкой.
     * @param string $principal Текущий подтверждённый внутренний субъект.
     * @return void Неверный/старый токен не допускает доменную команду; принципал может сменить только свой namespace.
     * @throws ModuleProblem 403 при несовпадении, 503 при отсутствии сессии движка.
     */
    public function verify(string $token, string $principal): void
    {
        $expected = $this->token($principal);
        if (strlen($token) !== 64 || !hash_equals($expected, $token)) {
            ModuleProblem::raise(403, 'CSRF_FAILED', 'Обновите страницу и повторите действие.');
        }
    }
}
