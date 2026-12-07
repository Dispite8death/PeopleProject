<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/modules/events/autoload.php';
use PeopleProject\Events\Http\ModuleProblem;
use PeopleProject\Events\Infrastructure\SourceSettings\{SourceConfig,FileSettingsStore,SourceConnectionPolicy,SourceConnectionFactory,ExternalSourceSettings};

/** Синтетический PDO без сокетов: доказывает порядок политик и отсутствие чтения студенческих строк в probe. */
final class SourceProbePDO extends PDO
{
    public array $queries = [];
    public function __construct(private readonly bool $encrypted = true) {}
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        if (str_starts_with($query, 'SHOW SESSION STATUS')) return new SourceProbeStatement([['Value' => $this->encrypted ? 'TLS_FAKE' : '']]);
        if (str_contains($query, 'information_schema.COLUMNS')) return new SourceProbeStatement([['COLUMN_NAME'=>'id'],['COLUMN_NAME'=>'group'],['COLUMN_NAME'=>'email']]);
        if (str_contains($query, 'WHERE 1=0')) return new SourceProbeStatement([]);
        throw new RuntimeException('Unexpected fixture query');
    }
}

/** Строки только metadata/fake TLS, никакой университетской базы. */
final class SourceProbeStatement extends PDOStatement
{
    public function __construct(private readonly array $rows) {}
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return $this->rows[0] ?? false; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $mode === PDO::FETCH_COLUMN ? array_map(fn($r)=>array_values($r)[0],$this->rows) : $this->rows; }
}

