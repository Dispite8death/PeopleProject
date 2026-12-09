<?php
declare(strict_types=1);
require_once __DIR__ . '/mapping.php';

/**
 * Принимает одну команду 1С: повтор не создаёт вторую заявку и вторую рассылку.
 * @param PDO $db БД приложения; внешняя транзакция недопустима.
 * @param array<string,mixed> $settings Уже проверенный onec_authenticate() источник.
 * @param array<string,mixed> $input Оболочка onec_validate() и реквизиты заявки.
 * @param string $operationKey Стабильный Idempotency-Key команды на сервере 1С.
 * @param ?callable(PDO,array):void $originGuard Дополнительная проверка владения под mutex перед cached-result; null сохраняет прежний контракт.
 * @param ?callable(PDO,string):array $authorResolver Явный resolver нового teacherAPI; null оставляет прежний directory_users lookup.
 * @param ?callable(WorkspaceService,array):array $requestCreator Серверный direct-workflow; null сохраняет прежнее согласование.
 * @return array{status:int,data:array<string,mixed>} 201 при создании, 200 при точном повторе.
 * @throws ApiProblem При нарушении контракта, прав, привязок или конфликте идемпотентности.
 */
function onec_receive(
    PDO $db,
    array $settings,
    array $input,
    string $operationKey,
    ?callable $originGuard = null,
    ?callable $authorResolver = null,
    ?callable $requestCreator = null
): array
{
    $input = onec_validate($input);
    if (!preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $operationKey)) problem(400, 'IDEMPOTENCY_REQUIRED', 'Нужен стабильный Idempotency-Key.');
    $source = integration_id($settings['source'] ?? null, 'source', 64);
    $hash = integration_hash($input);
    $db->beginTransaction();
    try {
        row($db, 'SELECT id FROM command_mutex WHERE id=1 FOR UPDATE');
        $author = $authorResolver === null ? onec_author($db, $settings, $input['instructorExternalId']) : $authorResolver($db, $input['instructorExternalId']);
        if ($originGuard !== null) $originGuard($db, $author);
        $previous = onec_previous($db, $source, $operationKey, $input['externalId'], $hash);
        $status = $previous ? 200 : 201;
        if (!$previous) {
            $service = new WorkspaceService($db, $author);
            $requestInput = onec_request_input($db, $settings, $input['request']);
            $request = $requestCreator === null ? $service->create($requestInput) : $requestCreator($service, $requestInput);
            execute_sql($db, 'INSERT INTO integration_requests(provider_id,external_id,payload_hash,request_id,instructor_external_id) VALUES(?,?,?,?,?)',
                [$source, $input['externalId'], $hash, $request['id'], $input['instructorExternalId']]);
        }
        onec_record_receipt($db, $source, $operationKey, $input['externalId'], $hash);
        $data = onec_result($db, $source, $input['externalId']);
        $db->commit();
        return ['status' => $status, 'data' => $data];
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/**
 * Проверяет обе границы идемпотентности: команду и постоянный бизнес-ID заявки.
 * @param PDO $db БД под command_mutex.
 * @param string $source Имя доверенного источника 1С.
 * @param string $key Ключ команды.
 * @param string $externalId Постоянный ID заявки в 1С.
 * @param string $hash SHA-256 канонического тела.
 * @return bool Уже создана ли эта же заявка.
 * @throws ApiProblem 409 при повторе ключа/ID с другим телом.
 */
function onec_previous(PDO $db, string $source, string $key, string $externalId, string $hash): bool
{
    $receipt = row($db, 'SELECT external_id,payload_hash FROM integration_receipts WHERE provider_id=? AND operation_key=?', [$source, $key]);
    if ($receipt && (!hash_equals($receipt['payload_hash'], $hash) || $receipt['external_id'] !== $externalId)) {
        problem(409, 'IDEMPOTENCY_CONFLICT', 'Ключ команды уже использован с другим телом.');
    }
    $origin = row($db, 'SELECT payload_hash FROM integration_requests WHERE provider_id=? AND external_id=?', [$source, $externalId]);
    if ($origin && !hash_equals($origin['payload_hash'], $hash)) problem(409, 'IDEMPOTENCY_CONFLICT', 'Этот внешний ID уже создан с другими реквизитами.');
    return $origin !== null;
}

/**
 * Запоминает обработанный ключ без хранения паролей и исходного документа.
 * @param PDO $db БД в одной транзакции с созданием заявки.
 * @param string $source Источник команды.
 * @param string $key Ключ команды, проверенный onec_receive().
 * @param string $externalId Постоянный ID заявки.
 * @param string $hash Контрольная сумма тела.
 * @return void Повторная запись того же ключа безопасна после onec_previous().
 */
function onec_record_receipt(PDO $db, string $source, string $key, string $externalId, string $hash): void
{
    execute_sql($db, 'INSERT IGNORE INTO integration_receipts(provider_id,operation_key,external_id,payload_hash) VALUES(?,?,?,?)', [$source, $key, $externalId, $hash]);
}

/**
 * Возвращает 1С краткий статус без списков чужих студентов и веб-команд редактирования.
 * @param PDO $db БД приложения.
 * @param string $source Источник, заданный серверным конфигом.
 * @param string $externalId Внешний ID ранее принятой заявки.
 * @return array<string,mixed> Идентификаторы, lifecycle, набор, участники и резерв.
 * @throws ApiProblem 404, если заявка отсутствует в этом источнике.
 */
function onec_result(PDO $db, string $source, string $externalId): array
{
    $origin = row($db, 'SELECT request_id,instructor_external_id FROM integration_requests WHERE provider_id=? AND external_id=?', [$source, $externalId]);
    if (!$origin) problem(404, 'NOT_FOUND', 'Заявка 1С не найдена.');
    $request = row($db, 'SELECT id,lifecycle,participant_limit FROM requests WHERE id=?', [$origin['request_id']]);
    $responses = rows($db, 'SELECT response,COUNT(*) AS n FROM invitations WHERE request_id=? GROUP BY response', [$request['id']]);
    return ['externalId' => $externalId, 'requestId' => $request['id'], 'instructorExternalId' => $origin['instructor_external_id'],
        'lifecycle' => $request['lifecycle'], 'limit' => $request['participant_limit'] === null ? null : (int)$request['participant_limit'], 'responses' => $responses];
}
