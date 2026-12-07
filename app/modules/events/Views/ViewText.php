<?php
declare(strict_types=1);

namespace PeopleProject\Events\Views;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/** Чистые текстовые преобразования представлений; БД, сессия и сеть не используются. */
final class ViewText
{
    /**
     * Кодирует обычный текст для HTML-текста и значений атрибутов в кавычках.
     * @param mixed $value Скаляр либо null; неподдерживаемое значение превращается в пустую строку.
     * @return string HTML entities; это не кодирование SQL, URL или JavaScript.
     */
    public static function escape(mixed $value): string
    {
        $text = is_scalar($value) ? (string)$value : '';
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Форматирует серверное время события для чтения; исходный DTO не изменяется.
     * @param mixed $value ISO 8601 либо null; неверное значение не раскрывается пользователю.
     * @param string $timezone Согласованный часовой пояс отображения, по умолчанию Asia/Magadan.
     * @return string Дата/время либо «Не указано»; HTML-кодирование выполняет вызывающее представление.
     */
    public static function date(mixed $value, string $timezone = 'Asia/Magadan'): string
    {
        if (!is_string($value) || $value === '') return 'Не указано';
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone($timezone))->format('d.m.Y H:i');
        } catch (Exception) {
            return 'Не указано';
        }
    }

    /**
     * Возвращает пользовательскую подпись проверенного состояния приглашения.
     * @param mixed $state Код pending/accepted/reserved/declined/withdrawn/cancelled/completed/full.
     * @return string Фиксированная подпись; неизвестный код не вставляется в HTML.
     */
    public static function state(mixed $state): string
    {
        $key = is_string($state) ? $state : '';
        return ['pending' => 'Ожидает ответа', 'accepted' => 'Вы участвуете', 'reserved' => 'Вы в резерве',
            'declined' => 'Вы отказались', 'withdrawn' => 'Участие отменено', 'cancelled' => 'Мероприятие отменено',
            'completed' => 'Мероприятие завершено', 'full' => 'Основные места заняты'][$key] ?? 'Статус обновлён';
    }

    /**
     * Подписывает одно разрешённое сервером действие участия.
     * @param string $action accept/reserve/decline/withdraw; неизвестное действие не отображается.
     * @return string Подпись кнопки либо пустая строка.
     */
    public static function action(string $action): string
    {
        return ['accept' => 'Принять приглашение', 'reserve' => 'Встать в резерв',
            'decline' => 'Отказаться', 'withdraw' => 'Отменить участие'][$action] ?? '';
    }

    /**
     * Разрешает в атрибутах переходов только корневые пути своего сайта.
     * @param mixed $value Сформированный контроллером путь; произвольный внешний URL не принимается.
     * @return string Путь либо пустая строка при схеме, control-символах или переходе по .. .
     */
    public static function url(mixed $value): string
    {
        if (!is_string($value) || !str_starts_with($value, '/') || str_starts_with($value, '//')) return '';
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $value)) return '';
        $path = rawurldecode((string)parse_url($value, PHP_URL_PATH));
        return preg_match('~(?:^|/)\.\.(?:/|$)~', $path) ? '' : $value;
    }
}
