<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** Строгие аргументы CLI без паролей/номеров студентов и без неявного режима записи. */
final class CommandOptions
{
    /**
     * @param list<string> $args --list|--preview|--apply --hash HASH; --roster (--group NAME...|--all-groups); --json|--text.
     * @return array mode/roster/all/groups/hash/text. @throws Failure До чтения конфигов/открытия сети.
     */
    public static function parse(array $args): array
    {
        $value = ['mode' => 'preview', 'roster' => false, 'all' => false, 'groups' => [], 'hash' => null, 'text' => false];
        $modeSet = false;
        for ($i = 0; $i < count($args); ++$i) {
            $arg = $args[$i];
            if (in_array($arg, ['--list', '--preview', '--apply'], true)) {
                if ($modeSet) self::invalid();
                $value['mode'] = substr($arg, 2);
                $modeSet = true;
            } elseif ($arg === '--roster') $value['roster'] = true;
            elseif ($arg === '--all-groups') $value['all'] = true;
            elseif ($arg === '--text') $value['text'] = true;
            elseif ($arg === '--json') $value['text'] = false;
            elseif ($arg === '--hash') {
                if ($value['hash'] !== null || !preg_match('/^[a-fA-F0-9]{64}$/D', $args[++$i] ?? '')) self::invalid();
                $value['hash'] = strtolower($args[$i]);
            } elseif ($arg === '--group') {
                $label = Labels::normalize($args[++$i] ?? null);
                if ($label === null || count($value['groups']) >= 5000) self::invalid();
                $value['groups'][] = $label;
            } else self::invalid();
        }
        $value['groups'] = array_values(array_unique($value['groups']));
        sort($value['groups'], SORT_STRING);
        if (($value['mode'] === 'apply') !== ($value['hash'] !== null)) self::invalid();
        if ($value['roster'] !== (bool)($value['groups'] || $value['all']) || ($value['all'] && $value['groups'])) self::invalid();
        if ($value['mode'] === 'list' && $value['roster']) self::invalid();
        return $value;
    }

    /** @return never Только фиксированная справка, без исходных аргументов. */
    private static function invalid(): never
    {
        throw new Failure('ARGUMENTS_INVALID', 'Допустимо: [--list|--preview|--apply --hash HASH] [--roster (--group NAME...|--all-groups)] [--json|--text].');
    }
}
