<?php
declare(strict_types=1);

namespace PeopleProject\Events\Contracts;

/** Готовит только содержимое раздела; общий layout, меню и вход принадлежат движку ЛК. */
interface Renderer
{
    /**
     * Превращает разрешённую модель представления в экранированный HTML-фрагмент.
     * @param string $view Имя собственного шаблона: list/detail/settings/error, не путь из запроса.
     * @param array<string,mixed> $data Разрешённые DTO, basePath, csrfToken, errors/message/links.
     * @return string HTML без полного документа, внешних скриптов и секретного конфига.
     * @throws \RuntimeException При неизвестном шаблоне или ошибке формирования фрагмента.
     */
    public function render(string $view, array $data): string;
}
