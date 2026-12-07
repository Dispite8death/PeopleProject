<?php
declare(strict_types=1);

namespace PeopleProject\Events\Http;

/** Вход контроллера, созданный маршрутизатором хоста; сам не читает $_SESSION/$_POST/глобальные заголовки. */
final readonly class Request
{
    /**
     * Сохраняет проверенную оболочку запроса; допустимость бизнес-полей проверяет действие.
     * @param string $method HTTP-метод в верхнем регистре.
     * @param array<string,mixed> $input Разобранные JSON/поля формы, без автоматической идентичности.
     * @param array<string,string> $params Параметры совпавшего маршрута, например requestId/invitationId.
     * @param array<string,string> $headers Заголовки запроса; имена сравниваются без учёта регистра.
     * @return void Не выполняет сетевых обращений и не меняет глобальное состояние.
     */
    public function __construct(
        public string $method,
        public array $input = [],
        public array $params = [],
        public array $headers = []
    ) {}

    /**
     * Читает один строковый заголовок без доверия к дублирующимся значениям.
     * @param string $name Имя заголовка, например Idempotency-Key.
     * @return string Значение либо пустая строка при отсутствии/неоднозначности/неверном типе.
     */
    public function header(string $name): string
    {
        $found = [];
        foreach ($this->headers as $key => $value) {
            if (strcasecmp((string)$key, $name) === 0 && is_string($value)) $found[] = $value;
        }
        return count($found) === 1 ? $found[0] : '';
    }

    /**
     * Определяет согласованный AJAX-формат ответа.
     * @return bool true, если Accept содержит application/json; JSON не заменяет серверные права/CSRF.
     */
    public function wantsJson(): bool
    {
        return stripos($this->header('Accept'), 'application/json') !== false;
    }

    /**
     * Читает CSRF из заголовка либо скрытого поля.
     * @return string Пустая строка при отсутствии или нестроковом поле; валидирует HostContext.
     */
    public function csrf(): string
    {
        $header = $this->header('X-CSRF-Token');
        return $header !== '' ? $header : (is_string($this->input['_csrf'] ?? null) ? $this->input['_csrf'] : '');
    }

    /**
     * Читает устойчивый ключ повтора собственной формы/JSON-команды.
     * @return string Заголовок Idempotency-Key либо operationKey формы; формат проверяет сервис.
     */
    public function operationKey(): string
    {
        $header = $this->header('Idempotency-Key');
        return $header !== '' ? $header : (is_string($this->input['operationKey'] ?? null) ? $this->input['operationKey'] : '');
    }
}
