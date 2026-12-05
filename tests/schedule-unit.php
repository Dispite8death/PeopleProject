<?php
declare(strict_types=1);
require __DIR__ . '/schedule-fixture.php';

$passed = 0;
function test_schedule(string $name, callable $test): void
{
    global $passed;
    try { $test(); $passed++; }
    catch (Throwable $error) { fwrite(STDERR, "FAIL $name: {$error->getMessage()}\n{$error->getTraceAsString()}\n"); exit(1); }
}
$settings = schedule_test_settings();
$document = schedule_test_document();

test_schedule('settings normalize valid bells', function () use ($settings) {
    $input = $settings; $input['bells'] = array_reverse($input['bells']);
    schedule_test_assert(schedule_validate_settings($input) === $settings, 'Bells must be sorted.');
});
foreach ([
    'unknown field' => fn($s) => $s + ['admin' => true],
    'string revision' => fn($s) => array_replace($s, ['revision' => '0']),
    'invalid timezone' => fn($s) => array_replace($s, ['timezone' => 'Moscow']),
    'non-Monday anchor' => fn($s) => array_replace($s, ['anchorDate' => '2026-09-01']),
    'invalid anchor date' => fn($s) => array_replace($s, ['anchorDate' => '2026-02-30']),
    'missing anchor' => fn($s) => array_replace($s, ['anchorDate' => null]),
    'disabled anchor still set' => fn($s) => array_replace($s, ['weekMode' => 'single']),
    'empty bells' => fn($s) => array_replace($s, ['bells' => []]),
    'overlap bells' => fn($s) => array_replace($s, ['bells' => [['period' => 1, 'start' => '08:30', 'end' => '10:00'], ['period' => 2, 'start' => '09:00', 'end' => '11:00']]]),
    'duplicate period' => fn($s) => array_replace($s, ['bells' => [$s['bells'][0], $s['bells'][0]]]),
    'invalid time' => fn($s) => array_replace($s, ['bells' => [['period' => 1, 'start' => '8:30', 'end' => '10:00']]]),
    'reversed time' => fn($s) => array_replace($s, ['bells' => [['period' => 1, 'start' => '10:30', 'end' => '10:00']]]),
    'wrong bell ordering' => fn($s) => array_replace($s, ['bells' => [['period' => 2, 'start' => '08:30', 'end' => '10:00'], ['period' => 1, 'start' => '10:00', 'end' => '11:00']]]),
] as $name => $change) test_schedule($name, fn() => schedule_test_problem(fn() => schedule_validate_settings($change($settings))));

test_schedule('valid canonical document', function () use ($document, $settings) {
    $normal = schedule_validate_document($document, $settings);
    schedule_test_assert($normal['days'][0]['lessons'][0]['numerator'] === 'Математика / Информатика', 'Subgroup combined occupation retained.');
});
test_schedule('new schedule defaults only Sunday to a day off', function () {
    $empty = schedule_empty_group(['id' => 'empty-group', 'name' => 'Empty group']);
    schedule_test_assert(!$empty['exists'] && $empty['status'] === 'draft' && count($empty['days']) === 7, 'New schedule must retain seven draft days.');
    foreach ($empty['days'] as $day) {
        $sunday = $day['weekday'] === 7;
        schedule_test_assert($day['known'] === $sunday && $day['dayOff'] === ['numerator' => $sunday, 'denominator' => $sunday] && $day['lessons'] === [], 'Only Sunday may default to a confirmed day off.');
    }
});
test_schedule('omitted Sunday is normalized to a day off', function () use ($document, $settings) {
    $document['days'] = array_slice($document['days'], 0, 6);
    $normal = schedule_validate_document($document, $settings);
    schedule_test_assert(count($normal['days']) === 7 && $normal['days'][6] === ['weekday' => 7, 'known' => true, 'dayOff' => ['numerator' => true, 'denominator' => true], 'lessons' => []], 'Missing Sunday must acquire both week types as days off.');
});
foreach ([
    'unknown document key' => fn($d) => $d + ['authorId' => 'evil'],
    'unknown day key' => function ($d) { $d['days'][0]['ignore'] = true; return $d; },
    'string bool' => function ($d) { $d['days'][0]['known'] = 'true'; return $d; },
    'missing bell' => function ($d) { $d['days'][0]['lessons'][0]['period'] = 9; return $d; },
    'unknown day with lessons' => function ($d) { $d['days'][0]['known'] = false; return $d; },
    'day off with lessons' => function ($d) { $d['days'][0]['dayOff']['numerator'] = true; return $d; },
    'duplicate weekday' => function ($d) { $d['days'][1]['weekday'] = 1; return $d; },
    'duplicate cell' => function ($d) { $d['days'][0]['lessons'][] = $d['days'][0]['lessons'][0]; return $d; },
    'invalid date' => fn($d) => array_replace($d, ['validTo' => '2026-02-30']),
    'reverse validity' => fn($d) => array_replace($d, ['validTo' => '2026-11-30']),
    'unconfirmed review' => fn($d) => array_replace($d, ['reviewNotes' => ['Уточнить исходник']]),
    'oversized subject' => function ($d) { $d['days'][0]['lessons'][0]['numerator'] = str_repeat('я', 501); return $d; },
    'empty split cell' => function ($d) { $d['days'][0]['lessons'][0]['numerator'] = null; return $d; },
    'unknown all days' => fn($d) => array_replace($d, ['days' => array_map(fn($day) => array_replace($day, ['known' => false, 'dayOff' => ['numerator' => false, 'denominator' => false]]), schedule_unknown_days())]),
    'dated outside range' => fn($d) => array_replace($d, ['datedLessons' => [['date' => '2027-01-01', 'period' => 1, 'subject' => 'Экзамен']]]),
    'dated missing end' => fn($d) => array_replace($d, ['datedLessons' => [['date' => '2026-12-11', 'startTime' => '11:50', 'endTime' => null, 'subject' => 'Экзамен']]]),
    'dated period and time' => fn($d) => array_replace($d, ['datedLessons' => [['date' => '2026-12-11', 'period' => 1, 'startTime' => '11:50', 'endTime' => '12:50', 'subject' => 'Экзамен']]]),
    'dated exact overlap' => fn($d) => array_replace($d, ['datedLessons' => [['date' => '2026-12-11', 'startTime' => '10:00', 'endTime' => '12:00', 'subject' => 'Один'], ['date' => '2026-12-11', 'period' => 2, 'subject' => 'Два']]]),
    'dated duplicate' => fn($d) => array_replace($d, ['datedLessons' => [['date' => '2026-12-11', 'period' => 1, 'subject' => 'Один'], ['date' => '2026-12-11', 'period' => 1, 'subject' => 'Два']]]),
] as $name => $change) test_schedule($name, fn() => schedule_test_problem(fn() => schedule_validate_document($change($document), $settings)));

