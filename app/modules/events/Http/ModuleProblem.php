<?php
declare(strict_types=1);

namespace PeopleProject\Events\Http;

use RuntimeException;

/** Собственная безопасная ошибка MVC-модуля; не требует загрузки глобальных функций legacy-приложения. */
final class ModuleProblem extends RuntimeException
{
    /**
     * Описывает отказ без паролей, исходного SQL, стека и скрытых полей хоста.
     * @param int $status HTTP-код ошибки.
     * @param string $errorCode Стабильный машинный код, например VALIDATION_ERROR.
     * @param string $message Безопасный текст для пользователя.
     * @param array<string,mixed> $fields Независимые ошибки полей без исходных секретных значений.
     * @return void Только создаёт исключение; HTTP и глобальное состояние не изменяются.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = []
    ) {
        parent::__construct($message);
    }

    /**
     * Прекращает выполнение прикладного действия согласованной ошибкой модуля.
     * @param int $status HTTP-код.
     * @param string $code Машинный код.
     * @param string $message Безопасное объяснение причины.
     * @param array<string,mixed> $fields Ошибки полей; отсутствующие означают пустой объект в JSON.
     * @return never Всегда выбрасывает ModuleProblem, сам ответ формирует контроллер/адаптер.
     * @throws self Созданный отказ операции.
     */
    public static function raise(int $status, string $code, string $message, array $fields = []): never
    {
        throw new self($status, $code, $message, $fields);
    }
}
