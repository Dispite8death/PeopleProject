<?php
declare(strict_types=1);

namespace PeopleProject\Events\Infrastructure;

use PeopleProject\Events\Contracts\Renderer;
use PeopleProject\Events\Views\ViewText;
use InvalidArgumentException;
use Throwable;

/** Выводит только представление модуля; оболочка и жизненный цикл страницы принадлежат ЛК. */
final class PhpRenderer implements Renderer
{
    /**
     * Создаёт экранированный HTML-фрагмент из одного разрешённого PHP-представления.
     * @param string $view list/detail/settings/error; путь из HTTP-параметров не принимается.
     * @param array<string,mixed> $data DTO контроллера без пароля внешней БД; null отличается от отсутствующего поля.
     * @return string Содержимое контейнера data-events-module без html/head/body и изменения HTTP-заголовков.
     * @throws InvalidArgumentException При неизвестном имени представления.
     * @throws Throwable При ошибке шаблона; собственный буфер очищается, частичный HTML не выводится.
     */
    public function render(string $view, array $data): string
    {
        if (!in_array($view, ['list', 'detail', 'settings', 'error'], true)) {
            throw new InvalidArgumentException('Неизвестное представление модуля.');
        }
        $e = [ViewText::class, 'escape'];
        ob_start();
        try {
            require dirname(__DIR__) . '/Views/' . $view . '.php';
            return (string)ob_get_clean();
        } catch (Throwable $error) {
            ob_end_clean();
            throw $error;
        }
    }
}
