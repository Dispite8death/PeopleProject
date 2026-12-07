<?php
declare(strict_types=1);
namespace PeopleProject\Events\Infrastructure\SourceSettings;
use PeopleProject\Events\Http\ModuleProblem;
use PeopleProject\Events\Contracts\SourceSettings;

/** Сервис настроек: контроллер обязан проверить events.manageSettings и CSRF перед save/test. */
final class ExternalSourceSettings implements SourceSettings
{
    /** @param FileSettingsStore $store Закрытый локальный store, заменяемый при подключении движка. @param SourceConnectionFactory $connections Server-only allowlist/CA и native/fake PDO connector. @return void Не выполняет I/O. */
    public function __construct(private readonly FileSettingsStore $store, private readonly SourceConnectionFactory $connections) {}

    /**
     * Возвращает административной форме только несекретные поля.
     * @return array enabled/host/port/database/username/tls/hasPassword; пароль/CA/путь файла отсутствуют.
     * @throws \RuntimeException При небезопасном либо повреждённом хранилище; сеть не используется.
     */
    public function publicSettings(): array
    {
        return SourceConfig::publicView($this->readConfiguration());
    }

    /**
     * Сохраняет кандидат атомарно; сохранение не проверяет сеть и не импортирует людей.
     * @param array $input Поля конфигурации; password отсутствует/'' сохраняет прежний, clearPassword=true удаляет.
     * @return array Публичные настройки без секрета.
     * @throws ModuleProblem 422 при ошибках; 403/503 при включении неразрешённого источника.
     * @throws \RuntimeException При ошибке закрытой файловой записи.
     */
    public function save(array $input): array
    {
        try { $settings = $this->store->update(function (array $stored) use ($input): array {
            $candidate = SourceConfig::candidate($input, $stored);
            if ($candidate['enabled']) $this->connections->assertAllowed($candidate);
            return $candidate;
        }); }
        catch (ModuleProblem $error) { throw $error; }
        catch (\RuntimeException) { ModuleProblem::raise(503, 'SOURCE_SETTINGS_UNAVAILABLE', 'Не удалось сохранить закрытые настройки источника.'); }
        return SourceConfig::publicView($settings);
    }

    /**
     * Проверяет поля формы без сохранения и без требования enabled=true.
     * @param array $input Те же поля, что save(); пустой password берёт прежний секрет только на сервере.
     * @return array ok/table/availableFields/missingOptionalFields/message/settings; строки студентов не читаются.
     * @throws ModuleProblem 422/403/503 при полях, сетевой политике, схеме или соединении.
     */
    public function test(array $input): array
    {
        $candidate = SourceConfig::candidate($input, $this->readConfiguration());
        SourceConfig::requireConnection($candidate);
        try {
            $pdo = $this->connections->connect($candidate);
            $columns = $pdo->query("SELECT /*+ MAX_EXECUTION_TIME(3000) */ COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lkstudent'")->fetchAll(\PDO::FETCH_COLUMN);
            $required = ['id', 'group'];
            if (array_diff($required, $columns)) ModuleProblem::raise(422, 'SOURCE_SCHEMA_UNSUPPORTED', 'В источнике нет обязательных полей lkstudent.id/group.');
            $pdo->query('SELECT /*+ MAX_EXECUTION_TIME(3000) */ `id`,`group` FROM `lkstudent` WHERE 1=0');
            $optional = ['guid', 'zachetka', 'surname', 'name', 'patronymic', 'email', 'phone_number', 'faculty', 'form_training', 'direction', 'profile', 'period', 'is_aspirant'];
            return ['ok' => true, 'settings' => SourceConfig::publicView($candidate), 'table' => 'lkstudent', 'availableFields' => array_values(array_intersect([...$required, ...$optional], $columns)),
                'missingOptionalFields' => array_values(array_diff($optional, $columns)), 'message' => 'Соединение и чтение структуры lkstudent проверены. Данные студентов не загружались.'];
        } catch (\PDOException) {
            ModuleProblem::raise(503, 'SOURCE_UNAVAILABLE', 'Не удалось проверить структуру внешней БД. Проверьте согласованные права чтения.');
        }
    }

    /**
     * Читает приватный store с безопасным прикладным сообщением об ошибке.
     * @return array Настройки с секретом только для данного серверного сервиса.
     * @throws ModuleProblem 503 без пути файла, содержимого JSON и системной диагностики.
     */
    private function readConfiguration(): array
    {
        try { return $this->store->read(); }
        catch (\RuntimeException) { ModuleProblem::raise(503, 'SOURCE_SETTINGS_UNAVAILABLE', 'Не удалось прочитать закрытые настройки источника.'); }
    }

    /**
     * Даёт серверному репозиторию проверенные приватные реквизиты включённого источника.
     * @return array Настройки с паролем; запрещено направлять в JSON/HTML/log.
     * @throws ModuleProblem 503 для выключенного источника; не выполняет сетевых вызовов.
     */
    public function enabledConfiguration(): array
    {
        $value = $this->readConfiguration();
        if (!$value['enabled']) ModuleProblem::raise(503, 'SOURCE_DISABLED', 'Внешний источник студентов выключен.');
        return $value;
    }
}
