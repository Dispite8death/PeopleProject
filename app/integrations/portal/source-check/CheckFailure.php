<?php
declare(strict_types=1);
namespace PeopleProject\Portal\SourceCheck;

/** Безопасный отказ CLI: не содержит исходного исключения PDO, паролей, адресов или путей. */
final class CheckFailure extends \RuntimeException
{
    /**
     * @param string $reason Стабильный машинный код.
     * @param string $message Заранее заданное объяснение без значений конфигурации.
     * @param int $exitStatus 2 — параметры, 3 — выключено/нет схемы, 4 — несовместимость, 5 — соединение.
     * @param array $details Только известные имена таблиц/полей и счётчики; отсутствующее поле не равно null.
     * @return void Создаёт исключение; файлов, БД и сети не меняет.
     */
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly int $exitStatus = 2,
        public readonly array $details = []
    ) {
        parent::__construct($message);
    }
}
