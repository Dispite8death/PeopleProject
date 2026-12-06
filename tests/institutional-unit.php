<?php
declare(strict_types=1);
// Только синтетические данные; сети, БД и настоящих секретов в этом наборе нет.
$root = dirname(__DIR__);
$temporary = tempnam(sys_get_temp_dir(), 'sdo-unit-');
file_put_contents($temporary, json_encode(['mode' => 'http', 'portal' => ['mode' => 'sdo'], 'integrations' => ['cas' => [
    'enabled' => true, 'serverUrl' => 'https://sso.example.edu/cas',
    'serviceUrl' => 'https://portal.example.edu/api/v1/auth/institutional/callback', 'provider' => 'svgu-directory',
]]], JSON_THROW_ON_ERROR));
chmod($temporary, 0600);
putenv('POKEMON_CONFIG=' . $temporary);
require $root . '/app/bootstrap.php';
require $root . '/app/database.php';
require $root . '/app/integrations/directory/validate.php';
require $root . '/app/integrations/onec/auth.php';
require $root . '/app/integrations/cas/validate.php';
$checks = 0;

/** @param bool $condition Проверяемый факт. @param string $message Безопасная диагностика. @return void Увеличивает счётчик или прерывает набор. */
function sdo_check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

/** @param callable $operation Ожидаемо ошибочная операция. @param string $code Машинный код. @return void Проверяет ошибку без вывода входных данных. */
function sdo_error(callable $operation, string $code = 'VALIDATION_ERROR'): void
{
    try { $operation(); } catch (ApiProblem $error) {
        sdo_check($error->errorCode === $code, 'Unexpected domain error code.');
        return;
    }
    throw new RuntimeException('Expected operation to reject invalid input.');
}

