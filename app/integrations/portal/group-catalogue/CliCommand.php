<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;
use PeopleProject\Portal\SourceCheck\{PrivateSettings,CheckFailure};
use PeopleProject\Events\Http\ModuleProblem;
use PeopleProject\Svgu\Bridge\ModuleConfig;

/** Единственная CLI-граница: не возвращает ПДн строк людей, реквизиты и сырые ошибки БД. */
final class CliCommand
{
    /**
     * @param list<string> $args Аргументы без имени скрипта. @param string|false $path EVENTS_PORTAL_CONFIG из серверного окружения.
     * @param ?callable $sourceConnector Подмена теста. @param ?callable $targetConnector Подмена теста.
     * @return array{output:string,exit:int} Безопасный результат. Apply возможен только явными флагами/hash/allowApply.
     */
    public static function execute(array $args, string|false $path, ?callable $sourceConnector = null, ?callable $targetConnector = null): array
    {
        if ($args === ['--help']) return ['output' => self::help(), 'exit' => 0];
        $exit = 0;
        $text = false;
        try {
            $command = CommandOptions::parse($args);
            $text = $command['text'];
            if ($path === false || $path === '') throw new Failure('CONFIG_NOT_SET', 'Укажите EVENTS_PORTAL_CONFIG с закрытым конфигом модуля.');
            PrivateSettings::privateFile($path);
            ob_start();
            try { $config = ModuleConfig::load($path); } finally { ob_end_clean(); }
            $result = SyncService::run($config, $command, $sourceConnector, $targetConnector);
        } catch (Failure $error) {
            [$result, $exit] = [self::failure($error->reason, $error->getMessage(), $error->details), $error->exitStatus];
        } catch (CheckFailure $error) {
            [$result, $exit] = [self::failure($error->reason, $error->getMessage()), $error->exitStatus];
        } catch (ModuleProblem $error) {
            $known = ['SOURCE_HOST_NOT_ALLOWED', 'SOURCE_TLS_REQUIRED', 'SOURCE_TLS_NOT_CONFIGURED', 'SOURCE_UNAVAILABLE'];
            $code = in_array($error->errorCode, $known, true) ? $error->errorCode : 'SOURCE_CONFIG_INVALID';
            [$result, $exit] = [self::failure($code, 'Источник не разрешён или недоступен. Проверьте allowlist, TLS/CA и закрытые настройки.'), 2];
        } catch (\Throwable) {
            [$result, $exit] = [self::failure('SOURCE_SYNC_FAILED', 'Операция не завершена; частичные изменения не применены. Проверьте схему/доступность и закрытые настройки без публикации реквизитов.'), 5];
        }
        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        return ['output' => ($text ? '[' . ($result['code'] ?? ($result['ok'] ? 'OK' : 'FAILED')) . "]\n" : '') . $json, 'exit' => $exit];
    }

    /** @return string Справка без секретных аргументов, с явным отличием списка групп от чтения ПДн. */
    private static function help(): string
    {
        return "Внешние группы: EVENTS_PORTAL_CONFIG=/private/svgu.php bash scripts/php.sh scripts/sdo/source-groups.php [--list|--preview|--apply --hash HASH]\n"
            . "Состав (ПДн): --roster --group ИВТ-11 [--group ...] либо --roster --all-groups; preview по умолчанию.\n"
            . "Внешняя БД всегда только чтение. Apply меняет только свою БД под mutex и требует allowApply=true.\n"
            . "Коды:0 успешно;2 конфиг/аргументы;3 выключено;4 неполнота/конфликт;5 доступность/откат.\n";
    }

    /** @param string $code Фиксированный код. @param string $message Безопасный текст. @param array $details Только group labels/sourceRowID. @return array Без исключения/SQL/контактов. */
    private static function failure(string $code, string $message, array $details = []): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message, 'details' => $details, 'sourceWrites' => 0];
    }
}
