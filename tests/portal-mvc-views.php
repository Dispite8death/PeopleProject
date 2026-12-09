<?php
declare(strict_types=1);

/** Проверяет реальные PHP-представления модуля без БД, сессии, сети и движка ЛК. */
require dirname(__DIR__) . '/app/modules/events/autoload.php';

use PeopleProject\Events\Infrastructure\PhpRenderer;
use PeopleProject\Events\Views\ViewText;

$checks = 0;
/** @param bool $condition Проверяемый инвариант. @param string $message Безопасное описание. @return void */
function view_check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

$renderer = new PhpRenderer();
$attack = '"><img src=x onerror=alert(1)><script>bad()</script>';
$common = ['basePath' => '/module/events', 'csrfToken' => 'test-csrf', 'links' => ['index' => '/module/events']];
$invitation = ['id' => 'inv-one', 'requestId' => 'event-one', 'state' => 'full', 'response' => 'pending',
    'reservationPosition' => null, 'allowedActions' => ['reserve', 'decline'], 'detailUrl' => '/module/events/requests/event-one',
    'request' => ['id' => 'event-one', 'title' => $attack, 'description' => $attack, 'location' => $attack, 'authorName' => $attack,
        'startsAt' => '2026-12-11T23:00:00Z', 'endsAt' => '2026-12-12T01:00:00Z', 'participantCount' => 2, 'reservedCount' => 1, 'limit' => 2]];

$list = $renderer->render('list', $common + ['invitations' => [$invitation]]);
view_check(!str_contains($list, '<img') && !str_contains($list, '<script'), 'List interprets no user HTML');
view_check(str_contains($list, '&lt;img') && str_contains($list, '&quot;'), 'List encodes markup and attribute quotes');
view_check(str_contains($list, '/module/events/requests/event-one'), 'List uses injected detail URL');
view_check(str_contains($list, 'Организатор') && str_contains($list, '&lt;script&gt;bad()'), 'Author display name is text, not executable markup');
view_check(!preg_match('~<html|<head|<body|id="app"|id="modal"|Выход|Создать заявку~i', $list), 'Partial contains no own shell/login/editor');
view_check(str_contains($list, '12.12.2026 10:00'), 'Date is displayed in configured university timezone');
view_check(str_contains($renderer->render('list', $common + ['invitations' => []]), 'Приглашений пока нет'), 'Empty list has explicit meaning');

$detail = $renderer->render('detail', $common + ['invitation' => $invitation, 'responseUrl' => '/module/events/invitations/inv-one/respond', 'operationKey' => 'test-operation-one']);
view_check(str_contains($detail, 'method="post"') && str_contains($detail, 'name="_csrf"'), 'Form works as protected native POST');
view_check(str_contains($detail, 'name="operationKey" value="test-operation-one"'), 'Retry key remains in the server-generated form');
view_check(str_contains($detail, 'value="reserve"') && !str_contains($detail, 'value="accept"'), 'Only current server actions are displayed');
view_check(str_contains($detail, 'Основные места заняты') && str_contains($detail, 'повторно записаться'), 'Reserve and final-decline warnings appear before action');
view_check(!str_contains($detail, '<script') && !str_contains($detail, '<img'), 'Detail also escapes event data');
view_check(str_contains($detail, 'Организатор') && str_contains($detail, '&lt;script&gt;bad()'), 'Detail escapes the permitted author name too');
$invitation['allowedActions'] = [];
view_check(!str_contains($renderer->render('detail', $common + ['invitation' => $invitation]), '<form'), 'Historical invitation cannot invent participation commands');

$settings = ['enabled' => false, 'host' => $attack, 'port' => 3306, 'database' => $attack, 'username' => $attack,
    'hasPassword' => true, 'password' => 'synthetic-secret-must-not-render', 'tls' => true];
$admin = $renderer->render('settings', $common + ['settings' => $settings, 'saveUrl' => '/module/events/admin/source', 'testUrl' => '/module/events/admin/source/test']);
view_check(!str_contains($admin, $settings['password']), 'Even an accidental secret DTO field is never echoed');
view_check(str_contains($admin, 'name="password" type="password" value=""'), 'Password input is always empty');
view_check(str_contains($admin, 'name="clearPassword"') && str_contains($admin, 'Оставьте поле пустым'), 'Secret preservation/deletion are explicit');
view_check(str_contains($admin, 'formaction="/module/events/admin/source/test"'), 'Native test submits to test action separately from save');
view_check(str_contains($admin, 'не сохраняет их и не включает источник'), 'Test scope is explained');
view_check(!str_contains($admin, '<img') && !str_contains($admin, '<script'), 'External-source fields are output-encoded');
view_check(!preg_match('~\bid="~', $admin), 'Partial declares no colliding global DOM identifiers');

$error = $renderer->render('error', $common + ['message' => $attack, 'errors' => ['host' => $attack, 'port' => 'Порт вне диапазона.']]);
view_check(!str_contains($error, '<img') && str_contains($error, '&lt;script&gt;'), 'Error text cannot become markup');
view_check(str_contains($error, 'Порт вне диапазона.') && substr_count($error, '&lt;img') === 2, 'Native error page includes escaped field explanations');
view_check(ViewText::url('javascript:alert(1)') === '' && ViewText::url('//outside.example.test') === '', 'HTML links reject active or external schemes');
view_check(ViewText::url('/module/events/%2e%2e/private') === '', 'URL helper rejects encoded traversal');
view_check(ViewText::date($attack) === 'Не указано', 'Invalid datetime does not leak original input');
try {
    $renderer->render('../config', []);
    throw new RuntimeException('Unexpected template traversal');
} catch (InvalidArgumentException) {
    $checks++;
}
echo "PASS: $checks portal MVC view checks (no database/network/session)\n";
