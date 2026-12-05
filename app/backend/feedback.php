<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

/** Проверка данных отзыва отдельно от записи: используется и в тестах. */
function feedback_validate(array $input): array
{
    reject_unknown_fields($input, ['kind', 'rating', 'message', 'context']);
    return validated_fields([
        'kind' => static function () use ($input): string {
            $kind = $input['kind'] ?? null;
            if (!in_array($kind, ['issue', 'suggestion', 'review'], true)) {
                problem(422, 'VALIDATION_ERROR', 'Выберите тип отзыва.', ['kind' => 'Ошибка, предложение или отзыв.']);
            }
            return $kind;
        },
        'rating' => static function () use ($input): ?int {
            $rating = $input['rating'] ?? null;
            if ($rating !== null && (!is_int($rating) || $rating < 1 || $rating > 5)) {
                problem(422, 'VALIDATION_ERROR', 'Некорректная оценка.', ['rating' => 'Целое число от 1 до 5 или null.']);
            }
            return $rating;
        },
        'message' => static function () use ($input): string {
            $message = text_field($input, 'message', 2000);
            if (mb_strlen($message) < 10) {
                problem(422, 'VALIDATION_ERROR', 'Слишком короткий отзыв.', ['message' => 'Опишите результат или проблему: от 10 до 2000 символов.']);
            }
            return $message;
        },
        'context' => static function () use ($input): string {
            if (array_key_exists('context', $input) && !is_string($input['context'])) {
                problem(422, 'VALIDATION_ERROR', 'Некорректный раздел.', ['context' => 'Ожидается название раздела строкой.']);
            }
            return text_field($input, 'context', 40, false);
        },
    ]);
}

function feedback_view(array $record): array
{
    return [
        'id' => $record['id'],
        'kind' => $record['kind'],
        'rating' => $record['rating'] === null ? null : (int)$record['rating'],
        'message' => $record['message'],
        'context' => $record['context'],
        'createdAt' => str_replace(' ', 'T', $record['created_at']) . 'Z',
    ];
}

/** Вызывается только внутри общей command()-транзакции маршрутизатора. */
function feedback_submit(PDO $db, array $viewer, array $input): array
{
    $value = feedback_validate($input);
    $id = new_id();
    execute_sql($db, 'INSERT INTO feedback (id, user_id, kind, rating, message, context) VALUES (?, ?, ?, ?, ?, ?)', [
        $id, $viewer['id'], $value['kind'], $value['rating'], $value['message'], $value['context'],
    ]);
    return feedback_view(row($db, 'SELECT * FROM feedback WHERE id = ?', [$id]));
}

function feedback_list(PDO $db, array $viewer): array
{
    require_role($viewer, 'admin');
    return array_map(static fn(array $record): array => feedback_view($record) + [
        'userId' => $record['user_id'], 'name' => $record['name'],
    ], rows($db, 'SELECT f.*, u.name FROM feedback f JOIN users u ON u.id = f.user_id ORDER BY f.created_at DESC, f.id DESC LIMIT 100'));
}
