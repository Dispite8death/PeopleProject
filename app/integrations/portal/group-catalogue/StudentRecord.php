<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** Нормализует только согласованную проекцию студента; значения являются ПДн и не идут в CLI-отчёт. */
final class StudentRecord
{
    /**
     * @param array $row id/zachetka/group_name/surname/name/patronymic/email из одного source snapshot.
     * @return array Канонические rowId/number/group/name/email/hash плюс безопасные предупреждения.
     * @throws Failure При отсутствующем номере/ФИО/ID; не подставляет вымышленные данные или email.
     */
    public static function normalize(array $row): array
    {
        $rawId = $row['id'] ?? null;
        $id = is_string($rawId) || is_int($rawId) ? (string)$rawId : '';
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id) || (int)$id > 2147483647) throw new Failure('SOURCE_STUDENT_ID_INVALID', 'Некорректный ключ строки источника.', 4);
        $number = self::number($row['zachetka'] ?? null, $id);
        $group = Labels::normalize($row['group_name'] ?? null);
        if ($group === null) throw new Failure('SOURCE_STUDENT_GROUP_INVALID', 'Строка выбранного состава не содержит группы.', 4, ['sourceRowId' => $id]);
        $parts = [];
        foreach (['surname', 'name', 'patronymic'] as $key) {
            $text = self::text($row[$key] ?? '', 45, $id);
            if ($text !== '') $parts[] = $text;
        }
        $name = implode(' ', $parts);
        if ($name === '' || mb_strlen($name) > 120) throw new Failure('SOURCE_STUDENT_NAME_INVALID', 'Имя студента отсутствует либо не помещается в локальный профиль; автоматическая подмена запрещена.', 4, ['sourceRowId' => $id]);
        $rawEmail = self::text($row['email'] ?? '', 45, $id);
        $email = $rawEmail !== '' && filter_var($rawEmail, FILTER_VALIDATE_EMAIL) ? $rawEmail : null;
        $record = ['rowId' => $id, 'number' => $number, 'group' => $group, 'name' => $name, 'email' => $email];
        $record['hash'] = hash('sha256', json_encode($record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $record['warnings'] = $rawEmail !== '' && $email === null ? [['sourceRowId' => $id, 'code' => 'INVALID_NOTIFICATION_EMAIL_IGNORED']] : [];
        return $record;
    }

    /** @param mixed $value Номер как строка; ведущие нули сохраняются. @param ?string $rowId Только metadata ошибки. @return string Ключ до45Unicodeсимволов. @throws Failure null/пусто/контрольные байты не дают частичного состава. */
    public static function number(mixed $value, ?string $rowId = null): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) throw new Failure('SOURCE_STUDENT_NUMBER_REQUIRED', 'Нужен непустой уникальный номер студбилета.', 4, ['sourceRowId' => $rowId]);
        $number = trim($value, ' ');
        if ($number === '' || mb_strlen($number) > 45 || preg_match('/[\p{C}\p{Zl}\p{Zp}]|^\s|\s$/u', $number)) {
            throw new Failure('SOURCE_STUDENT_NUMBER_REQUIRED', 'Номер студбилета отсутствует или имеет недопустимый формат.', 4, ['sourceRowId' => $rowId]);
        }
        return $number;
    }

    /** @param mixed $value Nullable строка source. @param int $max Подтверждённый varchar. @param string $rowId Ошибка без значения ПДн. @return string Trim UTF-8 без управляющих символов. */
    private static function text(mixed $value, int $max, string $rowId): string
    {
        if ($value === null) return '';
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max || preg_match('/[\x00-\x1f\x7f-\x9f\p{Zl}\p{Zp}]/u', $value)) {
            throw new Failure('SOURCE_STUDENT_TEXT_INVALID', 'Поле строки источника имеет недопустимый формат.', 4, ['sourceRowId' => $rowId]);
        }
        return preg_replace('/^\s+|\s+$/u', '', $value);
    }
}