test_schedule('single mode requires explicit merge', function () use ($document, $settings) {
    $settings['weekMode'] = 'single'; $settings['anchorDate'] = $settings['anchorType'] = null;
    schedule_test_problem(fn() => schedule_validate_document($document, $settings));
    $document['days'][0]['lessons'][0]['denominator'] = $document['days'][0]['lessons'][0]['numerator'];
    schedule_validate_document($document, $settings);
});
test_schedule('draft can retain unknown dated end', function () use ($document, $settings) {
    $document['status'] = 'draft';
    $document['datedLessons'] = [['date' => '2026-12-11', 'startTime' => '11:50', 'endTime' => null, 'subject' => 'Экзамен']];
    $normal = schedule_validate_document($document, $settings);
    schedule_test_assert($normal['datedLessons'][0]['endTime'] === null, 'Unknown end must not be invented.');
});
test_schedule('adjacent dated intervals permitted', function () use ($document, $settings) {
    $document['datedLessons'] = [['date' => '2026-12-11', 'startTime' => '10:00', 'endTime' => '11:00', 'subject' => 'Один'], ['date' => '2026-12-11', 'startTime' => '11:00', 'endTime' => '12:00', 'subject' => 'Два']];
    schedule_validate_document($document, $settings);
});
foreach (['2026-12-05' => 'denominator', '2026-12-06' => 'denominator', '2026-12-07' => 'numerator', '2026-08-24' => 'denominator', '2026-08-31' => 'numerator', '2027-01-04' => 'numerator'] as $date => $type) test_schedule("week $date", function () use ($settings, $date, $type) {
    schedule_test_assert(schedule_week_type($settings, new DateTimeImmutable($date, new DateTimeZone('Asia/Magadan'))) === $type, 'Anchor arithmetic is incorrect.');
});

