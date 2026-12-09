<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/integrations/portal/group-catalogue/bootstrap.php';
require_once __DIR__ . '/source-groups-fakes.php';
use PeopleProject\Portal\GroupCatalogue\{Labels,StudentRecord,StudentPlan,RosterReader,Options,CommandOptions,CliCommand,Failure};

$checks = 0;
/** @return void Проверяет поведение, не копирует приватные значения в ошибку. */
function sg_check(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
}
/** @return void Проверяет конкретный безопасный отказ. */
function sg_failure(callable $action, string $code): void
{
    try { $action(); } catch (Failure $e) { sg_check($e->reason === $code, 'Unexpected failure code'); return; }
    throw new RuntimeException('Expected rejection did not occur');
}
/** @return array Синтетическая проекция; не настоящий человек/контакт. */
function sg_record(int $id = 1, string $number = '00001', string $group = 'ТЕСТ-1'): array
{
    return ['id' => $id, 'zachetka' => $number, 'group_name' => $group, 'surname' => 'Учебный', 'name' => 'Студент', 'patronymic' => '', 'email' => 'synthetic@example.test'];
}

sg_check(Labels::normalize(null) === null && Labels::normalize('   ') === null, 'Blank groups must be excluded');
sg_check(Labels::normalize("\u{00a0}") === null, 'Unicode whitespace group must be excluded');
sg_check(Labels::normalize('  ПиБ-51  ') === 'ПиБ-51', 'TRIM group semantics');
sg_failure(static fn() => Labels::normalize('1234567890123456'), 'SOURCE_GROUP_INVALID');
sg_failure(static fn() => Labels::normalize("ПиБ\n51"), 'SOURCE_GROUP_INVALID');
sg_failure(static fn() => Labels::normalize("\u{200b}ПиБ"), 'SOURCE_GROUP_INVALID');
sg_failure(static fn() => Labels::normalize("\xff"), 'SOURCE_GROUP_INVALID');
sg_failure(static fn() => Labels::normalize("\u{00a0}ПиБ"), 'SOURCE_GROUP_INVALID');
sg_check(Labels::key('ПиБ-51') === Labels::key('ПиБ-51'), 'Label source key must be stable');
sg_check(Labels::key('ПиБ-51') !== Labels::key('ПИБ-51') && strlen(Labels::key('ПиБ-51')) <= 64, 'No implicit case merge; EPF ID limit');
$fake = new SourceGroupsFakePdo([sg_record(), sg_record(2, '00002'), sg_record(3, '00003', 'ТЕСТ-2')]);
sg_check(Labels::read($fake, 2) === ['ТЕСТ-1', 'ТЕСТ-2'], 'Full distinct group labels');
sg_failure(static fn() => Labels::read($fake, 1), 'SOURCE_GROUP_LIMIT');
sg_check(!str_contains(implode(' ', $fake->queries), 'surname') && !str_contains(implode(' ', $fake->queries), 'email'), 'List must not read people');
$record = StudentRecord::normalize(sg_record());
sg_check($record['number'] === '00001' && $record['name'] === 'Учебный Студент', 'Authoritative number/string and actual name');
sg_check($record['email'] === 'synthetic@example.test', 'Contact retained outside users');
$bad = sg_record(); $bad['email'] = 'not-an-email';
$normalized = StudentRecord::normalize($bad);
sg_check($normalized['email'] === null && count($normalized['warnings']) === 1, 'Bad contact must not become fictional email');
$bad = sg_record(); $bad['zachetka'] = null;
sg_failure(static fn() => StudentRecord::normalize($bad), 'SOURCE_STUDENT_NUMBER_REQUIRED');
$bad = sg_record(); $bad['surname'] = $bad['name'] = '';
sg_failure(static fn() => StudentRecord::normalize($bad), 'SOURCE_STUDENT_NAME_INVALID');
$bad = sg_record(); $bad['surname'] = $bad['name'] = "\u{00a0}";
sg_failure(static fn() => StudentRecord::normalize($bad), 'SOURCE_STUDENT_NAME_INVALID');
$owned = ['origin_owned' => 1, 'local_id' => 'synthetic', 'local_email' => null, 'student_role' => 1,
    'other_role' => 0, 'catalogue_binding' => 0, 'teacher_binding' => 0];
sg_check(!StudentPlan::protected($owned), 'Own source-only student should be writable');
sg_check(StudentPlan::protected(['origin_owned' => 0] + $owned), 'Manual binding must be retained');
sg_check(StudentPlan::protected(['catalogue_binding' => 1] + $owned), 'Foreign source profile must be retained');
sg_check(StudentPlan::protected(['other_role' => 1] + $owned), 'Local administrative/additional roles must be retained');
$records = RosterReader::read($fake, ['ТЕСТ-1'], 2);
sg_check(count($records) === 2 && $records[1]['number'] === '00002', 'Selected complete roster');
sg_failure(static fn() => RosterReader::read($fake, ['ТЕСТ-1'], 1), 'SOURCE_ROSTER_LIMIT');
$duplicate = new SourceGroupsFakePdo([sg_record(), sg_record(2, '00001', 'ВНЕ-ГРУППЫ')]);
sg_failure(static fn() => RosterReader::read($duplicate, ['ТЕСТ-1'], 10), 'SOURCE_STUDENT_NUMBER_DUPLICATE');
sg_check(!str_contains(implode(' ', $fake->queries), 'phone_number') && !str_contains(implode(' ', $fake->queries), 'guid'), 'Unneeded fields must not be read');
sg_check(CommandOptions::parse([])['mode'] === 'preview', 'Default must be preview');
sg_check(CommandOptions::parse(['--list'])['mode'] === 'list', 'List-only mode');
sg_check(CommandOptions::parse(['--roster', '--group', 'ПиБ-51'])['groups'] === ['ПиБ-51'], 'Explicit selected roster');
sg_check(CommandOptions::parse(['--roster', '--all-groups'])['all'], 'Explicit complete scope');
foreach ([['--apply'], ['--list', '--roster'], ['--group', 'ПиБ-51'], ['--roster'], ['--roster', '--group', 'A', '--all-groups'], ['--password', 'dummy']] as $args) {
    sg_failure(static fn() => CommandOptions::parse($args), 'ARGUMENTS_INVALID');
}
sg_failure(static fn() => Options::read([]), 'CATALOGUE_DISABLED');
sg_failure(static fn() => Options::read(['sourceGroups' => ['enabled' => 'true']]), 'CATALOGUE_CONFIG_INVALID');
sg_failure(static fn() => Options::read(['sourceGroups' => ['enabled' => true, 'groupProvider' => 'test', 'unknown' => true]]), 'CATALOGUE_CONFIG_INVALID');
sg_check(CliCommand::execute(['--help'], false)['exit'] === 0, 'Help must not read configuration');
sg_check(CliCommand::execute(['--password', 'synthetic-sensitive'], '/missing/private')['exit'] === 2, 'Invalid arguments precede config read');
sg_check(!str_contains(CliCommand::execute(['--password', 'synthetic-sensitive'], false)['output'], 'synthetic-sensitive'), 'No argument reflection');
echo "PASS: $checks source group/roster unit checks (synthetic only)\n";
