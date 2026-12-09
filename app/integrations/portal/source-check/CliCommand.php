<?php
declare(strict_types=1);
namespace PeopleProject\Portal\SourceCheck;
use PeopleProject\Svgu\Bridge\ModuleConfig;

/** CLI-композиция: путь к закрытому конфигу приходит только из окружения серверного процесса. */
final class CliCommand
{
    /**
     * @param array<string> $arguments Аргументы без имени файла: профиль и необязательный --text/--json.
     * @param string|false $configPath EVENTS_PORTAL_CONFIG, не query/header/cookie; false/пусто — нет конфига.
     * @return array{output:string,exit:int} Готовый безопасный отчёт без паролей/DSN/исключений.
     * Команда не меняет конфиги/БД; --help и неверные аргументы вообще не читают конфиг.
     */
    public static function execute(array $arguments, string|false $configPath): array
    {
        if ($arguments === ['--help']) return ['output' => self::help(), 'exit' => 0];
        $profile = $arguments[0] ?? '';
        $text = ($arguments[1] ?? '--json') === '--text';
        try {
            DatabaseProbe::assertProfile($profile);
            if (count($arguments) > 2 || !in_array($arguments[1] ?? '--json', ['--json', '--text'], true)) {
                throw new CheckFailure('ARGUMENTS_INVALID', 'Допустимо: students|lk|schedule [--json|--text].');
            }
            if ($configPath === false || $configPath === '') throw new CheckFailure('CONFIG_NOT_SET', 'Задайте EVENTS_PORTAL_CONFIG — абсолютный путь к закрытой серверной конфигурации.');
            PrivateSettings::privateFile($configPath);
            $config = ModuleConfig::load($configPath);
            $result = DatabaseProbe::run($config, $profile);
        } catch (CheckFailure $error) {
            $result = self::failure($profile, $error->reason, $error->getMessage(), $error->exitStatus);
        } catch (\Throwable) {
            $result = self::failure($profile, 'CONFIG_INVALID', 'Серверная конфигурация недоступна или неверна.', 2);
        }
        $output = $text ? self::text($result['result']) : json_encode($result['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        return ['output' => $output, 'exit' => $result['exit']];
    }

    /** @return string Справка без секретных параметров; CLI не принимает пароль через аргументы. */
    private static function help(): string
    {
        return "Проверка источников ЛК (только чтение, без строк людей)\n"
            . "EVENTS_PORTAL_CONFIG=/private/svgu.php bash scripts/php.sh scripts/sdo/portal-db-check.php students|lk|schedule [--json|--text]\n"
            . "Коды: 0 — проверено; 2 — конфиг/политика; 3 — выключено/не настроено; 4 — схема; 5 — доступность.\n";
    }

    /** @param array $result Безопасный DTO probe. @return string Понятное объяснение и те же metadata, что в JSON. */
    private static function text(array $result): string
    {
        $output = '[' . $result['code'] . '] ' . $result['message'] . "\n";
        if ($result['details']) $output .= json_encode($result['details'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        return $output;
    }

    /**
     * @param string $profile Имя профиля; неизвестное значение заменяется null.
     * @param string $code Фиксированный код. @param string $message Заранее заданное объяснение.
     * @param int $exit Код завершения. @return array Безопасный отказ без данных настроек; побочных эффектов нет.
     */
    private static function failure(string $profile, string $code, string $message, int $exit): array
    {
        $known = in_array($profile, ['students', 'lk', 'schedule'], true) ? $profile : null;
        return ['result' => ['ok' => false, 'profile' => $known, 'code' => $code, 'message' => $message, 'details' => []], 'exit' => $exit];
    }
}