try {
    $doc = json_decode(file_get_contents($root . '/examples/sdo/directory.example.json'), true, 64, JSON_THROW_ON_ERROR);
    $valid = directory_validate($doc);
    sdo_check(count($valid['groups']) === 1 && count($valid['users']) === 2, 'Canonical example must validate.');
    sdo_check($valid['users'][1]['enabled'] === true, 'Enabled is independent from password activation.');
    sdo_check(integration_hash(['a' => 1, 'b' => ['d' => 2, 'c' => 3]]) === integration_hash(['b' => ['c' => 3, 'd' => 2], 'a' => 1]), 'Object key order must not change operation identity.');
    sdo_check(integration_hash([1, 2]) !== integration_hash([2, 1]), 'List order remains significant.');
    foreach (['password', 'password_hash', 'token', 'active'] as $field) {
        $bad = $doc; $bad['users'][0][$field] = 'not-a-real-secret';
        sdo_error(fn() => directory_validate($bad));
    }
    foreach ([['admin'], ['leader'], ['student', 'teacher'], [], ['student', 'student'], ['curator', 'admin']] as $roles) {
        $bad = $doc; $bad['users'][0]['roles'] = $roles;
        sdo_error(fn() => directory_validate($bad));
    }
    foreach ([false, 'true', 1, null] as $complete) {
        $bad = $doc; $bad['complete'] = $complete;
        if ($complete === false) sdo_check(directory_validate($bad)['complete'] === false, 'Partial document is explicit.');
        else sdo_error(fn() => directory_validate($bad));
    }
    foreach (['externalId', 'login', 'email'] as $field) {
        $bad = $doc; $bad['users'][1][$field] = $bad['users'][0][$field];
        sdo_error(fn() => directory_validate($bad));
    }
    $bad = $doc; $bad['groups'][] = $bad['groups'][0];
    sdo_error(fn() => directory_validate($bad));
    $bad = $doc; $bad['users'][1]['groupExternalId'] = null;
    sdo_error(fn() => directory_validate($bad));
    foreach (['', ' with-space', "id\n", str_repeat('x', 121), false] as $id) sdo_error(fn() => integration_id($id, 'test'));
    sdo_check(integration_id('opaque-123', 'id') === 'opaque-123', 'Opaque identifier is preserved.');
    sdo_check(integration_url_valid('https://example.edu/export'), 'HTTPS source is accepted.');
    sdo_check(!integration_url_valid('http://example.edu/export', true), 'Loopback exception does not allow arbitrary HTTP.');
    sdo_check(!integration_url_valid('http://127.0.0.1/export'), 'HTTP loopback requires explicit permission.');
    sdo_check(integration_url_valid('http://127.0.0.1:19999/export', true), 'Explicit fake-server loopback works.');
    sdo_check(!integration_url_valid('https://name:secret@example.edu/export'), 'Credentials in URL are forbidden.');
    sdo_check(!integration_url_valid('file:///etc/passwd', true), 'Local file sources cannot enter HTTP adapter.');
    sdo_check(cas_configured(), 'Synthetic CAS configuration is valid.');
    $_SESSION = [];
    $login = cas_begin_login();
    sdo_check(str_starts_with($login, 'https://sso.example.edu/cas/login?service='), 'CAS start uses configured server only.');
    $state = $_SESSION['institutional_login']['state'];
    sdo_check(strlen($state) === 64, 'CAS browser state has 256 random bits.');
    $callback = cas_consume_callback(['state' => $state, 'ticket' => 'ST-synthetic-only']);
    sdo_check(str_ends_with($callback['service'], '?state=' . $state), 'Validation service is identical to the browser flow.');
    sdo_error(fn() => cas_consume_callback(['state' => $state, 'ticket' => 'ST-synthetic-only']), 'CAS_VALIDATION_FAILED');
    cas_begin_login();
    sdo_error(fn() => cas_consume_callback(['state' => 'wrong', 'ticket' => 'ST-synthetic-only']), 'CAS_VALIDATION_FAILED');
    cas_begin_login(); $_SESSION['institutional_login']['expires'] = time();
    sdo_error(fn() => cas_consume_callback(['state' => $_SESSION['institutional_login']['state'], 'ticket' => 'ST-synthetic-only']), 'CAS_VALIDATION_FAILED');
    $prefix = '<cas:serviceResponse xmlns:cas="http://www.yale.edu/tp/cas">';
    $suffix = '</cas:serviceResponse>';
    $xml = $prefix . '<cas:authenticationSuccess><cas:user>student-example-01</cas:user></cas:authenticationSuccess>' . $suffix;
    sdo_check(cas_parse_principal($xml) === 'student-example-01', 'CAS extracts the principal, not email attributes.');
    foreach ([$prefix . '<cas:authenticationFailure code="INVALID_TICKET"/>' . $suffix,
        str_replace('student-example-01', 'invalid principal', $xml),
        str_replace('</cas:user>', '</cas:user><cas:user>other</cas:user>', $xml),
        str_replace('http://www.yale.edu/tp/cas', 'https://untrusted.example/namespace', $xml),
        '<!DOCTYPE x [<!ENTITY leak SYSTEM "file:///etc/passwd">]>' . $xml,
        str_repeat(' ', 65537), 'not xml'] as $case => $invalid) {
        try { cas_parse_principal($invalid); throw new RuntimeException('Bad CAS XML accepted: case ' . $case); }
        catch (ApiProblem $error) { sdo_check(in_array($error->errorCode, ['CAS_VALIDATION_FAILED', 'VALIDATION_ERROR'], true), 'Bad CAS XML must fail closed.'); }
    }
    $command = json_decode(file_get_contents($root . '/examples/sdo/onec-request.example.json'), true, 64, JSON_THROW_ON_ERROR);
    sdo_check(onec_validate($command)['schemaVersion'] === 1, '1C example envelope validates.');
    foreach (['authorId', 'userId', 'roles'] as $field) {
        $bad = $command; $bad[$field] = 'not-used'; sdo_error(fn() => onec_validate($bad));
    }
    $bad = $command; $bad['request']['groupIds'] = ['internal-id-spoof']; sdo_error(fn() => onec_validate($bad));
    sdo_check(PHP_VERSION_ID >= 80500, 'Tests execute on PHP 8.5 or newer.');
    echo "PASS: $checks institutional unit checks (no database/network)\n";
} finally { unlink($temporary); }
