<?php
declare(strict_types=1);

namespace PeopleProject\Svgu\Bridge;

use RuntimeException;

/** Статический список функций/классов нашего домена до require; PHP-исходники не выполняются. */
final class LegacySymbols
{
    /**
     * Проверяет объявления во всём собственном app, учитывая namespace, отступы и методы классов.
     * @param string $directory Проверенный каталог app ПОКЕМОН, не путь из HTTP.
     * @return array{functions:list<string>,classes:list<string>} Полные имена без запуска autoload движка.
     * @throws RuntimeException При недоступном исходнике. Никаких сетевых обращений или изменений файлов.
     */
    public static function scan(string $directory): array
    {
        $result = ['functions' => [], 'classes' => []];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') continue;
            $source = file_get_contents($file->getPathname());
            if ($source === false) throw new RuntimeException('Не удалось проверить доменные объявления.');
            $symbols = self::parse(token_get_all($source));
            foreach ($result as $kind => $_) array_push($result[$kind], ...$symbols[$kind]);
        }
        foreach ($result as $kind => $names) $result[$kind] = array_values(array_unique($names));
        return $result;
    }

    /**
     * Читает лексемы, а не строки: комментарии, class::class и анонимные функции не становятся объявлениями.
     * @param array $tokens Результат token_get_all только собственного файла.
     * @return array{functions:list<string>,classes:list<string>} Объявленные имена с namespace.
     */
    private static function parse(array $tokens): array
    {
        $result = ['functions' => [], 'classes' => []];
        $namespace = '';
        $depth = 0;
        $classes = [];
        $pendingClass = false;
        $namespaceDepth = null;
        foreach ($tokens as $index => $token) {
            if ($token === '{') {
                $depth++;
                if ($pendingClass) $classes[] = $depth;
                $pendingClass = false;
            } elseif ($token === '}') {
                if (end($classes) === $depth) array_pop($classes);
                if ($namespaceDepth === $depth) {
                    $namespace = '';
                    $namespaceDepth = null;
                }
                $depth--;
            }
            if (!is_array($token)) continue;
            if (in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) $depth++;
            if ($token[0] === T_NAMESPACE) {
                [$namespace, $block] = self::namespaceName($tokens, $index + 1);
                $namespaceDepth = $block ? $depth + 1 : null;
            }
            if (in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                $next = self::next($tokens, $index + 1);
                $previous = self::previous($tokens, $index - 1);
                $pendingClass = is_array($next) && $next[0] === T_STRING || is_array($previous) && $previous[0] === T_NEW;
                if (is_array($next) && $next[0] === T_STRING) $result['classes'][] = $namespace . $next[1];
            }
            if ($token[0] === T_FUNCTION && !$classes) {
                $next = self::next($tokens, $index + 1, true);
                if (is_array($next) && $next[0] === T_STRING) $result['functions'][] = $namespace . $next[1];
            }
        }
        return $result;
    }

    /** @param array $tokens Лексемы. @param int $start Начало. @return array{string,bool} Namespace с завершающим slash и признак блока. */
    private static function namespaceName(array $tokens, int $start): array
    {
        $name = '';
        for ($i = $start; $i < count($tokens); $i++) {
            $token = $tokens[$i];
            if ($token === ';' || $token === '{') return [$name === '' ? '' : $name . '\\', $token === '{'];
            if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) $name .= $token[1];
        }
        return ['', false];
    }

    /** @param array $tokens Лексемы. @param int $index Индекс. @param bool $skipReference Пропустить & перед именем функции. @return array|string|null Следующая значимая лексема. */
    private static function next(array $tokens, int $index, bool $skipReference = false): array|string|null
    {
        for (; $index < count($tokens); $index++) {
            $token = $tokens[$index];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
            if ($skipReference && ($token === '&' || is_array($token) && $token[1] === '&')) continue;
            return $token;
        }
        return null;
    }

    /** @param array $tokens Лексемы. @param int $index Индекс. @return array|string|null Предыдущая значимая лексема. */
    private static function previous(array $tokens, int $index): array|string|null
    {
        for (; $index >= 0; $index--) {
            $token = $tokens[$index];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
            return $token;
        }
        return null;
    }
}
