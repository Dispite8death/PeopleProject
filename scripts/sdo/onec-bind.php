<?php
declare(strict_types=1);

/** Только операторский CLI: явный конфиг и существующий teacher; HTTP не предоставляет такой команды. */
if (PHP_SAPI !== 'cli') exit(1);
$options = getopt('', ['source:', 'platform-user:', 'user:', 'confirm', 'allow-adapter-id']);
if (!isset($options['source'], $options['platform-user'], $options['user'], $options['confirm']) || !getenv('POKEMON_CONFIG')) {
    fwrite(STDERR, "Нужны POKEMON_CONFIG и --source=... --platform-user=UUID --user=existing-id --confirm.\n");
    exit(2);
}
require dirname(__DIR__, 2) . '/app/database.php';
require dirname(__DIR__, 2) . '/app/integrations/onec/teacher-identity.php';
try {
    $result = onec_teacher_bind(database(), (string)$options['source'], (string)$options['platform-user'], (string)$options['user'], isset($options['allow-adapter-id']));
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
} catch (ApiProblem $error) {
    fwrite(STDERR, $error->errorCode . ': ' . $error->getMessage() . "\n");
    exit(3);
} catch (Throwable) {
    fwrite(STDERR, "Привязка не выполнена: проверьте закрытый конфиг и схему БД.\n");
    exit(1);
}
