<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;
use PeopleProject\Portal\SourceCheck\PrivateSettings;
use PeopleProject\Events\Infrastructure\SourceSettings\{SourceConnectionFactory,SourceConnectionPolicy};
use PeopleProject\Svgu\Bridge\ModuleConfig;

/** Явные настройки CLI; ничего не берётся из веб-формы, URL или настроек чужого движка. */
final class Options
{
    /**
     * @param array $config Закрытый конфиг собственного модуля с sourceGroups и profiles.students.
     * @return array Проверенные включение/provider/лимиты/политика; null не означает разрешение.
     * @throws Failure При выключенном/неизвестном параметре. Файлы/сеть пока не читаются.
     */
    public static function read(array $config): array
    {
        $raw = $config['sourceGroups'] ?? [];
        $defaults = ['enabled' => false, 'groupProvider' => null, 'maxGroups' => 2000,
            'maxStudents' => 10000, 'allowApply' => false, 'allowRoster' => false];
        if (!is_array($raw) || array_diff(array_keys($raw), array_keys($defaults))) self::invalid();
        $value = $raw + $defaults;
        foreach (['enabled', 'allowApply', 'allowRoster'] as $key) if (!is_bool($value[$key])) self::invalid();
        if (!$value['enabled']) throw new Failure('CATALOGUE_DISABLED', 'Чтение списка групп явно не включено.', 3);
        if (!is_string($value['groupProvider']) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $value['groupProvider'])) self::invalid();
        foreach (['maxGroups' => 5000, 'maxStudents' => 50000] as $key => $max) {
            if (!is_int($value[$key]) || $value[$key] < 1 || $value[$key] > $max) self::invalid();
        }
        $root = ModuleConfig::documentRoot($config);
        if ($root === null) throw new Failure('DOCUMENT_ROOT_REQUIRED', 'Укажите действительный HTTP-корень для защиты конфигов.');
        return $value + ['documentRoot' => $root, 'profile' => self::profile($config)];
    }

    /**
     * @param array $options Результат read(). @param ?callable $connector Только fake PDO теста.
     * @return array{pdo:\PDO,fingerprint:string} Отдельное read-only соединение; пароль не возвращается.
     * @throws Failure|\Throwable Политика allowlist/TLS проверяется до открытия сети.
     */
    public static function connect(array $options, ?callable $connector = null): array
    {
        $p = $options['profile'];
        $settings = PrivateSettings::read($p['settingsFile'], $options['documentRoot']);
        if (!$settings['enabled']) throw new Failure('SOURCE_DISABLED', 'Источник выключен в закрытых настройках.', 3);
        $factory = new SourceConnectionFactory(new SourceConnectionPolicy($p['allowedHosts'], $p['allowPlaintextLoopback'], $p['caFile']), $connector);
        $fingerprint = hash('sha256', json_encode([$settings['host'], $settings['port'], $settings['database']], JSON_THROW_ON_ERROR));
        return ['pdo' => $factory->connect($settings), 'fingerprint' => $fingerprint];
    }

    /** @param array $config Доверенный server config. @return array Политика students без реквизитов. @throws Failure При отсутствии/null/неверных типах; файлов и сети нет. */
    private static function profile(array $config): array
    {
        $raw = $config['profiles']['students'] ?? [];
        $defaults = ['enabled' => false, 'settingsFile' => null, 'allowedHosts' => [], 'caFile' => null, 'allowPlaintextLoopback' => false];
        if (!is_array($raw) || array_diff(array_keys($raw), array_keys($defaults))) self::invalid();
        $p = $raw + $defaults;
        if ($p['enabled'] !== true) throw new Failure('PROFILE_DISABLED', 'Профиль students выключен; сеть не открывалась.', 3);
        if (!is_string($p['settingsFile']) || !is_array($p['allowedHosts']) || !array_is_list($p['allowedHosts'])
            || !is_bool($p['allowPlaintextLoopback']) || ($p['caFile'] !== null && !is_string($p['caFile']))) self::invalid();
        foreach ($p['allowedHosts'] as $host) if (!is_string($host) || $host === '') self::invalid();
        return $p;
    }

    /** @return never Безопасный отказ без исходных значений. */
    private static function invalid(): never
    {
        throw new Failure('CATALOGUE_CONFIG_INVALID', 'Неверные параметры sourceGroups или profiles.students.');
    }
}
