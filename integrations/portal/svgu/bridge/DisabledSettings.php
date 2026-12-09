<?php
declare(strict_types=1);

namespace PeopleProject\Svgu\Bridge;

use PeopleProject\Events\Contracts\SourceSettings;
use PeopleProject\Events\Http\ModuleProblem;

/** Веб-настройки внешней БД намеренно не подключены до появления подтверждённого admin-контракта. */
final class DisabledSettings implements SourceSettings
{
    /** @return array Не возвращает настройки. @throws ModuleProblem 403, без файловой системы/сети. */
    public function publicSettings(): array
    {
        ModuleProblem::raise(403, 'FORBIDDEN', 'Настройки подключения недоступны через этот раздел.');
    }

    /** @param array $input Игнорируется без сохранения. @return array Не возвращает результат. @throws ModuleProblem 403. */
    public function save(array $input): array
    {
        return $this->publicSettings();
    }

    /** @param array $input Игнорируется без сети. @return array Не возвращает результат. @throws ModuleProblem 403. */
    public function test(array $input): array
    {
        return $this->publicSettings();
    }
}