foreach ([
    ['num busy UTC previous date', '2026-12-06T21:40:00Z', '2026-12-06T22:00:00Z', 'busy'],
    ['at end is free', '2026-12-07T10:00:00+11:00', '2026-12-07T10:10:00+11:00', 'free'],
    ['at start boundary is free', '2026-12-07T08:00:00+11:00', '2026-12-07T08:30:00+11:00', 'free'],
    ['one second overlaps', '2026-12-07T09:59:59+11:00', '2026-12-07T10:00:01+11:00', 'busy'],
    ['den empty half is free', '2026-12-14T08:30:00+11:00', '2026-12-14T10:00:00+11:00', 'free'],
    ['multiday busy', '2026-12-06T23:00:00+11:00', '2026-12-07T09:00:00+11:00', 'busy'],
    ['out of range', '2026-12-31T23:00:00+11:00', '2027-01-01T00:01:00+11:00', 'unknown'],
    ['over max interval', '2026-12-01T00:00:00Z', '2027-01-02T00:00:00Z', 'unknown'],
    ['reverse interval', '2026-12-05T01:00:00Z', '2026-12-05T00:00:00Z', 'unknown'],
    ['invalid date input', '2026-02-30T00:00:00Z', '2026-03-03T00:00:00Z', 'unknown'],
    ['natural-language rejected', 'today', 'tomorrow', 'unknown'],
] as [$name, $start, $end, $status]) test_schedule($name, function () use ($settings, $document, $start, $end, $status) {
    $actual = schedule_evaluate($settings, $document, $start, $end);
    schedule_test_assert($actual['status'] === $status, json_encode($actual, JSON_UNESCAPED_UNICODE));
});
test_schedule('omitted Sunday is free in both week types', function () use ($settings, $document) {
    $document['days'] = array_slice($document['days'], 0, 6);
    foreach (['2026-12-06', '2026-12-13'] as $date) schedule_test_assert(schedule_evaluate($settings, $document, "{$date}T13:00:00+11:00", "{$date}T14:00:00+11:00")['status'] === 'free', 'Missing Sunday must be a day off for numerator and denominator.');
});
test_schedule('explicit unknown Sunday is retained', function () use ($settings, $document) {
    $document['days'][6] = ['weekday' => 7, 'known' => false, 'dayOff' => ['numerator' => false, 'denominator' => false], 'lessons' => []];
    $normal = schedule_validate_document($document, $settings);
    schedule_test_assert($normal['days'][6] === $document['days'][6], 'Explicit Sunday uncertainty must not be overwritten by a default.');
    schedule_test_assert(schedule_evaluate($settings, $normal, '2026-12-06T13:00:00+11:00', '2026-12-06T14:00:00+11:00')['status'] === 'unknown', 'Explicit unknown Sunday was treated as free.');
});
test_schedule('default Sunday does not imply missing schedule or weekday coverage', function () use ($settings, $document) {
    schedule_test_assert(schedule_evaluate($settings, null, '2026-12-06T13:00:00+11:00', '2026-12-06T14:00:00+11:00')['status'] === 'unknown', 'No document was treated as free even on Sunday.');
    $document['days'] = array_slice($document['days'], 1, 5);
    schedule_test_assert(schedule_evaluate($settings, $document, '2026-12-07T13:00:00+11:00', '2026-12-07T14:00:00+11:00')['status'] === 'unknown', 'A missing weekday must not inherit Sunday coverage.');
});
test_schedule('dated Sunday lessons override default days off and explicit uncertainty', function () use ($settings, $document) {
    foreach (['omitted', 'dayOff', 'unknown'] as $sundayMode) foreach ([
        ['date' => '2026-12-06', 'period' => 3, 'subject' => 'Экзамен в воскресенье'],
        ['date' => '2026-12-06', 'startTime' => '11:50', 'endTime' => '13:20', 'subject' => 'Консультация в воскресенье'],
    ] as $lesson) {
        $input = $document;
        if ($sundayMode === 'omitted') $input['days'] = array_slice($input['days'], 0, 6);
        if ($sundayMode === 'unknown') $input['days'][6] = ['weekday' => 7, 'known' => false, 'dayOff' => ['numerator' => false, 'denominator' => false], 'lessons' => []];
        $input['datedLessons'] = [$lesson];
        $normal = schedule_validate_document($input, $settings);
        schedule_test_assert(schedule_evaluate($settings, $normal, '2026-12-06T12:00:00+11:00', '2026-12-06T13:00:00+11:00')['status'] === 'busy', 'Dated Sunday occupation was hidden by a day off.');
        schedule_test_assert(schedule_evaluate($settings, $normal, '2026-12-06T13:20:00+11:00', '2026-12-06T14:00:00+11:00')['status'] === ($sundayMode === 'unknown' ? 'unknown' : 'free'), 'Dated Sunday occupation must not change the remaining day coverage.');
    }
});
test_schedule('explicit Sunday weekly lessons override default day off', function () use ($settings, $document) {
    $document['days'][6] = ['weekday' => 7, 'known' => true, 'dayOff' => ['numerator' => false, 'denominator' => false], 'lessons' => [['period' => 3, 'split' => false, 'subject' => 'Воскресная практика']]];
    $normal = schedule_validate_document($document, $settings);
    foreach (['2026-12-06', '2026-12-13'] as $date) schedule_test_assert(schedule_evaluate($settings, $normal, "{$date}T12:00:00+11:00", "{$date}T13:00:00+11:00")['status'] === 'busy', 'Explicit weekly Sunday occupation must remain supported.');
});
test_schedule('known busy dominates partially unknown coverage', function () use ($settings, $document) {
    $document['days'][6]['known'] = false;
    $document['days'][6]['dayOff'] = ['numerator' => false, 'denominator' => false];
    schedule_test_assert(schedule_evaluate($settings, $document, '2026-12-06T23:00:00+11:00', '2026-12-07T09:00:00+11:00')['status'] === 'busy', 'Known collision must remain busy.');
});
test_schedule('dated-only records do not imply complete day coverage', function () use ($settings, $document) {
    $document['days'] = schedule_unknown_days();
    $document['datedLessons'] = [['date' => '2026-12-11', 'period' => 2, 'subject' => 'Экзамен']];
    schedule_test_assert(schedule_evaluate($settings, $document, '2026-12-11T10:30:00+11:00', '2026-12-11T11:00:00+11:00')['status'] === 'busy', 'Dated occupation absent.');
    schedule_test_assert(schedule_evaluate($settings, $document, '2026-12-11T14:00:00+11:00', '2026-12-11T15:00:00+11:00')['status'] === 'unknown', 'Exam-only day incorrectly declared fully known.');
});
test_schedule('DST invalid and ambiguous endpoints unknown', function () {
    $zone = new DateTimeZone('Europe/Berlin');
    schedule_test_assert(schedule_local_interval('2026-03-29', '02:00', '03:00', $zone) === null, 'Nonexistent spring time.');
    schedule_test_assert(schedule_local_interval('2026-10-25', '02:00', '03:00', $zone) === null, 'Ambiguous autumn time.');
    schedule_test_assert(schedule_local_interval('2026-10-25', '01:00', '04:00', $zone) !== null, 'Unambiguous interval should be representable.');
});

