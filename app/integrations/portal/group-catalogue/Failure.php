<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** Ожидаемый безопасный отказ CLI без паролей, SQL и исходных персональных полей. */
final class Failure extends \RuntimeException
{
    /** @param string $reason Фиксированный код. @param string $message Безопасный текст. @param int $exitStatus Код CLI. @param array $details Только допустимые metadata. */
    public function __construct(public readonly string $reason, string $message, public readonly int $exitStatus = 2, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
