<?php
declare(strict_types=1);

/**
 * Копирует только СОБСТВЕННЫЕ файлы в отдельный синтетический documentRoot.
 * @param string $source Собственная заготовка. @param string $target Изолированный временный каталог.
 * @return void Не изменяет и не копирует конфиги исходного движка; не выполняет PHP.
 */
function svgu_copy_own(string $source, string $target): void
{
    if (!is_dir($target)) mkdir($target, 0700, true);
    foreach (new DirectoryIterator($source) as $item) {
        if ($item->isDot()) continue;
        $path = $target . '/' . $item->getFilename();
        if ($item->isDir()) svgu_copy_own($item->getPathname(), $path);
        else copy($item->getPathname(), $path);
    }
}

/** @param string $path Только созданный тестом временный каталог. @return void Удаляет синтетический overlay, не проходит по symlink. */
function svgu_remove_fixture(string $path): void
{
    foreach (new DirectoryIterator($path) as $item) {
        if ($item->isDot()) continue;
        if ($item->isDir() && !$item->isLink()) svgu_remove_fixture($item->getPathname());
        else unlink($item->getPathname());
    }
    rmdir($path);
}

/**
 * Сверяет SHA всех исходных файлов движка, включая неисполняемые приватные конфиги, не выводя их содержимое.
 * @param string $original Read-only original. @param string $manifest Подготовленный root манифест.
 * @return int Число совпавших файлов. @throws RuntimeException При любом изменении/отсутствии.
 */
function svgu_verify_original(string $original, string $manifest): int
{
    $data = json_decode(file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
    foreach ($data['files'] as $entry) {
        if (hash_file('sha256', $original . '/' . $entry['path']) !== $entry['sha256']) {
            throw new RuntimeException('Original engine SHA mismatch; no private content printed.');
        }
    }
    return count($data['files']);
}

/**
 * Вызывает настоящий Router->Controller->View с синтетическими HTTP-полями, без настоящего index/config/Model.
 * @param string $uri Локальный URI. @param string $method HTTP-метод. @param array $input Поля формы.
 * @param string $accept Формат ответа. @return array{int,string} Статус и body без запуска браузера/сети.
 */
function svgu_native_request(string $uri, string $method = 'GET', array $input = [], string $accept = 'text/html'): array
{
    $_SERVER = ['REQUEST_URI' => $uri, 'REQUEST_METHOD' => $method, 'HTTP_ACCEPT' => $accept,
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
    $_POST = $input;
    $_GET = ['guid' => 'forged-by-browser', 'configFile' => '/tmp/forged-config.php'];
    http_response_code(200);
    ob_start();
    (new application\core\Router())->run();
    return [http_response_code(), ob_get_clean()];
}
