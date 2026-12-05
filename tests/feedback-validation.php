<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/backend/feedback.php';
$checks = 0;
function verify(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
function invalid_feedback(array $input, string $field): void
{
    try {
        feedback_validate($input);
        throw new RuntimeException('Ожидалась ошибка поля ' . $field);
    } catch (ApiProblem $error) {
        verify($error->status === 422 && $error->errorCode === 'VALIDATION_ERROR' && isset($error->fields[$field]), 'Неверная ошибка поля ' . $field);
    }
}
$valid = ['kind' => 'review', 'message' => '  Удалось принять приглашение.  ', 'rating' => 5];
$prepared = feedback_validate($valid);
verify($prepared['message'] === 'Удалось принять приглашение.', 'Текст должен быть подготовлен.');
verify($prepared['context'] === '', 'Раздел необязателен.');
verify(feedback_validate(['kind' => 'issue', 'message' => 'Не открывается список заявок.'])['rating'] === null, 'Оценка необязательна.');
foreach ([0, 6, '5', true, 1.5, []] as $rating) invalid_feedback(array_replace($valid, ['rating' => $rating]), 'rating');
foreach (['', 'advert', null, []] as $kind) invalid_feedback(array_replace($valid, ['kind' => $kind]), 'kind');
foreach (['short', str_repeat('Ж', 2001), null, []] as $message) invalid_feedback(array_replace($valid, ['message' => $message]), 'message');
foreach ([null, false, [], str_repeat('a', 41)] as $context) invalid_feedback(array_replace($valid, ['context' => $context]), 'context');
try {
    feedback_validate(['kind' => 'bad', 'message' => 'x', 'rating' => 0]);
    throw new RuntimeException('Ожидалась общая ошибка.');
} catch (ApiProblem $error) {
    verify(count($error->fields) === 3, 'Независимые ошибки собираются вместе.');
}
try {
    feedback_validate($valid + ['userId' => 'other']);
    throw new RuntimeException('Нельзя передать чужого автора.');
} catch (ApiProblem $error) {
    verify($error->errorCode === 'VALIDATION_ERROR', 'Автор задаётся сессией, не клиентом.');
}
$text = "<script>alert('x')</script>\nНастоящий отзыв";
verify(feedback_validate(array_replace($valid, ['message' => $text]))['message'] === $text, 'Сохраняется исходный текст; экранирование выполняет UI.');
$view = feedback_view(['id' => 'f1', 'kind' => 'issue', 'rating' => '4', 'message' => 'Текст отзыва', 'context' => 'requests', 'created_at' => '2026-12-01 10:00:00', 'user_id' => 'private']);
verify($view['rating'] === 4 && $view['createdAt'] === '2026-12-01T10:00:00Z', 'Формат ответа API.');
verify(!isset($view['user_id']), 'В представление не попадают произвольные столбцы.');
echo "PASS: $checks feedback validation checks\n";
