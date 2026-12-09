<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

/**
 * Выполняет операцию со ссылкой доступа под общей блокировкой; при отсутствии внешней транзакции открывает и завершает свою.
 *
 * Читает: command_mutex.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param callable $operation Операция без аргументов; её результат возвращается, исключение откатывает собственную транзакцию.
 * @return mixed Результат переданной операции без дополнительного преобразования.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function account_access_atomic(PDO $db, callable $operation): mixed
{
    if ($db->inTransaction()) return $operation();
    $db->beginTransaction();
    try {
        row($db, 'SELECT id FROM command_mutex WHERE id = 1 FOR UPDATE');
        $result = $operation();
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/**
 * Выдаёт администратору новый одноразовый секрет активации на 24 часа либо восстановления на 1 час, отменяя прежнюю ссылку без рассылки.
 *
 * Читает: account_access_tokens, users. Изменяет: account_access_tokens. Работает с текущей PHP-сессией.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $userId Внутренний идентификатор пользователя платформы, не MAX-id и не внешний логин.
 * @param array $input Пустой объект {}; клиент не задаёт пароль, срок или владельца ссылки.
 * @return array{token:string,expiresAt:string,purpose:string} Новый секрет для однократного показа администратору; purpose activation или reset.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function account_access_issue(PDO $db, string $userId, array $input): array
{
    return account_access_atomic($db, function () use ($db, $userId, $input) {
        // Пока запрос ждал mutex, сессия и права могли быть отозваны.
        require_role(current_user($db), 'admin');
        reject_unknown_fields($input, []);
        $user = row($db, 'SELECT active, session_version, email FROM users WHERE id = ?', [$userId]);
        if (!$user) problem(404, 'NOT_FOUND', 'Пользователь не найден.');
        if (!is_string($user['email']) || filter_var($user['email'], FILTER_VALIDATE_EMAIL) === false) {
            problem(409, 'EMAIL_REQUIRED', 'Для отдельного входа на сайт сначала укажите действительный email. Внешней учётке 1С он не требуется.');
        }
        $previous = row($db, 'SELECT created_at FROM account_access_tokens WHERE user_id = ?', [$userId]);
        if ($previous && strtotime($previous['created_at'] . ' UTC') > time() - 30) {
            problem(429, 'TOO_MANY_ATTEMPTS', 'Новую ссылку можно получить через 30 секунд.');
        }
        $token = bin2hex(random_bytes(32));
        $purpose = (bool)$user['active'] ? 'reset' : 'activation';
        // Для первого входа даём сутки; восстановление действующей учётки — час.
        $ttlSeconds = $purpose === 'activation' ? 86400 : 3600;
        execute_sql($db, 'DELETE FROM account_access_tokens WHERE user_id = ?', [$userId]);
        execute_sql($db, 'INSERT INTO account_access_tokens (user_id, token_hash, purpose, session_version, expires_at) VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND))', [$userId, hash('sha256', $token), $purpose, $user['session_version'], $ttlSeconds]);
        $stored = row($db, 'SELECT expires_at FROM account_access_tokens WHERE user_id = ?', [$userId]);
        return ['token' => $token, 'expiresAt' => str_replace(' ', 'T', $stored['expires_at']) . 'Z', 'purpose' => $purpose];
    });
}

/**
 * Проверяет пароль: минимум 12 Unicode-символов, максимум 72 байта, без нулевого символа; пробелы не обрезает.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Объект с password; строка минимум 12 символов Unicode, максимум 72 байта.
 * @return string Проверенная строка результата, описанного в назначении функции.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function account_access_password_field(#[SensitiveParameter] array $input): string
{
    $password = $input['password'] ?? null;
    if (!is_string($password) || !mb_check_encoding($password, 'UTF-8') || str_contains($password, "\0") || strlen($password) > 72 || mb_strlen($password, 'UTF-8') < 12) {
        problem(422, 'VALIDATION_ERROR', 'Проверьте новый пароль.', ['password' => 'Нужно не менее 12 символов и не более 72 байт, без нулевого символа.']);
    }
    return $password;
}

/**
 * Завершает обработку одинаковой ошибкой для неизвестной, использованной и просроченной ссылки, не раскрывая наличие профиля.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return never Не возвращается: выдаёт ошибку либо завершает HTTP-ответ.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function account_access_invalid(): never
{
    // Одинаковая ошибка для неизвестной, просроченной и уже использованной ссылки.
    $message = 'Ссылка недействительна или срок её действия истёк. Попросите администратора выдать новую.';
    problem(422, 'INVALID_ACCESS_TOKEN', $message, ['token' => $message]);
}

/**
 * Резервирует одну попытку использования ссылки в 15-минутном лимите адреса источника до дорогого хеширования.
 *
 * Читает: account_access_attempts. Изменяет: account_access_attempts.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @return array{bucket:string,windowStarted:int} Собственный резерв IP-попытки и начало окна для безопасного освобождения.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function account_access_reserve_attempt(PDO $db): array
{
    $bucket = hash('sha256', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? ''));
    $now = time();
    $db->beginTransaction();
    try {
        // UPSERT сразу берёт write-lock, без shared -> exclusive upgrade.
        execute_sql($db, 'INSERT INTO account_access_attempts (bucket, attempts, window_started) VALUES (?, 0, ?) ON DUPLICATE KEY UPDATE bucket = VALUES(bucket)', [$bucket, $now]);
        $attempt = row($db, 'SELECT attempts, window_started FROM account_access_attempts WHERE bucket = ? FOR UPDATE', [$bucket]);
        if ($now - (int)$attempt['window_started'] >= 900) {
            execute_sql($db, 'UPDATE account_access_attempts SET attempts = 0, window_started = ? WHERE bucket = ?', [$now, $bucket]);
            $attempt['window_started'] = $now;
        } elseif ((int)$attempt['attempts'] >= 20) {
            problem(429, 'TOO_MANY_ATTEMPTS', 'Слишком много попыток. Повторите через 15 минут.');
        }
        execute_sql($db, 'UPDATE account_access_attempts SET attempts = attempts + 1 WHERE bucket = ?', [$bucket]);
        $db->commit();
        return ['bucket' => $bucket, 'windowStarted' => (int)$attempt['window_started']];
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/**
 * Однократно погашает ссылку, устанавливает хеш пароля, активирует профиль и отзывает прежние сессии и коды MAX.
 *
 * Читает: account_access_tokens, max_link_codes, users. Изменяет: account_access_attempts, account_access_tokens, max_link_codes, users. Работает с текущей PHP-сессией.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $input Объект {token:string,password:string}: token — raw одноразовый 64-символьный hex секрет, password — минимум12 символов Unicode и максимум72байта UTF-8. Оба чувствительны; неизвестные поля запрещены. После успеха ссылка потреблена, старые сессии отозваны; автоматического входа нет.
 * @return array{csrfToken:string} Новый CSRF анонимной сессии; автоматического входа после задания пароля нет.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function account_access_redeem(PDO $db, #[SensitiveParameter] array $input): array
{
    reject_unknown_fields($input, ['token', 'password']);
    $reservation = account_access_reserve_attempt($db);
    $password = account_access_password_field($input);
    $token = $input['token'] ?? null;
    if (!is_string($token) || !preg_match('/^[a-fA-F0-9]{64}$/D', $token)) account_access_invalid();
    $tokenHash = hash('sha256', strtolower($token));
    $select = 'SELECT t.user_id FROM account_access_tokens t JOIN users u ON u.id = t.user_id AND u.session_version = t.session_version AND u.directory_enabled = 1 WHERE t.token_hash = ? AND t.expires_at > UTC_TIMESTAMP()';
    $candidate = row($db, $select, [$tokenHash]);
    // Не держим общую блокировку на дорогом хешировании. Правильно оформленная
    // неизвестная ссылка проходит тот же шаг, не раскрывая существование учётки.
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    if (!$candidate) account_access_invalid();

    account_access_atomic($db, function () use ($db, $select, $tokenHash, $passwordHash, $reservation) {
        // За время хеширования ссылку могли погасить, перевыпустить или отозвать.
        $candidate = row($db, $select . ' FOR UPDATE', [$tokenHash]);
        if (!$candidate) account_access_invalid();
        execute_sql($db, 'UPDATE users SET password_hash = ?, active = 1, session_version = session_version + 1 WHERE id = ?', [$passwordHash, $candidate['user_id']]);
        execute_sql($db, 'DELETE FROM account_access_tokens WHERE user_id = ?', [$candidate['user_id']]);
        // Старый код MAX был доказательством владения прежней сессией сайта.
        execute_sql($db, 'DELETE FROM max_link_codes WHERE user_id = ?', [$candidate['user_id']]);
        // Успех освобождает только свою reservation и только в исходном окне.
        execute_sql($db, 'UPDATE account_access_attempts SET attempts = attempts - 1 WHERE bucket = ? AND window_started = ? AND attempts > 0', [$reservation['bucket'], $reservation['windowStarted']]);
    });
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return ['csrfToken' => $_SESSION['csrf']];
}