$checks = 0;
function source_check(bool $value, string $message): void { global $checks; if (!$value) throw new RuntimeException($message); $checks++; }
function source_error(callable $run, int $status, ?string $code = null): ModuleProblem
{
    try { $run(); } catch (ModuleProblem $e) {
        source_check($e->status === $status && ($code === null || $e->errorCode === $code), 'Unexpected safe error contract');
        return $e;
    }
    throw new RuntimeException('Expected safe rejection');
}
function source_remove(string $path): void
{
    if (is_link($path) || is_file($path)) { unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (new DirectoryIterator($path) as $item) if (!$item->isDot()) source_remove($item->getPathname());
    rmdir($path);
}

/** Проверяет поля, disabled draft и различие отсутствия/null/пароля=keep. */
function source_validation_cases(): void
{
    $base = SourceConfig::defaults();
    source_check($base['enabled'] === false && $base['tls'] === true, 'Source defaults must be disabled and encrypted');
    foreach (['127.0.0.1','::1','db.example.test'] as $host) source_check(SourceConfig::validHost($host), 'Valid host rejected');
    foreach (['localhost','https://db.example.test','host;port=22',"host\n",'host/path','user@host'] as $host) source_check(!SourceConfig::validHost($host), 'Unsafe/ambiguous host accepted');
    foreach (['enabled'=>null,'tls'=>'true','port'=>'3306','host'=>['wrong'],'database'=>'db;host=x','username'=>"u\n",'password'=>null,'clearPassword'=>1,'unknown'=>'x'] as $key=>$bad) {
        source_error(fn()=>SourceConfig::candidate([$key=>$bad],$base),422);
    }
    $saved = SourceConfig::candidate(['password'=>'test-only- pa;ss"word '],$base);
    source_check(SourceConfig::candidate([], $saved)['password'] === $saved['password'], 'Absent password must retain secret');
    source_check(SourceConfig::candidate(['password'=>''], $saved)['password'] === $saved['password'], 'Empty password must retain secret');
    source_check(SourceConfig::candidate(['clearPassword'=>true], $saved)['password'] === '', 'Explicit clear must remove secret');
    source_error(fn()=>SourceConfig::candidate(['clearPassword'=>true,'password'=>'new'], $saved),422);
    source_error(fn()=>SourceConfig::candidate(['enabled'=>true], $base),422);
    source_check(!array_key_exists('password', SourceConfig::publicView($saved)), 'Public config leaked password key');
}

/** Проверяет file store, dry-run, закрытые права и allowlist до fake connector. */
function source_service_cases(string $folder): void
{
    $store = new FileSettingsStore($folder.'/private/source.json', $folder.'/public');
    $calls = 0;
    $pdo = new SourceProbePDO();
    $connector = function(array $settings,array $options) use (&$calls,$pdo): PDO { $calls++; source_check($options[PDO::ATTR_EMULATE_PREPARES] === false,'Native prepares required'); return $pdo; };
    $denied = new ExternalSourceSettings($store,new SourceConnectionFactory(new SourceConnectionPolicy(),$connector));
    source_check($denied->publicSettings()['hasPassword'] === false && !file_exists($folder.'/private'), 'Reading missing settings must not write');
    $input = ['enabled'=>false,'host'=>'127.0.0.1','port'=>13327,'database'=>'source_test','username'=>'source_reader','password'=>'test-only-private','tls'=>false];
    $denied->save($input);
    source_check($calls === 0 && (fileperms($folder.'/private/source.json') & 0077) === 0, 'Save must be private and offline');
    source_error(fn()=>$denied->test($input),403,'SOURCE_HOST_NOT_ALLOWED');
    source_check($calls === 0,'Disallowed host reached connector');
    $service = new ExternalSourceSettings($store,new SourceConnectionFactory(new SourceConnectionPolicy(['127.0.0.1'],true),$connector));
    $before = hash_file('sha256',$folder.'/private/source.json');
    $probe = $service->test(['password'=>'']);
    source_check($probe['ok'] === true && $probe['settings']['enabled'] === false && $probe['settings']['hasPassword'] === true,'Candidate probe contract incorrect');
    source_check(hash_file('sha256',$folder.'/private/source.json') === $before,'Probe saved candidate');
    source_check(count($pdo->queries) === 2 && str_contains($pdo->queries[1],'WHERE 1=0'),'Probe read student rows');
    source_check(!str_contains(json_encode($probe),'test-only-private'),'Probe leaked source password');
    $service->save(['enabled'=>true]);
    source_check($calls === 1 && $service->enabledConfiguration()['enabled'] === true,'Enable must validate policy without network');
    source_error(fn()=>$service->save(['password'=>'','clearPassword'=>true]),422);
    $service->save(['enabled'=>false,'clearPassword'=>true]);
    source_check(!$service->publicSettings()['hasPassword'],'Explicit disabled clear failed');
    source_error(fn()=>$service->enabledConfiguration(),503,'SOURCE_DISABLED');
    file_put_contents($folder.'/private/source.json','{"bad":true}');
    source_error(fn()=>$service->publicSettings(),503,'SOURCE_SETTINGS_UNAVAILABLE');
}

/** Проверяет TLS fail-closed и безопасное преобразование PDOException. */
function source_policy_cases(string $folder): void
{
    $candidate = SourceConfig::candidate(['host'=>'db.example.test','database'=>'source_test','username'=>'reader','password'=>'test-only-secret'],SourceConfig::defaults());
    source_error(fn()=>(new SourceConnectionPolicy(['db.example.test']))->assertAllowed($candidate),503,'SOURCE_TLS_NOT_CONFIGURED');
    source_error(fn()=>(new SourceConnectionPolicy(['db.example.test'],true))->assertAllowed([...$candidate,'tls'=>false]),403,'SOURCE_TLS_REQUIRED');
    file_put_contents($folder.'/ca.pem','SYNTHETIC CA PATH FOR FAKE CONNECTOR ONLY');
    $policy = new SourceConnectionPolicy(['db.example.test'],false,$folder.'/ca.pem');
    $secure = new SourceConnectionFactory($policy,fn()=>new SourceProbePDO(true));
    source_check($secure->connect($candidate) instanceof PDO,'Verified fake TLS failed');
    $insecure = new SourceConnectionFactory($policy,fn()=>new SourceProbePDO(false));
    source_error(fn()=>$insecure->connect($candidate),503,'SOURCE_TLS_REQUIRED');
    $broken = new SourceConnectionFactory($policy,function(){throw new PDOException('test-only-SENSITIVE-DSN-and-password');});
    $error = source_error(fn()=>$broken->connect($candidate),503,'SOURCE_UNAVAILABLE');
    source_check(!str_contains($error->getMessage(),'SENSITIVE'),'PDO diagnostics leaked');
    try { new FileSettingsStore($folder.'/public/nested/source.json',$folder.'/public'); throw new RuntimeException('Public settings path accepted'); }
    catch (RuntimeException $e) { source_check(!str_contains($e->getMessage(),'accepted'),'Public path guard failed'); }
}

$folder=dirname(__DIR__).'/.local/portal-source-unit-'.bin2hex(random_bytes(5));
mkdir($folder,0700,true);mkdir($folder.'/public',0700);
try { source_validation_cases();source_service_cases($folder);source_policy_cases($folder);echo "PASS: $checks source settings checks (fake PDO, no network)\n"; }
finally { source_remove($folder); }
