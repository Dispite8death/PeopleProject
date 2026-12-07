<?php
declare(strict_types=1);
namespace PeopleProject\Events\Infrastructure\SourceSettings;
use PeopleProject\Events\Http\ModuleProblem;

/** Открывает исключительно отдельный внешний PDO; старый app/database.php не используется. */
final class SourceConnectionFactory
{
    private readonly \Closure $connector;

    /**
     * Принимает server-only сетевую политику и необязательный fake connector теста.
     * @param SourceConnectionPolicy $policy Allowlist/CA/локальное исключение, не управляется формой.
     * @param ?callable $connector array settings,array options → PDO; null использует native PDO.
     * @return void Конструктор не соединяется и не читает студенческие строки.
     */
    public function __construct(private readonly SourceConnectionPolicy $policy, ?callable $connector = null)
    {
        $this->connector = $connector === null ? self::native(...) : \Closure::fromCallable($connector);
    }

    /**
     * Проверяет разрешение сети и открывает ограниченное соединение, без миграций/записи.
     * @param array $settings Проверенный приватный кандидат; enabled проверяет вызывающий сервис.
     * @return \PDO Непостоянное соединение с native prepares; пароль не журналируется.
     * @throws ModuleProblem 403/503 при политике, TLS/подключении; подробности PDO скрыты.
     */
    public function connect(array $settings): \PDO
    {
        $settings = SourceConfig::candidate($settings, SourceConfig::defaults());
        $this->policy->assertAllowed($settings);
        try {
            $pdo = ($this->connector)($settings, $this->policy->pdoOptions($settings));
            if ($settings['tls']) {
                $row = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(\PDO::FETCH_ASSOC);
                if (!is_array($row) || ($row['Value'] ?? '') === '') ModuleProblem::raise(503, 'SOURCE_TLS_REQUIRED', 'Не подтверждено защищённое соединение с источником.');
            }
            return $pdo;
        } catch (\PDOException) {
            ModuleProblem::raise(503, 'SOURCE_UNAVAILABLE', 'Не удалось подключиться к внешней БД. Проверьте серверные настройки и права.');
        }
    }

    /** @param array $settings Проверенные реквизиты. @return void Проверяет allowlist/CA до сохранения enabled=true, без сети. @throws ModuleProblem 403/503 при запрете политики. */
    public function assertAllowed(array $settings): void
    {
        $settings = SourceConfig::candidate($settings, SourceConfig::defaults());
        $this->policy->assertAllowed($settings);
    }

    /**
     * Создаёт native PDO mysql с фиксированным UTF-8 и отдельными username/password аргументами.
     * @param array $settings Проверенный приватный набор; host/database исключают DSN-разделители.
     * @param array $options Опции политики, включая connect timeout=3 и native prepares.
     * @return \PDO Соединение; SQL-команды изменения не выполняются.
     * @throws \PDOException Ошибка PDO; наружу её преобразует connect().
     */
    private static function native(array $settings, array $options): \PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $settings['host'], $settings['port'], $settings['database']);
        return new \PDO($dsn, $settings['username'], $settings['password'], $options);
    }
}
