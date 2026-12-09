<?php
declare(strict_types=1);

/** CLI-unit публичных шаблонов: только чтение/валидация + инъекция fake PDO, без соединения. */
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__, 2);
require $root . '/app/bootstrap.php';
require $root . '/app/integrations/portal/group-catalogue/bootstrap.php';

/** Типовой PDO-порт для проверки конфигурации Destination; конструктор не открывает соединения. */
final class DistributionExamplePdo extends PDO
{
    /** @return void Не вызывает native PDO и не исполняет SQL. */
    public function __construct() {}
}

$temp = sys_get_temp_dir() . '/distribution-examples-' . bin2hex(random_bytes(6));
mkdir($temp, 0700);
mkdir($temp . '/public', 0700);
try {
    $external = json_decode(file_get_contents(__DIR__ . '/examples/external-source.example.json'), true, 32, JSON_THROW_ON_ERROR);
    $source = $temp . '/source.json';
    file_put_contents($source, json_encode($external, JSON_THROW_ON_ERROR));
    chmod($source, 0600);
    $settings = PeopleProject\Portal\SourceCheck\PrivateSettings::read($source, $temp . '/public');
    if ($settings['enabled'] !== false || $settings['tls'] !== true || $settings['password'] !== '') throw new RuntimeException('Disabled source example invalid.');
    $runtime = json_decode(file_get_contents(__DIR__ . '/examples/svgu-runtime.example.json'), true, 32, JSON_THROW_ON_ERROR);
    configuration_validate($runtime);
    if ($runtime['mail']['enabled'] || $runtime['max']['enabled'] || $runtime['max']['profileLinkingEnabled']
        || $runtime['integrations']['onec']['enabled'] || $runtime['integrations']['directory']['enabled'] || $runtime['integrations']['cas']['enabled']) {
        throw new RuntimeException('Runtime examples must be disabled.');
    }
    if (!array_key_exists('dailyLimit', $runtime['mail']) || $runtime['mail']['dailyLimit'] !== null) {
        throw new RuntimeException('University SMTP runtime must explicitly disable the application quota.');
    }
    $destination = $temp . '/runtime.json';
    file_put_contents($destination, json_encode($runtime, JSON_THROW_ON_ERROR));
    chmod($destination, 0600);
    $result = PeopleProject\Portal\GroupCatalogue\Destination::open(['appConfigFile' => $destination],
        ['documentRoot' => $temp . '/public', 'groupProvider' => $runtime['integrations']['onec']['groupProvider']],
        static fn(array $database): PDO => new DistributionExamplePdo());
    if (!$result['pdo'] instanceof DistributionExamplePdo || !is_string($result['fingerprint'])) throw new RuntimeException('Runtime destination example invalid.');
    echo "PASS public source wrapper and runtime JSON examples (no DB/network)\n";
} finally {
    foreach (glob($temp . '/*.json') as $file) unlink($file);
    rmdir($temp . '/public');
    rmdir($temp);
}
