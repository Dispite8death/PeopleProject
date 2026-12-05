<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$directory = sys_get_temp_dir() . '/peopleproject-config-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$run = static function (string $path): array {
    $code = 'require ' . var_export(dirname(__DIR__) . '/app/bootstrap.php', true) . '; try { echo json_encode(app_config()); } catch (Throwable) { exit(42); }';
    $pipes = [];
    $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['POKEMON_CONFIG' => $path]);
    if (!is_resource($process)) throw new RuntimeException('Could not start configuration check.');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $output];
};
try {
    if ($run($directory . '/missing.json') !== [42, '']) throw new RuntimeException('Missing explicit settings must not fall back to public demo.');
    file_put_contents($directory . '/invalid.json', '{broken');
    if ($run($directory . '/invalid.json') !== [42, '']) throw new RuntimeException('Invalid settings must fail closed.');
    file_put_contents($directory . '/list.json', '[]');
    if ($run($directory . '/list.json') !== [42, '']) throw new RuntimeException('A list is not an application configuration.');
    file_put_contents($directory . '/missing-mode.json', '{}');
    if ($run($directory . '/missing-mode.json') !== [42, '']) throw new RuntimeException('Missing mode must not become public demo.');
    file_put_contents($directory . '/valid.json', '{"mode":"http","testMarker":true}');
    [$status, $output] = $run($directory . '/valid.json');
    if ($status !== 0 || (json_decode($output, true)['testMarker'] ?? false) !== true) throw new RuntimeException('Explicit valid settings were not loaded.');
    echo "PASS: 5 configuration checks (no database or network)\n";
} finally {
    foreach (glob($directory . '/*') as $path) unlink($path);
    rmdir($directory);
}
