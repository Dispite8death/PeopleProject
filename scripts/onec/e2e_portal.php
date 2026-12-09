<?php
declare(strict_types=1);

/** Только локальная СИНТЕТИЧЕСКАЯ личность стенда; файл не входит в production-поставку и не является авторизацией ЛК. */

/** @return array<string,array{id:string,name:string}> Закрытый allowlist вымышленных студентов, без настоящих реквизитов. */
function peopleproject_e2e_students(): array
{
    return ['one' => ['id' => 'student', 'name' => 'Анна · тест'],
        'two' => ['id' => 'student2', 'name' => 'Борис · тест'],
        'three' => ['id' => 'student3', 'name' => 'Вера · тест'],
        'outsider' => ['id' => 'outsider', 'name' => 'Глеб · другая группа']];
}

/**
 * Создаёт только явный synthetic host context; не читает authorized/guid/zachetka и не открывает БД.
 * @param string $folder Приватный каталог, заданный кодом fixture, не HTTP. @return array Настройки собственного native bridge.
 * @throws RuntimeException При отсутствии закрытого options JSON или явного признака synthetic-only.
 */
function peopleproject_e2e_configuration(string $folder): array
{
    if (getenv('POKEMON_ONEC_E2E') !== 'synthetic-only') throw new RuntimeException('Synthetic fixture required.');
    $config = json_decode(file_get_contents($folder . '/portal-options.json'), true, 32, JSON_THROW_ON_ERROR);
    $config['trustedIdentityResolver'] = static function (): ?array {
        $student = peopleproject_e2e_students()[$_SESSION['peopleproject_e2e_identity'] ?? ''] ?? null;
        return $student === null ? null : ['id' => $student['id'], 'roles' => ['student'], 'active' => true, 'directoryEnabled' => true];
    };
    $config['permissionResolver'] = static fn(string $permission, array $viewer): bool => $permission === 'events.view';
    $config['layoutReadyResolver'] = static fn(): bool => isset($_SESSION['peopleproject_e2e_identity']);
    return $config;
}

/**
 * Открывает собственную тестовую сессию; никакая настоящая сессия движка не угадывается и не загружается.
 * @param string $folder Закрытый собственный каталог. @return void Создаёт только fixture-cookie и synthetic layout profile.
 */
function peopleproject_e2e_session(string $folder): void
{
    session_save_path($folder . '/sessions');
    session_name('peopleproject_e2e');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
    session_start();
    $student = peopleproject_e2e_students()[$_SESSION['peopleproject_e2e_identity'] ?? ''] ?? null;
    if ($student === null) return;
    $_SESSION['user'] = [['name' => $student['name'], 'surname' => 'Синтетический профиль',
        'email' => 'synthetic@example.invalid', 'is_aspirant' => '0']];
}

/** @return string Публичная подпись теста/переключатель; ни конфиг, ни Bearer, ни реальная учётка в HTML не попадают. */
function peopleproject_e2e_banner(): string
{
    $alias = $_SESSION['peopleproject_e2e_identity'] ?? '';
    $name = peopleproject_e2e_students()[$alias]['name'] ?? 'Профиль ещё не выбран';
    return '<aside data-e2e-fixture-banner style="padding:6px 10px;font:13px/1.4 sans-serif;background:#fff2bb;color:#2a2400;border-bottom:1px solid #b68b00">'
        . '<strong>Локальный тест</strong> · '
        . htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . ' · <a href="/__e2e/">Сменить тестовый профиль</a></aside>';
}
