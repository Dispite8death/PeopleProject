<?php
declare(strict_types=1);
namespace PeopleProject\Portal\SourceCheck;
use PeopleProject\Events\Http\ModuleProblem;
use PeopleProject\Events\Infrastructure\SourceSettings\{SourceConnectionPolicy,SourceConnectionFactory};
use PeopleProject\Svgu\Bridge\ModuleConfig;

/** Одна проверка одного источника: без импорта, создания таблиц, студентов и публичного HTTP-входа. */
final class DatabaseProbe
{
    /**
     * @param array $config Доверенные серверные настройки; отключённый профиль не читает settingsFile.
     * @param string $profile Только students/lk/schedule; прочее отклоняется до сети.
     * @param ?callable $connector Подмена PDO исключительно для локальных тестов; null — native PDO.
     * @return array{result:array,exit:int} Безопасный результат, пригодный для JSON и текста.
     * Все исключения преобразуются без SQL/пароля/стека; БД и файлы не изменяются.
     */
    public static function run(array $config, string $profile, ?callable $connector = null): array
    {
        try {
            self::assertProfile($profile);
            $options = self::profile($config, $profile);
            if ($profile === 'schedule') throw new CheckFailure('SCHEMA_UNKNOWN', 'Схема расписания не предоставлена; подключение не выполнялось.', 3);
            $root = ModuleConfig::documentRoot($config);
            if ($root === null) throw new CheckFailure('DOCUMENT_ROOT_REQUIRED', 'Укажите реальный HTTP-корень ЛК для проверки закрытого хранения.');
            $settings = PrivateSettings::read($options['settingsFile'], $root);
            if (!$settings['enabled']) throw new CheckFailure('SOURCE_DISABLED', 'Источник выключен в закрытых настройках.', 3);
            $factory = new SourceConnectionFactory(new SourceConnectionPolicy($options['allowedHosts'],
                $options['allowPlaintextLoopback'], $options['caFile']), $connector);
            $pdo = $factory->connect($settings);
            if ((string)$pdo->query('SELECT 1')->fetchColumn() !== '1') throw new CheckFailure('SOURCE_UNAVAILABLE', 'Источник не подтвердил доступность.', 5);
            $version = self::version((string)$pdo->query('SELECT VERSION()')->fetchColumn());
            $details = SchemaInspector::inspect($pdo, $profile) + ['server' => $version];
            return self::response($profile, 'OK', 'Соединение и чтение подтверждённых полей проверены.', 0, $details);
        } catch (CheckFailure $error) {
            return self::response($profile, $error->reason, $error->getMessage(), $error->exitStatus, $error->details);
        } catch (\InvalidArgumentException) {
            return self::response($profile, 'PROFILE_CONFIG_INVALID', 'Укажите существующий HTTP-корень и корректную серверную конфигурацию.', 2);
        } catch (ModuleProblem $error) {
            return self::moduleError($profile, $error);
        } catch (\Throwable) {
            return self::response($profile, 'CHECK_FAILED', 'Проверка не завершена. Проверьте закрытые настройки, права SELECT и журнал сервера без вывода реквизитов.', 5);
        }
    }

    /** @param string $profile Имя CLI-профиля. @return void Не читает файлы/сеть. @throws CheckFailure При неизвестном имени. */
    public static function assertProfile(string $profile): void
    {
        if (!in_array($profile, ['students', 'lk', 'schedule'], true)) throw new CheckFailure('PROFILE_INVALID', 'Выберите students, lk или schedule.');
    }

    /**
     * @param array $config Серверная композиция. @param string $profile Проверенный enum.
     * @return array Профиль с явными типами; отсутствие/null settingsFile означает ненастроенный источник.
     * @throws CheckFailure При выключенном профиле/неверных типах; соединений нет.
     */
    private static function profile(array $config, string $profile): array
    {
        $value = $config['profiles'][$profile] ?? [];
        if (!is_array($value)) throw new CheckFailure('PROFILE_CONFIG_INVALID', 'Неверные серверные параметры профиля.');
        if (($value['enabled'] ?? false) !== true) throw new CheckFailure('PROFILE_DISABLED', 'Профиль выключен; подключение не выполнялось.', 3);
        if ($profile === 'schedule') return $value;
        $value += ['settingsFile' => null, 'allowedHosts' => [], 'caFile' => null, 'allowPlaintextLoopback' => false];
        if ($value['settingsFile'] === null) throw new CheckFailure('PROFILE_NOT_CONFIGURED', 'Закрытый файл источника ещё не задан.', 3);
        if (!is_string($value['settingsFile']) || !is_array($value['allowedHosts']) || !array_is_list($value['allowedHosts'])
            || !is_bool($value['allowPlaintextLoopback']) || ($value['caFile'] !== null && !is_string($value['caFile']))) {
            throw new CheckFailure('PROFILE_CONFIG_INVALID', 'Неверные серверные параметры профиля.');
        }
        foreach ($value['allowedHosts'] as $host) {
            if (!is_string($host) || $host === '') throw new CheckFailure('PROFILE_CONFIG_INVALID', 'Allowlist должен содержать только согласованные имена/IP.');
        }
        return $value;
    }

    /** @param string $raw Версия сервера, не возвращаемая целиком. @return array Только семейство и числовая версия без сборочных/host-данных. */
    private static function version(string $raw): array
    {
        preg_match('/^(\d+\.\d+(?:\.\d+)?)/', $raw, $match);
        return ['family' => stripos($raw, 'mariadb') !== false ? 'MariaDB' : 'MySQL-compatible', 'version' => $match[1] ?? 'unknown'];
    }

    /** @param string $profile Проверенный профиль. @param ModuleProblem $error Безопасная ошибка общего адаптера. @return array Результат без исходных полей/значений исключения. */
    private static function moduleError(string $profile, ModuleProblem $error): array
    {
        $known = ['SOURCE_HOST_NOT_ALLOWED', 'SOURCE_TLS_REQUIRED', 'SOURCE_TLS_NOT_CONFIGURED', 'SOURCE_UNAVAILABLE'];
        $code = in_array($error->errorCode, $known, true) ? $error->errorCode : 'PROFILE_CONFIG_INVALID';
        $message = match ($code) {
            'SOURCE_HOST_NOT_ALLOWED' => 'Согласованный allowlist запрещает этот хост; соединение не открывалось.',
            'SOURCE_TLS_REQUIRED', 'SOURCE_TLS_NOT_CONFIGURED' => 'Нужны TLS и доверенный CA; открытый TCP разрешается только для loopback-теста.',
            'SOURCE_UNAVAILABLE' => 'Источник недоступен. Проверьте сеть, TLS и отдельные права чтения.',
            default => 'Закрытые настройки имеют неверный формат.',
        };
        return self::response($profile, $code, $message, $code === 'SOURCE_UNAVAILABLE' ? 5 : 2);
    }

    /**
     * @param string $profile Проверенный enum. @param string $code Фиксированный машинный код.
     * @param string $message Заранее заданный безопасный текст. @param int $exit Код завершения.
     * @param array $details Только известные поля/счётчики; null и отсутствие сохраняют свой смысл.
     * @return array JSON-safe DTO; не пишет в сеть/файлы и не раскрывает реквизиты.
     */
    private static function response(string $profile, string $code, string $message, int $exit, array $details = []): array
    {
        return ['result' => ['ok' => $exit === 0, 'profile' => $profile, 'code' => $code, 'message' => $message, 'details' => $details], 'exit' => $exit];
    }
}
