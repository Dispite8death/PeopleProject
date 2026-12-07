<?php
declare(strict_types=1);
/** Проверяет readonly-адаптер на синтетической lkstudent только в явно указанной локальной *_test БД. */
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/backend/support.php';
require_once dirname(__DIR__) . '/app/modules/events/autoload.php';
use PeopleProject\Events\Http\ModuleProblem;
use PeopleProject\Events\Infrastructure\SourceSettings\{FileSettingsStore,SourceConnectionPolicy,SourceConnectionFactory,ExternalSourceSettings,StudentDirectory};

$checks=0;
function directory_check(bool $ok,string $message): void { global $checks;if(!$ok)throw new RuntimeException($message);$checks++; }
function directory_error(callable $run,int $status): void
{
    try{$run();}catch(ModuleProblem $e){directory_check($e->status===$status,'Unexpected directory error');return;}
    throw new RuntimeException('Expected directory rejection');
}
function directory_cleanup(string $folder): void
{
    if(!is_dir($folder))return;
    foreach(new DirectoryIterator($folder)as$item)if(!$item->isDot())unlink($item->getPathname());
    rmdir($folder);
}

/** Конфиг приходит из private файла, не аргументов/вывода; чужие серверы и не-test БД запрещены. */
function directory_test_config(): array
{
    if(!getenv('POKEMON_CONFIG'))throw new RuntimeException('Explicit POKEMON_CONFIG required');
    $settings=app_config()['database'];
    if(!str_ends_with($settings['name'],'_test') || $settings['host']!=='127.0.0.1' || (int)$settings['port']!==13327)throw new RuntimeException('Only isolated local SDO *_test database is allowed');
    return $settings;
}

/** Создаёт лишь свою fixture-таблицу; исходный reference DDL не меняется и во внешнюю БД не отправляется. */
function directory_fixture(PDO $db): void
{
    $existing=row($db,"SELECT TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lkstudent'");
    if($existing && $existing['TABLE_COMMENT']!=='PeopleProject synthetic source test')throw new RuntimeException('Existing lkstudent is not the own fixture');
    $db->exec('DROP TABLE IF EXISTS `lkstudent`');
    // utf8mb4_unicode_ci — только совместимый collation локального MariaDB-стенда.
    $db->exec("CREATE TABLE `lkstudent` (`id` int NOT NULL AUTO_INCREMENT,`zachetka` varchar(45) DEFAULT NULL,`surname` varchar(45) DEFAULT NULL,`name` varchar(45) DEFAULT NULL,`patronymic` varchar(45) DEFAULT NULL,`email` varchar(45) DEFAULT NULL,`phone_number` varchar(30) NOT NULL,`group` varchar(15) DEFAULT NULL,`guid` varchar(64) DEFAULT NULL,`faculty` varchar(64) DEFAULT NULL,`form_training` varchar(45) DEFAULT NULL,`direction` varchar(64) DEFAULT NULL,`profile` varchar(64) DEFAULT NULL,`period` varchar(16) DEFAULT NULL,`is_aspirant` varchar(1) DEFAULT '0',PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='PeopleProject synthetic source test'");
    $query=$db->prepare('INSERT INTO lkstudent(id,surname,name,patronymic,email,phone_number,`group`,guid)VALUES(?,?,?,?,?,?,?,?)');
    $query->execute([1,'Тестов','Студент','Примерович','student1@example.test','+70000000000','ТЕСТ-1','opaque-not-cas']);
    $query->execute([2,'Тестова','Студентка',null,'invalid-email','+70000000001','ТЕСТ-1',null]);
    $query->execute([3,'Другой','Студент',null,null,'+70000000002','ТЕСТ-2',null]);
}

/** Проверяет проекции, параметры и отсутствие записей в локальные профили. */
function directory_queries(StudentDirectory $directory,ExternalSourceSettings $service,PDO $db): void
{
    $before=(int)row($db,'SELECT COUNT(*) n FROM users')['n'];
    directory_check($directory->findReference('1')===['id'=>'1','group'=>'ТЕСТ-1'],'Minimal ID/group lookup failed');
    directory_check($directory->findReference('999')===null,'Missing source row should be null');
    $group=$directory->forGroup('ТЕСТ-1');
    directory_check(count($group)===2 && array_keys($group[0])===['id','group'],'Group query leaked fields or lost records');
    directory_check($directory->forGroup("' OR 1=1 --")===[],'Group value entered SQL syntax');
    directory_check(count($directory->forGroup('ТЕСТ-1',1))===1,'Bounded page size ignored');
    directory_check($directory->emailForNotification('1')==='student1@example.test','Explicit notification lookup failed');
    directory_check($directory->emailForNotification('2')===null,'Invalid email should be null');
    directory_check($directory->emailForNotification('999')===null,'Missing email row should be null');
    $report=$directory->reportIdentity('1');
    directory_check(array_keys($report)===['id','surname','name','patronymic'] && $report['surname']==='Тестов','Report projection leaked contact/group fields');
    directory_error(fn()=>$directory->findReference('1 OR 1=1'),422);
    directory_error(fn()=>$directory->findReference('0'),422);
    directory_error(fn()=>$directory->findReference('2147483648'),422);
    directory_error(fn()=>$directory->forGroup('ТЕСТ-1',501),422);
    $probe=$service->test(['enabled'=>false]);
    directory_check($probe['ok'] && count($probe['availableFields'])===15 && $probe['missingOptionalFields']===[],'Probe missed reference schema fields');
    directory_check($service->publicSettings()['enabled']===true,'Disabled candidate test overwrote enabled state');
    directory_check((int)row($db,'SELECT COUNT(*) n FROM users')['n']===$before,'Readonly directory imported/changed local users');
    directory_check((int)row($db,'SELECT COUNT(*) n FROM lkstudent')['n']===3,'Directory reader changed source rows');
    $service->save(['enabled'=>false]);
    directory_error(fn()=>$directory->findReference('1'),503);
}

$config=directory_test_config();$db=database();
$folder=dirname(__DIR__).'/.local/portal-source-db-'.bin2hex(random_bytes(5));
mkdir($folder,0700,true);
$fixtureCreated=false;
try{
    directory_fixture($db);$fixtureCreated=true;
    $store=new FileSettingsStore($folder.'/source.json',dirname(__DIR__).'/public');
    $factory=new SourceConnectionFactory(new SourceConnectionPolicy(['127.0.0.1'],true));
    $service=new ExternalSourceSettings($store,$factory);
    $service->save(['enabled'=>true,'host'=>'127.0.0.1','port'=>(int)$config['port'],'database'=>$config['name'],'username'=>$config['user'],'password'=>$config['password'],'tls'=>false]);
    directory_queries(new StudentDirectory($service,$factory),$service,$db);
    echo "PASS: $checks directory database checks (local synthetic *_test only)\n";
}finally{if($fixtureCreated)$db->exec('DROP TABLE `lkstudent`');directory_cleanup($folder);}