test_schedule('real source 78 groups imports conservatively', function () use ($settings) {
    $issues = [];
    $entries = schedule_import_normalize(schedule_test_raw(), ['validFrom' => '2026-12-05', 'validTo' => '2026-12-31'], $issues);
    schedule_test_assert(count($entries) === 78, 'Expected 78 source groups.');
    $review = 0; $dates = 0;
    foreach ($entries as $entry) {
        $doc = schedule_validate_document($entry['document'], $settings);
        if ($doc['reviewNotes']) { $review++; schedule_test_assert($doc['status'] === 'draft', 'Unverified source was published.'); }
        schedule_test_assert($doc['days'][6] === ['weekday' => 7, 'known' => true, 'dayOff' => ['numerator' => true, 'denominator' => true], 'lessons' => []], 'Source with no Sunday must inherit the confirmed default day off.');
        foreach ($doc['datedLessons'] as $lesson) {
            $dates++;
            schedule_test_assert($lesson['date'] >= '2026-12-05' && $lesson['date'] <= '2026-12-31', 'Past date imported.');
        }
        schedule_test_assert($doc['source'] !== null && str_contains($doc['source'], 'SHA-256'), 'Provenance not retained.');
    }
    schedule_test_assert($review === 13, "Expected 12 unverified names + incomplete МАР-31, received $review.");
    schedule_test_assert($dates > 0 && count($issues) > 0, 'Dated lessons and audit of skipped past dates expected.');
});
test_schedule('attestation unknown end stays draft', function () use ($settings) {
    $issues = []; $entries = schedule_import_normalize(schedule_test_attestation(), ['validFrom' => '2026-12-05', 'validTo' => '2026-12-31'], $issues);
    $doc = schedule_validate_document($entries[0]['document'], $settings);
    schedule_test_assert(count($doc['datedLessons']) === 3 && $doc['status'] === 'draft', 'Attestation draft expected.');
    foreach ($doc['datedLessons'] as $event) schedule_test_assert($event['endTime'] === null && !isset($event['period']), 'Duration guessed.');
    $doc['status'] = 'published'; $doc['reviewConfirmed'] = true;
    schedule_test_problem(fn() => schedule_validate_document($doc, $settings));
});
test_schedule('source date/day mismatch rejected', function () {
    $raw = schedule_test_attestation(); $raw['events'][0]['day'] = 'Понедельник'; $issues = [];
    schedule_test_problem(fn() => schedule_import_normalize($raw, ['validFrom' => '2026-12-05', 'validTo' => '2026-12-31'], $issues));
});
test_schedule('canonical hash normalizes key order', function () {
    schedule_test_assert(schedule_canonical_hash(['b' => 2, 'a' => [1, 2]]) === schedule_canonical_hash(['a' => [1, 2], 'b' => 2]), 'Object ordering should be irrelevant.');
    schedule_test_assert(schedule_canonical_hash([1, 2]) !== schedule_canonical_hash([2, 1]), 'Array order is meaningful.');
});
echo "Schedule pure tests: $passed passed.\n";
