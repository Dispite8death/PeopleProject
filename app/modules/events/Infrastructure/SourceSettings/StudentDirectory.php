<?php
declare(strict_types=1);
namespace PeopleProject\Events\Infrastructure\SourceSettings;
use PeopleProject\Events\Http\ModuleProblem;

/** Читает lkstudent по явной задаче; не создаёт локальные профили, не угадывает связь guid/CAS. */
final class StudentDirectory
{
    /** @param ExternalSourceSettings $settings Серверные настройки, по умолчанию выключены. @param SourceConnectionFactory $connections Allowlist/TLS/native PDO, отдельный от БД мероприятий. @return void Конструктор не открывает соединение. */
    public function __construct(private readonly ExternalSourceSettings $settings, private readonly SourceConnectionFactory $connections) {}

    /**
     * Находит только ID таблицы и строку группы по заданному id.
     * @param string $id Положительный десятичный lkstudent.id; это не автоматически ID пользователя ЛК/CAS.
     * @return ?array{id:string,group:?string} Минимальная ссылка, null при отсутствии; контакты/ФИО не читаются.
     * @throws ModuleProblem 422/503 при параметре/выключенном источнике/ошибке чтения.
     */
    public function findReference(string $id): ?array
    {
        return $this->readOne($id, ['id', 'group']);
    }

    /**
     * Читает минимальные ссылки одной группы; авторизовать операцию обязан вызывающий серверный сервис.
     * @param string $group Строковое обозначение группы до 15 символов; не внешний FK.
     * @param int $limit Максимум 1–500; ограничение не обещает полную выгрузку университета.
     * @return array<array{id:string,group:?string}> Только ID/группа, без автоматического импорта.
     * @throws ModuleProblem При неверном параметре или недоступности источника.
     */
    public function forGroup(string $group, int $limit = 200): array
    {
        if ($group === '' || mb_strlen($group) > 15 || preg_match('/[\x00-\x1f\x7f]/', $group) || $limit < 1 || $limit > 500) ModuleProblem::raise(422, 'VALIDATION_ERROR', 'Некорректная группа или размер выборки.');
        try {
            $pdo = $this->connections->connect($this->settings->enabledConfiguration());
            $statement = $pdo->prepare('SELECT /*+ MAX_EXECUTION_TIME(3000) */ `id`,`group` FROM `lkstudent` WHERE `group`=? ORDER BY `id` LIMIT ' . $limit);
            $statement->execute([$group]);
            return array_map(static fn(array $row): array => ['id' => (string)$row['id'], 'group' => $row['group']], $statement->fetchAll());
        } catch (\PDOException) { ModuleProblem::raise(503, 'SOURCE_UNAVAILABLE', 'Не удалось прочитать состав согласованной группы.'); }
    }

    /**
     * Получает email только по явной серверной задаче доставки.
     * @param string $id Уже сопоставленный внешний id; caller проверяет право уведомления и получателя.
     * @return ?string Корректный email либо null; не сохраняется локально и не выводится студентскому браузеру.
     * @throws ModuleProblem При ошибке параметра/подключения; метод не отправляет письмо.
     */
    public function emailForNotification(string $id): ?string
    {
        $row = $this->readOne($id, ['id', 'email']);
        return $row && is_string($row['email']) && filter_var($row['email'], FILTER_VALIDATE_EMAIL) ? $row['email'] : null;
    }

    /**
     * Получает имена для разрешённого отчёта отдельным вызовом, без чтения контактов.
     * @param string $id Сопоставленный внешний id; caller обязан отдельно проверить право отчёта.
     * @return ?array{id:string,surname:?string,name:?string,patronymic:?string} Данные либо null, без кеширования/импорта.
     * @throws ModuleProblem При неверном id или ошибке чтения.
     */
    public function reportIdentity(string $id): ?array
    {
        return $this->readOne($id, ['id', 'surname', 'name', 'patronymic']);
    }

    /** @param string $id Десятичный source id. @param array<string> $columns Закрытый список полей, задаётся только методами класса. @return ?array Строка с приведённым к string id. @throws ModuleProblem 422/503 без SQL/секрета в ответе. */
    private function readOne(string $id, array $columns): ?array
    {
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id) || (int)$id > 2147483647) ModuleProblem::raise(422, 'VALIDATION_ERROR', 'Нужен положительный lkstudent.id.');
        $allowed = ['id', 'group', 'email', 'surname', 'name', 'patronymic'];
        if (array_diff($columns, $allowed)) throw new \LogicException('Unexpected student source projection.');
        try {
            $pdo = $this->connections->connect($this->settings->enabledConfiguration());
            $projection = implode(',', array_map(static fn(string $column): string => '`' . $column . '`', $columns));
            $statement = $pdo->prepare('SELECT /*+ MAX_EXECUTION_TIME(3000) */ ' . $projection . ' FROM `lkstudent` WHERE `id`=?');
            $statement->execute([$id]);
            $row = $statement->fetch();
            if ($row === false) return null;
            $row['id'] = (string)$row['id'];
            return $row;
        } catch (\PDOException) { ModuleProblem::raise(503, 'SOURCE_UNAVAILABLE', 'Не удалось прочитать согласованные сведения студента.'); }
    }
}
