<?php
declare(strict_types=1);

/** Часть сервиса рабочего пространства: Transaction. Использует db/viewer основного WorkspaceService. */
trait WorkspaceTransaction
{
    /**
     * Объединяет повторную проверку прав, общую блокировку, бизнес-изменение и идемпотентный результат в одной транзакции.
     *
     * Читает: command_mutex, idempotency_results. Изменяет: idempotency_results.
     *
     * @param string $key Idempotency-Key из 8–128 латинских букв, цифр, дефисов и подчёркиваний.
     * @param string $signature SHA-256 метода, пути и тела команды для обнаружения повторного использования ключа с другим вводом.
     * @param int $status HTTP-статус ответа или прикладного исключения.
     * @param callable $operation Операция без аргументов; её результат возвращается, исключение откатывает собственную транзакцию.
     * @return array{status:int,data:mixed} HTTP-статус и результат новой либо уже успешно выполненной команды.
     * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
     * @throws PDOException Не удалось прочитать или изменить БД.
     */
    public function command(string $key, string $signature, int $status, callable $operation): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $key)) {
            problem(400, 'IDEMPOTENCY_REQUIRED', 'Нужен заголовок Idempotency-Key (8–128 символов).');
        }
        $this->db->beginTransaction();
        try {
            row($this->db, 'SELECT id FROM command_mutex WHERE id = 1 FOR UPDATE');
            // Пока запрос ждал блокировку, права или сессия могли быть отозваны.
            $this->viewer = current_user($this->db);
            $saved = row($this->db, 'SELECT * FROM idempotency_results WHERE user_id = ? AND operation_key = ?', [$this->viewer['id'], $key]);
            if ($saved) {
                if (!hash_equals($saved['signature'], $signature)) {
                    problem(409, 'IDEMPOTENCY_CONFLICT', 'Этот ключ уже использован для другой операции.');
                }
                $result = ['status' => (int)$saved['http_status'], 'data' => json_decode($saved['result_json'], true, 512, JSON_THROW_ON_ERROR)];
            } else {
                $data = $operation();
                execute_sql($this->db, 'INSERT INTO idempotency_results (user_id, operation_key, signature, http_status, result_json) VALUES (?, ?, ?, ?, ?)', [
                    $this->viewer['id'], $key, $signature, $status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ]);
                $result = ['status' => $status, 'data' => $data];
            }
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
