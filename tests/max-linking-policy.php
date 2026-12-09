<?php
declare(strict_types=1);

/** Проверяет выключенную привязку до любого SQL; конфиг этого процесса содержит только fake MAX. */
require dirname(__DIR__) . '/app/backend/max-link.php';

class LinkingNoQueryPDO extends PDO
{
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        throw new RuntimeException('Disabled profile linking must not read/write a database.');
    }
}

$expected = ($argv[1] ?? '') === 'enabled';
if (max_profile_linking_enabled() !== $expected) throw new RuntimeException('Incorrect linking feature policy.');
$checks = 1;
if (!$expected) {
    $db = new LinkingNoQueryPDO();
    $reply = max_link_from_code($db, '123456789', '123456789012');
    if (!str_contains($reply, 'выключена')) throw new RuntimeException('Disabled bot code consumption was not rejected.');
    $checks++;
    try {
        max_issue_code($db, ['consent' => true]);
        throw new RuntimeException('Disabled code issue unexpectedly succeeded.');
    } catch (ApiProblem $error) {
        if ($error->errorCode !== 'MAX_LINKING_DISABLED') throw $error;
        $checks++;
    }
}
echo "PASS: $checks MAX linking policy checks (no database/network)\n";
