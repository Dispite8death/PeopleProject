<?php
declare(strict_types=1);

/**
 * Валидирует письмо до соединения, не сохраняя и не отправляя его содержимое.
 * @param array<string,mixed> $message Адресат, тема, две версии тела и Message-ID.
 * @return void Данные допустимы для одиночного MIME-письма без вложений.
 * @throws MailDeliveryException При адресе-тесте, внедрении заголовков или неверном теле.
 */
function mail_validate_message(array $message): void
{
    if (!mail_valid_address($message['toEmail'] ?? null)) throw new MailDeliveryException('MAIL_INVALID_RECIPIENT');
    if (mail_reserved_recipient($message['toEmail'])) throw new MailDeliveryException('MAIL_TEST_RECIPIENT_BLOCKED');
    foreach (['toName', 'subject', 'text', 'html', 'messageId'] as $key) {
        $value = $message[$key] ?? null;
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) throw new MailDeliveryException('MAIL_INVALID_MESSAGE');
    }
    if ($message['subject'] === '' || $message['text'] === '' || $message['html'] === '') throw new MailDeliveryException('MAIL_INVALID_MESSAGE');
    if (strlen($message['subject']) > 1024 || strlen($message['toName']) > 1024) throw new MailDeliveryException('MAIL_INVALID_MESSAGE');
    if (strlen($message['text']) + strlen($message['html']) > 2 * 1024 * 1024) throw new MailDeliveryException('MAIL_INVALID_MESSAGE');
    if (preg_match('/[\r\n]/', $message['subject'] . $message['toName'])) throw new MailDeliveryException('MAIL_INVALID_MESSAGE');
    if (preg_match('/^<[a-z0-9][a-z0-9._-]{0,190}@[a-z0-9](?:[a-z0-9.-]{0,250}[a-z0-9])?>$/Di', $message['messageId']) !== 1) throw new MailDeliveryException('MAIL_INVALID_MESSAGE');
}

/**
 * Кодирует Unicode-заголовок RFC 2047 с переносами между цельными символами.
 * @param string $value Проверенное UTF-8 значение без CR/LF.
 * @return string Последовательность encoded-word не длиннее 68 байт каждый.
 */
function mail_encode_header(string $value): string
{
    $words = [];
    for ($offset = 0; $offset < strlen($value); $offset += strlen($part)) {
        $part = mb_strcut($value, $offset, 42, 'UTF-8');
        $words[] = '=?UTF-8?B?' . base64_encode($part) . '?=';
    }
    return implode("\r\n ", $words);
}

/**
 * Формирует одну MIME-часть и ограничивает длину строк base64.
 * @param string $contentType Фиксированный text/plain либо text/html.
 * @param string $body Проверенное UTF-8 тело.
 * @return string Часть с CRLF и Content-Transfer-Encoding: base64.
 */
function mail_mime_part(string $contentType, string $body): string
{
    $normalized = preg_replace('/\r\n|\r|\n/', "\r\n", $body);
    return 'Content-Type: ' . $contentType . '; charset=UTF-8' . "\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($normalized), 76, "\r\n");
}

/**
 * Создаёт MIME multipart/alternative без SDK и без скрытых адресатов.
 * @param array<string,mixed> $settings Проверенные SMTP-настройки отправителя.
 * @param array<string,string> $message Проверенное письмо со стабильным Message-ID.
 * @return string Заголовки и две версии тела; SMTP-маркер DATA не включён.
 */
function mail_build_mime(array $settings, array $message): string
{
    $boundary = '=_peopleproject_' . bin2hex(random_bytes(16));
    $to = ($message['toName'] !== '' ? mail_encode_header($message['toName']) . ' ' : '') . '<' . $message['toEmail'] . '>';
    $headers = [
        'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
        'From: ' . mail_encode_header($settings['fromName']) . ' <' . $settings['fromAddress'] . '>',
        'To: ' . $to,
        'Subject: ' . mail_encode_header($message['subject']),
        'Message-ID: ' . $message['messageId'],
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
    ];
    return implode("\r\n", $headers) . "\r\n\r\n"
        . '--' . $boundary . "\r\n" . mail_mime_part('text/plain', $message['text'])
        . '--' . $boundary . "\r\n" . mail_mime_part('text/html', $message['html'])
        . '--' . $boundary . "--\r\n";
}
