<?php
declare(strict_types=1);

namespace PeopleProject\Events\Contracts;

/** Закрытое хранилище/проверка внешнего MySQL-источника; контроллер отдельно проверяет права и CSRF. */
interface SourceSettings
{
    /**
     * Читает безопасные настройки без пароля.
     * @return array{enabled:bool,host:string,port:int,database:string,username:string,hasPassword:bool,tls:bool} Публичная форма конфига.
     * @throws \PeopleProject\Events\Http\ModuleProblem При недоступном или повреждённом закрытом хранилище.
     */
    public function publicSettings(): array;

    /**
     * Проверяет и атомарно сохраняет серверный конфиг.
     * @param array<string,mixed> $input enabled/host/port/database/username/tls; password?/clearPassword? — только запись.
     * @return array<string,mixed> Безопасные сохранённые настройки; пароль не возвращается.
     * @throws \PeopleProject\Events\Http\ModuleProblem 422 при неверных полях/типах; пропущенный/пустой password сохраняет прежний секрет.
     */
    public function save(array $input): array;

    /**
     * Проверяет кандидат подключения без сохранения настроек и изменения внешней БД.
     * @param array<string,mixed> $input Те же поля, что save(); _csrf/operationKey сюда не передаются.
     * @return array<string,mixed> Безопасный результат проверки, без строк студентов и секретов.
     * @throws \PeopleProject\Events\Http\ModuleProblem При запрещённом адресе, ошибке TLS/подключения/схемы или неверном вводе.
     */
    public function test(array $input): array;
}
