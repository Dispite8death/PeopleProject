<?php
declare(strict_types=1);
namespace PeopleProject\Events\Infrastructure\SourceSettings;
use PeopleProject\Events\Http\ModuleProblem;

/** Серверное разрешение сети; административная форма не может расширить allowlist или доверенные CA. */
final class SourceConnectionPolicy
{
    /**
     * Сохраняет политику владельца сервера, не выполняя DNS/сетевых проверок.
     * @param array<string> $allowedHosts Точные IP/DNS, default [] запрещает любые подключения.
     * @param bool $allowPlaintextLoopback Исключение только для изолированного теста 127.0.0.1/::1.
     * @param ?string $caFile Согласованный серверный CA PEM; null блокирует tls=true до настройки.
     */
    public function __construct(
        private readonly array $allowedHosts = [],
        private readonly bool $allowPlaintextLoopback = false,
        private readonly ?string $caFile = null
    ) {}

    /**
     * Проверяет синтаксис/полноту, server allowlist и TLS до открытия сокета.
     * @param array $settings Нормализованный кандидат, enabled может быть false для ручного test().
     * @return void Ничего не изменяет; сетевых вызовов нет.
     * @throws ModuleProblem 403 при запрещённом хосте/открытом TCP; 503 при ненастроенном CA.
     */
    public function assertAllowed(array $settings): void
    {
        SourceConfig::requireConnection($settings);
        $allowed = array_map(static fn(string $host): string => strtolower($host), $this->allowedHosts);
        if (!in_array($settings['host'], $allowed, true)) ModuleProblem::raise(403, 'SOURCE_HOST_NOT_ALLOWED', 'Хост источника не разрешён серверной политикой.', ['host' => 'Администратор сервера должен согласовать этот адрес.']);
        if (!$settings['tls']) {
            if (!$this->allowPlaintextLoopback || !in_array($settings['host'], ['127.0.0.1', '::1'], true)) ModuleProblem::raise(403, 'SOURCE_TLS_REQUIRED', 'Для внешней БД требуется проверенный TLS.');
            return;
        }
        if ($this->caFile === null || !is_file($this->caFile) || !is_readable($this->caFile)) ModuleProblem::raise(503, 'SOURCE_TLS_NOT_CONFIGURED', 'Доверенный CA источника ещё не настроен на сервере.');
    }

    /**
     * Возвращает PDO-опции с native prepares и проверкой сертификата.
     * @param array $settings Уже проверенные assertAllowed() реквизиты.
     * @return array<int,mixed> Опции без пароля; CA остаётся серверным значением.
     */
    public function pdoOptions(array $settings): array
    {
        $options = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false, \PDO::ATTR_TIMEOUT => 3, \Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
            \Pdo\Mysql::ATTR_LOCAL_INFILE => false];
        if ($settings['tls']) $options += [\Pdo\Mysql::ATTR_SSL_CA => $this->caFile, \Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true];
        return $options;
    }
}
