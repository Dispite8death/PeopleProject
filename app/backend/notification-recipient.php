<?php
declare(strict_types=1);
require_once __DIR__ . '/mail-transport.php';

/**
 * Выбирает почтовый адрес для разрешённой доставки, не создавая локальный логин из контакта источника.
 * @param PDO $db Собственная БД модуля, не внешняя lkstudent.
 * @param string $userId Уже авторизованный получатель уведомления из доменного события.
 * @param ?string $profileEmail Адрес users.email; null/пусто допускают контакт своего source mapping.
 * @return ?string Валидный адрес либо null; ФИО/телефон/секреты не читаются и сеть не открывается.
 * @throws PDOException Ошибка локального чтения; существующие локальные профили не меняются.
 */
function notification_recipient_email(PDO $db, string $userId, ?string $profileEmail): ?string
{
    if ($profileEmail !== null && $profileEmail !== '') return mail_valid_address($profileEmail) ? $profileEmail : null;
    // Совместимость с БД до добавления необязательной проекции контактов студентов.
    $table = row($db, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='source_student_identities'");
    if (!$table) return null;
    $source = row($db, 'SELECT notification_email FROM source_student_identities WHERE user_id=?', [$userId]);
    $address = $source['notification_email'] ?? null;
    return mail_valid_address($address) ? $address : null;
}
