<?php
declare(strict_types=1);

function app_config(): array
{
    static $config;
    if ($config === null) {
        $explicitPath = getenv('POKEMON_CONFIG');
        $path = $explicitPath ?: dirname(__DIR__) . '/config/local.json';
        if (!is_file($path)) {
            if ($explicitPath) throw new RuntimeException('The configured application settings file is unavailable.');
            $path = dirname(__DIR__) . '/config/example.json';
        }
        $source = file_get_contents($path);
        if ($source === false) throw new RuntimeException('The application settings file cannot be read.');
        if (!json_decode($source, false, 512, JSON_THROW_ON_ERROR) instanceof stdClass) throw new RuntimeException('The application settings must be a JSON object.');
        $config = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
        if (!in_array($config['mode'] ?? null, ['http', 'demo'], true)) throw new RuntimeException('The application mode is invalid.');
    }
    return $config;
}

date_default_timezone_set('Asia/Magadan');
