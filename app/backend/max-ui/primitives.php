<?php
declare(strict_types=1);

/** Карточки и кнопки MAX без доверия сохранённой клавиатуре. Внутренний модуль «primitives»; загружается фасадом ../max-action-ui.php. */

/**
 * Нормализует только известный тип и идентификатор предмета, связанного с действием MAX.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param ?array $context Доверенный контекст представления: kind, subject, service, view, request, rawRequest и текущие признаки состояния.
 * @return ?array Проверенные данные операции либо null при отсутствии допустимого контекста.
 */
function max_ui_action_context(?array $context): ?array
{
    if ($context === null || !in_array($context['kind'] ?? null, ['approval', 'invitation'], true)
        || !is_string($context['id'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $context['id'])) return null;
    return ['kind' => $context['kind'], 'id' => $context['id']];
}

/**
 * Ограничивает и очищает текст карточки, при необходимости сводя его к одной строке.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param mixed $value Значение до проверки; не приводится молча к требуемому типу.
 * @param int $limit Максимальное число обрабатываемых элементов или символов; ограничивается конкретной операцией.
 * @param bool $singleLine Свести переводы строк к пробелам для однострочных метаданных.
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function max_ui_text(mixed $value, int $limit, bool $singleLine = true): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) return '';
    $value = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', $value) ?? '';
    if ($singleLine) $value = preg_replace('/\s+/u', ' ', $value) ?? '';
    $value = trim($value);
    return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit - 1) . '…' : $value;
}

/**
 * Возвращает допустимую публичную ссылку приложения для кнопки бота либо null.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return ?string Строка результата либо null, если применимого значения нет.
 */
function max_ui_site_url(): ?string
{
    $config = app_config();
    foreach ([$config['publicUrl'] ?? null, $config['appUrl'] ?? null] as $value) {
        if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f]/', $value) || filter_var($value, FILTER_VALIDATE_URL) === false) continue;
        $parts = parse_url($value);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) continue;
        return $value;
    }
    return null;
}

/**
 * Упаковывает строки кнопок в формат inline-клавиатуры MAX, добавляя разрешённый переход на сайт.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $buttons Строки разрешённых callback/link-кнопок в формате MAX.
 * @return array Вложения inline_keyboard; пустой массив при отсутствии разрешённых кнопок.
 */
function max_ui_keyboard(array $buttons = []): array
{
    $url = max_ui_site_url();
    if ($url !== null) $buttons[] = [['type' => 'link', 'text' => 'Открыть сайт', 'url' => $url]];
    return $buttons ? [['type' => 'inline_keyboard', 'payload' => ['buttons' => $buttons]]] : [];
}

/**
 * Возвращает безопасную карточку недоступного действия без сохранённых чувствительных подробностей.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return array{text:string,attachments:array} Безопасная карточка недоступного действия.
 */
function max_ui_unavailable(): array
{
    return ['text' => 'Это уведомление больше не требует вашего ответа. Актуальная информация доступна в личном кабинете.', 'attachments' => max_ui_keyboard()];
}

/**
 * Проверяет версию сохранённого конверта вложений и возвращает известный контекст кнопки.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param mixed $value Значение до проверки; не приводится молча к требуемому типу.
 * @return ?array Проверенные данные операции либо null при отсутствии допустимого контекста.
 */
function max_ui_envelope_context(mixed $value): ?array
{
    return is_array($value) && !array_is_list($value) && ($value['version'] ?? null) === 1
        && is_array($value['action'] ?? null) ? max_ui_action_context($value['action']) : null;
}
