<?php
declare(strict_types=1);

/**
 * Принимает только безопасный адрес приложения для ссылок из писем: HTTP(S), без встроенного логина и пароля.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param mixed $value Значение до проверки; не приводится молча к требуемому типу.
 * @return ?string Строка результата либо null, если применимого значения нет.
 */
function mail_public_app_url(mixed $value): ?string
{
    if (!is_string($value) || $value === '' || preg_match('/[\x00-\x20\x7f]/', $value)) return null;
    $url = parse_url($value);
    if (!is_array($url) || !in_array(strtolower($url['scheme'] ?? ''), ['https', 'http'], true)
        || empty($url['host']) || isset($url['user']) || isset($url['pass'])
        || isset($url['query']) || isset($url['fragment']) || filter_var($value, FILTER_VALIDATE_URL) === false) return null;
    return $value;
}

/**
 * Строит текстовую и HTML-версию письма из уведомления, экранируя пользовательские данные и формируя ссылку на сайт.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $notification Запись личного уведомления: id, user_id, request_id, event_key, title и text.
 * @param array $recipient Получатель письма: name и email; перед отправкой принадлежность сверяется с БД.
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @return array{subject:string,text:string,html:string} Тема без управляющих символов и эквивалентные текстовая/HTML-версии; HTML пользовательских полей экранирован.
 * @throws InvalidArgumentException Операция не может быть выполнена по проверенному внутреннему контракту.
 */
function mail_render_notification(array $notification, array $recipient, array $settings): array
{
    $appUrl = mail_public_app_url($settings['appUrl'] ?? null);
    if ($appUrl === null) throw new InvalidArgumentException('MAIL_APP_URL_INVALID');
    $brand = is_string($settings['fromName'] ?? null) && trim($settings['fromName']) !== '' ? trim($settings['fromName']) : 'ПОКЕМОН';
    $title = is_string($notification['title'] ?? null) ? $notification['title'] : '';
    $body = is_string($notification['text'] ?? null) ? $notification['text'] : '';
    $name = is_string($recipient['name'] ?? null) ? trim($recipient['name']) : '';
    // Заголовки письма однострочные даже при многострочном пользовательском тексте.
    $subject = trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $brand . ': ' . $title));
    $greeting = $name === '' ? 'Здравствуйте!' : 'Здравствуйте, ' . $name . '!';
    $text = $greeting . "\n\n" . $title . "\n\n" . $body . "\n\nОткрыть личный кабинет: " . $appUrl
        . "\n\nЭто автоматическое уведомление платформы «" . $brand . "». Ответ на это письмо не изменит ваше участие; используйте личный кабинет.\n";
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $escape($title) . '</title></head>'
        . '<body style="margin:0;background:#f5f7f6;color:#183b32;font-family:Arial,sans-serif;font-size:16px;line-height:1.6">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center" style="padding:32px 16px">'
        . '<table role="presentation" width="600" cellspacing="0" cellpadding="0" style="width:100%;max-width:600px;background:#fff;border:1px solid #e2e9e4;border-radius:16px">'
        . '<tr><td style="padding:28px 32px 12px;font-weight:bold;color:#27604d">' . $escape($brand) . '</td></tr>'
        . '<tr><td style="padding:0 32px 28px"><p>' . $escape($greeting) . '</p><h1 style="font-size:24px;line-height:1.3">' . $escape($title) . '</h1>'
        . '<p style="color:#334b42">' . nl2br($escape($body), false) . '</p>'
        . '<p style="margin:28px 0"><a href="' . $escape($appUrl) . '" style="display:inline-block;padding:12px 20px;border-radius:8px;background:#1c5745;color:#fff;text-decoration:none;font-weight:bold">Открыть личный кабинет</a></p>'
        . '<p style="font-size:14px;color:#65766d">Ответ на письмо не изменит ваше участие. Подтвердить или отменить участие можно в личном кабинете.</p>'
        . '<p style="font-size:14px;color:#65766d">Если кнопка не открывается: <a href="' . $escape($appUrl) . '" style="color:#27604d">' . $escape($appUrl) . '</a></p>'
        . '</td></tr></table></td></tr></table></body></html>';
    return ['subject' => $subject, 'text' => $text, 'html' => $html];
}
