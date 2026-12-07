<?php
declare(strict_types=1);

namespace PeopleProject\Events\Http;

/** Значение ответа контроллера; отправку header/body и общий layout выполняет адаптер движка. */
final readonly class Response
{
    /**
     * Создаёт неизменяемый ответ без вывода и exit.
     * @param int $status HTTP-статус.
     * @param array<string,string> $headers Собственные заголовки; cookies/сессия движка не меняются.
     * @param string $body HTML-фрагмент либо JSON; у redirect пустая строка.
     * @return void Глобальное состояние не изменяется.
     */
    public function __construct(public int $status, public array $headers, public string $body) {}

    /**
     * Возвращает собственное содержимое раздела.
     * @param string $body Готовый экранированный HTML-фрагмент Renderer.
     * @param int $status Код успеха либо безопасной ошибки.
     * @return self HTML без кеширования персональных данных.
     */
    public static function html(string $body, int $status = 200): self
    {
        return new self($status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'], $body);
    }

    /**
     * Возвращает JSON-результат собственного действия.
     * @param array<string,mixed> $data Разрешённый ответ, без настроек пароля и чужой идентичности.
     * @param int $status HTTP-статус ответа.
     * @return self application/json с no-store/nosniff.
     * @throws \JsonException При непредставимых значениях.
     */
    public static function json(array $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return new self($status, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'], $body);
    }

    /**
     * Направляет обычную форму на собственный GET после успешной команды.
     * @param string $location Путь, построенный контроллером из проверенного basePath и внутреннего ID.
     * @return self 303 с пустым телом; абсолютные URL и CRLF запрещены.
     * @throws \InvalidArgumentException При небезопасном пути.
     */
    public static function redirect(string $location): self
    {
        if (!str_starts_with($location, '/') || str_starts_with($location, '//')
            || str_contains($location, '\\') || preg_match('/[\x00-\x20\x7f]/', $location)) {
            throw new \InvalidArgumentException('Redirect must use a local module path.');
        }
        return new self(303, ['Location' => $location, 'Cache-Control' => 'no-store'], '');
    }
}
