<?php
declare(strict_types=1);
/** Извлекает публичные исходные контракты без загрузки приложения, БД и приватных конфигов. */

/** @param string $root Корень репозитория. @return list<string> Только исходники приложения и публичные примеры. */
function guide_source_paths(string $root): array
{
    $paths = [];
    foreach (['app', 'API', 'integrations/portal/svgu'] as $dir) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir));
        foreach ($files as $file) if ($file->isFile() && $file->getExtension() === 'php') $paths[] = $file->getPathname();
    }
    foreach (['public/index.php', 'router.php', 'scripts/sdo/directory.php', 'scripts/email-worker.php',
        'scripts/max-worker.php', 'scripts/migrate.php', 'config/sdo.example.php', 'config/integrations/sdo.example.php',
        'config/modules/events.example.php', 'config/modules/svgu.example.php',
        'scripts/sdo/portal-db-check.php', 'scripts/sdo/onec-bind.php', 'scripts/sdo/source-groups.php'] as $path) {
        if (is_file($root . '/' . $path)) $paths[] = $root . '/' . $path;
    }
    sort($paths, SORT_STRING);
    return array_values(array_unique($paths));
}

/** @param string $source Текст PHP. @return list<array> Токены с байтовыми смещениями, строками и видом. */
function guide_tokens(string $source): array
{
    $result = []; $offset = 0; $line = 1;
    foreach (token_get_all($source) as $token) {
        $text = is_array($token) ? $token[1] : $token;
        $result[] = ['id' => is_array($token) ? $token[0] : null, 'text' => $text, 'offset' => $offset, 'line' => $line];
        $offset += strlen($text); $line += substr_count($text, "\n");
    }
    return $result;
}

