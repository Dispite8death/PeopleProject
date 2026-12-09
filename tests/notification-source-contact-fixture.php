<?php
declare(strict_types=1);

/** Синтетические фикстуры контактов; только выделенная *_test БД и подменённый транспорт. */
if (PHP_SAPI !== 'cli' || !getenv('POKEMON_CONFIG')) exit(1);
require dirname(__DIR__) . '/app/database.php';
require dirname(__DIR__) . '/app/backend/service.php';
require dirname(__DIR__) . '/app/backend/email-admin.php';
require dirname(__DIR__) . '/app/backend/account-access.php';
$config = app_config();
if (!str_ends_with($config['database']['name'], '_test')
    || ($config['mail']['username'] ?? null) !== 'fake-mail-user-never-send'
    || ($config['max']['enabled'] ?? null) !== false) {
    throw new RuntimeException('Только *_test, фиктивный SMTP и выключенный MAX.');
}
$db = database();
$checks = 0;

/**
 * Учитывает проверку без побочных действий.
 * @param bool $condition Фактически наблюдаемое условие.
 * @param string $label Безопасное описание, без реквизитов.
 * @return void Увеличивает только тестовый счётчик.
 * @throws RuntimeException Условие ложно.
 */
function contact_verify(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($label);
    $checks++;
}

/**
 * Проверяет безопасный отказ; операция не должна выполнять настоящую сеть.
 * @param callable $operation Тестируемая операция без аргументов.
 * @param int $status Ожидаемый HTTP-статус ApiProblem.
 * @param string $code Ожидаемый публичный код ошибки.
 * @return void Учитывает одно совпадение статуса и кода.
 * @throws RuntimeException Операция разрешена либо вернула другой отказ.
 */
function contact_problem(callable $operation, int $status, string $code): void
{
    try { $operation(); } catch (ApiProblem $error) {
        contact_verify($error->status === $status && $error->errorCode === $code, $code);
        return;
    }
    throw new RuntimeException('Операция неожиданно разрешена: ' . $code);
}

/**
 * Создаёт личную историю в своей БД без сети.
 * @param PDO $db Выделенная синтетическая *_test БД.
 * @param string $event Уникальный ключ тестового системного события.
 * @param string $userId Получатель; отсутствие аргумента означает student.
 * @return ?array Строка email_outbox либо null при запрещённой постановке.
 * @throws PDOException Не удалось сохранить или прочитать фикстуру.
 */
function contact_notice(PDO $db, string $event, string $userId = 'student'): ?array
{
    email_atomic($db, fn() => notify_user($db, $userId, null, 'Проверка контакта', 'Синтетическое уведомление.', $event));
    return row($db, 'SELECT o.* FROM email_outbox o JOIN notifications n ON n.id=o.notification_id WHERE n.event_key=?', [$event]);
}

/**
 * Читает текущую подробную карточку с ролью тестового администратора.
 * @param PDO $db Выделенная синтетическая БД.
 * @param WorkspaceService $admin Сервис подтверждённой admin-учётки.
 * @param string $id Идентификатор задания email_outbox.
 * @return array Карточка с allowedActions и причиной запрета.
 * @throws ApiProblem Права или идентификатор не прошли проверку.
 */
function contact_view(PDO $db, WorkspaceService $admin, string $id): array
{
    return email_admin_item($db, $admin->viewer, $id);
}

/**
 * Повторяет письмо через общую командную блокировку; адрес клиент не задаёт.
 * @param WorkspaceService $admin Сервис тестового администратора.
 * @param array $view Карточка с обязательными id и version, без null.
 * @return array Свежая карточка после изменения своей БД; сети нет.
 * @throws ApiProblem Изменились права/версия/получатель/актуальность события.
 */
function contact_retry(WorkspaceService $admin, array $view): array
{
    $key = new_id();
    return $admin->command($key, hash('sha256', $key), 200,
        fn() => email_admin_update($admin->db, $admin->viewer, $view['id'], [
            'action' => 'retry', 'expectedVersion' => $view['version'],
        ]))['data']['item'];
}

/**
 * Обновляет контакт проекции без изменения логина/пароля/активации.
 * @param PDO $db Выделенная синтетическая БД.
 * @param ?string $address Адрес; null явно удаляет контакт, пустая строка не пропущенное поле.
 * @return void Изменяет единственную фикстуру student, сети нет.
 * @throws PDOException Запись недоступна.
 */
function contact_address(PDO $db, ?string $address): void
{
    execute_sql($db, 'UPDATE source_student_identities SET notification_email=? WHERE user_id=?', [$address, 'student']);
}

/** Подменяет транспорт: принимает только .test; ошибки моделируют доказанный отказ, сети нет. */
final class ContactFakeTransport implements MailTransport
{
    public array $calls = [];
    /** @param ?MailDeliveryException $failure null — успех, иначе доказанный тестовый отказ. */
    public function __construct(private ?MailDeliveryException $failure = null) {}
    /**
     * Фиксирует отправку только в памяти, не открывая сокет.
     * @param array $message Сформированное письмо с обязательным toEmail в example.test.
     * @return void Добавляет сообщение в calls.
     * @throws LogicException Передан настоящий адрес.
     * @throws MailDeliveryException Явно задан тестовый отказ.
     */
    public function send(array $message): void
    {
        if (!str_ends_with($message['toEmail'], '@example.test')) throw new LogicException('Настоящий адрес запрещён.');
        $this->calls[] = $message;
        if ($this->failure !== null) throw $this->failure;
    }
}
