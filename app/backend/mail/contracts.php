<?php
declare(strict_types=1);

/** Контракт одной доставки; конкретный транспорт не управляет очередью и квотой. */
interface MailTransport
{
    /**
     * Передаёт одно подготовленное письмо внешнему SMTP либо сообщает безопасную ошибку.
     * @param array{toEmail:string,toName:string,subject:string,text:string,html:string,messageId:string} $message Содержимое без вложений.
     * @return void Успех означает SMTP 250, а не получение во «Входящих».
     * @throws MailDeliveryException При проверке данных, отказе или неизвестном исходе.
     */
    public function send(array $message): void;
}

/** Безопасная ошибка доставки без SMTP-транскрипта, адресов и пароля. */
final class MailDeliveryException extends RuntimeException
{
    /**
     * Создаёт машинный результат для очереди доставки.
     * @param string $codeKey Стабильный код без текста внешнего сервера.
     * @param bool $retryable Разрешён ли повтор после доказанного непринятия.
     * @param bool $uncertain Могло ли письмо быть принято без подтверждения.
     * @return void Исключение хранит только перечисленные признаки.
     */
    public function __construct(
        public readonly string $codeKey,
        public readonly bool $retryable = false,
        public readonly bool $uncertain = false
    ) {
        parent::__construct($codeKey);
    }
}