/** @param array $tokens Токены. @param int $start Открывающая скобка. @return int Индекс соответствующей закрывающей скобки. */
function guide_close(array $tokens, int $start): int
{
    $depth = 1;
    for ($i = $start + 1; $i < count($tokens); $i++) {
        if ($tokens[$i]['text'] === '{' || in_array($tokens[$i]['id'], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) $depth++;
        if ($tokens[$i]['text'] === '}' && --$depth === 0) return $i;
    }
    return $start;
}

/** @param array $tokens Токены PHP. @return list<array{name:string,start:int,end:int}> Диапазоны именованных классов/traits/interfaces. */
function guide_containers(array $tokens): array
{
    $out = [];
    foreach ($tokens as $i => $token) {
        if (!in_array($token['id'], [T_CLASS, T_TRAIT, T_INTERFACE], true)) continue;
        for ($j = $i + 1; $j < count($tokens) && $tokens[$j]['text'] !== '{'; $j++) {
            if ($tokens[$j]['id'] === T_STRING) { $name = $tokens[$j]['text']; break; }
        }
        if (!isset($name)) continue;
        while ($j < count($tokens) && $tokens[$j]['text'] !== '{') $j++;
        if ($j < count($tokens)) $out[] = ['name' => $name, 'start' => $j, 'end' => guide_close($tokens, $j)];
        unset($name);
    }
    return $out;
}

/** @param array $tokens Токены. @param int $at Индекс function. @return string Ближайший PHPDoc перед модификаторами/атрибутами. */
function guide_doc(array $tokens, int $at): string
{
    for ($i = $at - 1; $i >= 0 && $at - $i < 80; $i--) {
        if ($tokens[$i]['id'] === T_DOC_COMMENT) return $tokens[$i]['text'];
        if (in_array($tokens[$i]['text'], [';', '{', '}'], true)) break;
    }
    return '';
}

/** @param string $doc PHPDoc. @return array{summary:string,params:array,returns:string,throws:array,text:string} Исходный контракт без домыслов. */
function guide_doc_fields(string $doc): array
{
    $text = preg_replace('~^/\*\*|\*/$~', '', trim($doc));
    $text = trim(preg_replace('/^\s*\*\s?/m', '', $text));
    preg_match_all('/@param\s+(.+?)(?=\s+@\w+|$)/s', $text, $params);
    preg_match('/@return\s+(.+?)(?=\s+@\w+|$)/s', $text, $returns);
    preg_match_all('/@throws\s+(.+?)(?=\s+@\w+|$)/s', $text, $throws);
    $summary = trim(preg_split('/@\w+/', $text, 2)[0]);
    if ($summary === '' && isset($returns[1])) $summary = 'Контракт результата: ' . trim($returns[1]);
    return ['summary' => $summary, 'params' => array_map('trim', $params[1]), 'returns' => trim($returns[1] ?? ''),
        'throws' => array_map('trim', $throws[1]), 'text' => $text];
}

/** @param array $tokens PHP-токены. @param int $i function. @return ?array Проверенный диапазон только именованной функции. */
function guide_function_range(array $tokens, int $i): ?array
{
    $j = $i + 1;
    while (isset($tokens[$j]) && in_array($tokens[$j]['id'], [T_WHITESPACE, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG], true)) $j++;
    // PHP разрешает ключевое слово match в имени метода; token_get_all сохраняет T_MATCH.
    if (!in_array($tokens[$j]['id'] ?? null, [T_STRING, T_MATCH], true)) return null;
    $name = $tokens[$j]['text']; $paren = 0; $opened = false;
    for ($j++; $j < count($tokens); $j++) {
        if ($tokens[$j]['text'] === '(') { $paren++; $opened = true; }
        if ($tokens[$j]['text'] === ')') $paren--;
        if ($opened && $paren === 0 && in_array($tokens[$j]['text'], ['{', ';'], true)) break;
    }
    if ($j >= count($tokens)) return null;
    return ['name' => $name, 'start' => $i, 'body' => $j,
        'end' => $tokens[$j]['text'] === '{' ? guide_close($tokens, $j) : $j];
}

/** @param string $path Публичный PHP-исходник. @param string $root Корень. @return list<array> Именованные функции и методы с точными входами/выходами. */
function guide_php_symbols(string $path, string $root): array
{
    $source = file_get_contents($path); $tokens = guide_tokens($source); $containers = guide_containers($tokens); $out = [];
    foreach ($tokens as $i => $token) {
        if ($token['id'] !== T_FUNCTION || !($range = guide_function_range($tokens, $i))) continue;
        $container = '';
        foreach ($containers as $c) if ($i > $c['start'] && $i < $c['end']) $container = $c['name'];
        $end = $tokens[$range['end']]; $body = $tokens[$range['body']];
        $contract = guide_doc_fields(guide_doc($tokens, $i));
        $signature = substr($source, $token['offset'], $body['offset'] - $token['offset']);
        $bodyText = substr($source, $body['offset'], $end['offset'] + strlen($end['text']) - $body['offset']);
        preg_match_all('/\b(?:FROM|JOIN|INTO|UPDATE)\s+([a-z_]+)\b/i', $bodyText, $tables);
        preg_match_all('/(?<!function )\b([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $bodyText, $calls);
        $out[] = $contract + ['language' => 'php', 'name' => $range['name'], 'container' => $container,
            'symbol' => ($container ? $container . '::' : '') . $range['name'], 'file' => substr($path, strlen($root) + 1),
            'line' => $token['line'], 'endLine' => $end['line'], 'lines' => $end['line'] - $token['line'] + 1,
            'signature' => preg_replace('/\s+/', ' ', trim($signature)), 'tables' => array_values(array_unique($tables[1])),
            'calls' => array_values(array_diff(array_unique($calls[1]), ['if','for','foreach','while','switch','match','isset','empty','unset','catch']))];
    }
    return $out;
}

$root = dirname(__DIR__, 2); $symbols = [];
foreach (guide_source_paths($root) as $path) $symbols = array_merge($symbols, guide_php_symbols($path, $root));
echo json_encode(['php' => $symbols], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
