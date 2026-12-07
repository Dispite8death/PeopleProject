<?php
declare(strict_types=1);
namespace PeopleProject\Events\Infrastructure\SourceSettings;
use PeopleProject\Events\Http\ModuleProblem;

/** Валидирует только реквизиты отдельного источника; SQL, сеть и файловую запись не выполняет. */
final class SourceConfig
{
    /**
     * Возвращает выключенные настройки, не относящиеся к собственной БД модуля.
     * @return array{enabled:bool,host:string,port:int,database:string,username:string,password:string,tls:bool}
     */
    public static function defaults(): array
    {
        return ['enabled' => false, 'host' => '', 'port' => 3306, 'database' => '',
            'username' => '', 'password' => '', 'tls' => true];
    }

    /**
     * Нормализует кандидат поверх сохранённых реквизитов, не раскрывая пароль в ошибках.
     * @param array $input Поля enabled/host/port/database/username/tls; password отсутствует/пустой сохраняет секрет.
     * @param array $stored Предыдущие приватные настройки; clearPassword=true явно удаляет пароль.
     * @return array Проверенный приватный кандидат; null и неизвестные поля запрещены.
     * @throws ModuleProblem 422 при неверном типе/длине/DSN-параметре; сеть и запись отсутствуют.
     */
    public static function candidate(array $input, array $stored): array
    {
        $allowed = [...array_keys(self::defaults()), 'clearPassword'];
        if (array_diff(array_keys($input), $allowed)) self::fail('source', 'Непредусмотренные поля настроек.');
        $value = array_replace(self::defaults(), $stored);
        foreach (['enabled', 'tls', 'clearPassword'] as $key) {
            if (array_key_exists($key, $input) && !is_bool($input[$key])) self::fail($key, 'Ожидается true или false.');
        }
        foreach (['host', 'database', 'username'] as $key) {
            if (array_key_exists($key, $input)) $value[$key] = self::text($input[$key], $key, $key === 'host' ? 253 : 128);
        }
        foreach (['enabled', 'tls'] as $key) if (array_key_exists($key, $input)) $value[$key] = $input[$key];
        if (array_key_exists('port', $input)) {
            if (!is_int($input['port']) || $input['port'] < 1 || $input['port'] > 65535) self::fail('port', 'Порт — целое число 1–65535.');
            $value['port'] = $input['port'];
        }
        $value['host'] = strtolower($value['host']);
        if ($value['host'] !== '' && !self::validHost($value['host'])) self::fail('host', 'Нужен IP или DNS-хост без схемы, порта и параметров.');
        if ($value['database'] !== '' && !preg_match('/^[A-Za-z0-9_$-]{1,64}$/D', $value['database'])) self::fail('database', 'Имя БД: до 64 латинских букв, цифр, _, $, дефисов.');
        $value['password'] = self::password($input, $value['password']);
        if ($value['enabled']) self::requireConnection($value);
        return $value;
    }

    /**
     * Проверяет наличие реквизитов также для ручного теста выключенного кандидата.
     * @param array $value Нормализованные приватные настройки.
     * @return void При успехе ничего не изменяет.
     * @throws ModuleProblem 422 при незаполненном обязательном поле.
     */
    public static function requireConnection(array $value): void
    {
        $fields = [];
        foreach (['host', 'database', 'username', 'password'] as $key) {
            if (($value[$key] ?? '') === '') $fields[$key] = 'Заполните поле для подключения.';
        }
        if ($fields) ModuleProblem::raise(422, 'VALIDATION_ERROR', 'Реквизиты источника не заполнены.', $fields);
    }

    /**
     * Формирует публичное состояние для административной формы, всегда без секрета.
     * @param array $value Проверенные приватные настройки.
     * @return array enabled/host/port/database/username/tls/hasPassword; пароль не возвращается.
     */
    public static function publicView(array $value): array
    {
        $public = array_intersect_key($value, array_flip(['enabled', 'host', 'port', 'database', 'username', 'tls']));
        $public['hasPassword'] = ($value['password'] ?? '') !== '';
        return $public;
    }

    /**
     * Проверяет хост без DSN-разделителей; localhost запрещён из-за неявного Unix socket PDO.
     * @param string $host Кандидат IP/DNS; port задаётся отдельным полем.
     * @return bool Разрешённый синтаксис, ещё не разрешение сетевого подключения.
     */
    public static function validHost(string $host): bool
    {
        if ($host === 'localhost' || preg_match('/[\x00-\x20\x7f;]/', $host)) return false;
        return filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /** @param mixed $value Исходное поле. @param string $key Имя ошибки. @param int $max Максимум символов. @return string Обрезанная строка без управляющих байтов. @throws ModuleProblem 422 при нарушении. */
    private static function text(mixed $value, string $key, int $max): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max || preg_match('/[\x00-\x1f\x7f]/', $value)) self::fail($key, 'Недопустимый текст настройки.');
        return trim($value);
    }

    /** @param array $input Кандидат с необязательными password/clearPassword. @param string $saved Сохранённый секрет. @return string Секрет без обрезания пробелов. @throws ModuleProblem 422 при null/неверном типе/кодировке. */
    private static function password(array $input, string $saved): string
    {
        if (array_key_exists('password', $input)) {
            $value = $input['password'];
            if (!is_string($value) || strlen($value) > 4096 || str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')) self::fail('password', 'Недопустимое значение пароля.');
            if (($input['clearPassword'] ?? false) && $value !== '') self::fail('password', 'Выберите новый пароль либо удаление прежнего.');
            if ($value !== '') return $value;
        }
        return ($input['clearPassword'] ?? false) ? '' : $saved;
    }

    /** @param string $field Поле формы. @param string $message Безопасный текст. @return never Бросает 422 без исходного значения. */
    private static function fail(string $field, string $message): never
    {
        ModuleProblem::raise(422, 'VALIDATION_ERROR', 'Проверьте настройки внешней БД.', [$field => $message]);
    }
}
