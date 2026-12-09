"""Создаёт собственную SVG-карту вызовов; исходный движок, секреты и БД не читает."""
from html import escape
from pathlib import Path
import textwrap

ROOT = Path(__file__).resolve().parents[2]
W, H = 2840, 2710
LANES = [
    ('Студент в ЛК', '#e7f1eb', [
        ('Движок → наш контроллер', 'application/controllers/EventsController.php', 'dispatchAction()', 'Родной Router вызывает новый контроллер. Вход/меню/layout принадлежат ЛК. Исходные файлы движка не меняются.'),
        ('Подключение и личность', 'bridge/PortalRuntime.php → BridgeKernel.php', 'kernel() → handle() → TrustedHost::viewer()', 'Callback владельца подтверждает личность и events.view. null/false запрещает доступ. zachetka из браузера не является входом.'),
        ('Список или карточка', 'app/modules/events/Controllers/EventsController.php', 'index() / detail() → EventsModel', 'GET /events и /events/requests/{requestid}. Модель вызывает WorkspaceGateway::invitations()/invitation().'),
        ('Персональная видимость', 'app/modules/events/Infrastructure/WorkspaceGateway.php', 'verifiedViewer() → invitationView()', 'SELECT users/user_roles и invitations WHERE user_id=current. Чужой ID: 404. Только свой ответ, без других студентов.'),
        ('Студент нажимает кнопку', 'Views/detail.php → portal-events/forms.js', 'respond() → EventsModel::respond()', 'POST action + собственный CSRF + operationKey. reserve заранее предупреждает о резерве; JS улучшает обычную форму.'),
        ('Проверка и изменение', 'WorkspaceGateway.php → workspace/participation.php', 'command() → respond() → резерв/уведомления', 'Общий mutex, повтор личности и прав. Лимит, время, конфликт и окончательный отказ. Изменение invitations; FIFO-автозамена.'),
        ('Ответ и безопасный HTML', 'Views/ViewText.php; portal-events/status.js', 'escape() / textContent', 'GET: фрагмент в родном View/layout. POST: результат/актуальная карточка. htmlspecialchars защищает HTML-контекст, PDO - SQL.'),
    ]),
    ('Преподаватель в 1С', '#e9eef7', [
        ('Пункт меню и текущий пользователь', 'Исходники 1С/PeopleProject/Ext/ObjectModule.bsl', 'СведенияОВнешнейОбработке() / ТехническаяУчётка()', 'Администратор регистрирует EPF один раз. Сервер 1С читает UUID и ФИО текущей учётки. Права открытия и HTTP задаёт вуз.'),
        ('Закрытый конфиг сервера 1С', 'КаталогПрограммы()/conf/peopleproject-onec.json', 'ФайлНастроек() → НастройкиСервиса() → ОтправитьHTTP()', 'Администратор задаёт host/port/protocol/basePath/token в JSON серверного runtime. Форма не получает секрет. Для смены адреса править BSL не требуется.'),
        ('Четыре формы и команды', 'Forms/Main → Reports → RequestCard → Edit', 'МоиЗаявки() → ОткрытьКарточку() → ИзменитьЗаявку()', 'Main: создание и группы. Reports: свой список. RequestCard: сводка/ответы/состояние. Edit: правки. Обмен через ObjectModule::РезультатКоманды().'),
        ('Собственный сервисный маршрут', 'OneceventsController → NativeOnecService.php', 'dispatchAction() → run() → onec_teacher_http()', 'POST /events/service/onec/v1/*; HTTPS + отдельный Bearer, schemaVersion=1. Cookie/Origin отвергаются; сессия ЛК не нужна.'),
        ('Ленивое PDO собственной БД', 'bridge/LegacyGateway.php → app/database.php', 'openDatabase() → database() → new PDO(...)', 'После проверки Bearer/TLS. Только своя БД модуля из appConfigFile; не БД движка ЛК, 1С или внешнего справочника. Соединение создаётся лениво.'),
        ('Свежий автор и права', 'teacher-auth.php / teacher-identity.php', 'onec_teacher_authenticate() → onec_teacher_identity()', 'source+UUID → onec_teacher_identities. admitted-platform-users: внешний teacher без email/локального входа; admin не назначается.'),
        ('Создание direct', 'app/integrations/onec/teacher-commands.php → app/integrations/onec/requests.php → app/backend/workspace/direct-creation.php', 'onec_teacher_create() → onec_receive() → createDirect()', 'Под mutex: requests и персональные invitations. externalId/Idempotency-Key сохраняются при повторе. Сразу студенты, без старост/кураторов.'),
        ('Свои отчёты и изменения', 'teacher-read.php / teacher-responses.php', 'requests/query, detail, responses/query', 'Проверяется source + текущий UUID + author_id. Итоги по всем своим заявкам; bounded страницы имён/ответов/резерва. Чужие ID: 404.'),
        ('Ответ в форме', 'ObjectModule.bsl → Main / Reports / RequestCard / Edit', 'РазобратьОтвет() / РезультатКоманды()', '422: исправление данных; неизвестный результат: повтор того же тела/ключа. Bearer остаётся на сервере, не в форме/журнале.'),
    ]),
    ('Справочник и БД', '#f4eee4', [
        ('Закрытые конфиги', 'config/modules/svgu.example.php', 'profiles.students + sourceGroups', 'Оператор задаёт private JSON/TLS/CA/allowlist. Публичной admin-страницы нет. Собственная БД модуля отделена от lkstudent и БД ЛК.'),
        ('Проверка соединения CLI', 'scripts/sdo/portal-db-check.php', 'CliCommand::execute() → DatabaseProbe::run()', 'students/lk: SELECT 1, metadata и WHERE 1=0 без строк людей. schedule: SCHEMA_UNKNOWN. HTTP получает 404 до чтения конфига.'),
        ('Внешний read-only источник', 'group-catalogue/Options.php', 'read() → connect()', 'Только lkstudent: группы и разрешённые id/zachetka/group/ФИО/email. Телефон и образовательный профиль не читаются. Ошибка не равна пустой выгрузке.'),
        ('Предпросмотр и применение', 'group-catalogue/SyncService.php', 'run() → plan() → apply()', 'CLI source-groups.php: preview по умолчанию; apply требует hash. Дубли/смена номера/ручные связи дают конфликт. Под mutex меняется только своя БД.'),
        ('Минимальная локальная связь', '018_source_student_identities.sql', 'source + student_number → users.id', '[ПДн] номер, ID, имя и контакт. origin_owned/managed_group_id защищают чужие профили/членства. Отсутствующие люди не удаляются.'),
        ('Каталог для 1С', 'teacher-groups.php / direct-availability.php', 'directGroupIds() / availabilityDirect()', 'Группы из собственного mapping groupProvider. Действующие студенты обязательны, ответственные нет. Расписание считает сервер; unknown ≠ free.'),
        ('Доверенный вход студента', 'group-catalogue/StudentIdentity.php', 'resolveByTrustedStudentNumber()', 'Владелец передаёт source и доверенный zachetka → локальный viewer. Только после входа движком. Номер не открывает сессию; внешний источник на клик не нужен.'),
    ]),
    ('Уведомления и ограничения', '#f3e9ec', [
        ('Событие домена', 'notifications.php / notification-policy.php', 'notify_user() / notification_external_allowed()', 'Direct: приглашение сразу студенту. Свои нажатия не дублируются. Автору - только полный набор; автоизменения участия сообщаются.'),
        ('Кому отправлять', 'notification-recipient.php', 'notification_recipient_email()', 'Выбран один канал. Локальный email либо разрешённый source contact. Нет валидного адреса - нет задания. Контакты других студентов не раскрываются.'),
        ('Собственная очередь', 'email_outbox; email-delivery/claims.php', 'email_claim_next()', 'Повторно проверяются доступ, канал, адрес и актуальность события. Отказавшиеся/вышедшие исключены из массовых обновлений/отмены.'),
        ('Квота и SMTP', 'scripts/email-worker.php; backend/mail/', 'email-delivery → SMTP transport', 'Включается оператором. В SDO dailyLimit=null: без квоты; legacy300 только для прежнего канала. TLS + AUTH; пароль вне кода/архива. Успех SMTP не гарантирует прочтение.'),
        ('MAX выключен', 'max-client.php / max-link/profile.php', 'max_configured() / max_profile_linking_enabled()', 'enabled=false и profileLinkingEnabled=false. Выдача и приём кода отключены. Прежние связи не удаляются, автоматического fallback нет.'),
        ('Настройки университета', 'Приватный appConfigFile: mail / max', 'Никаких реальных отправок в тестах', 'SMTP сервиса задаёт владелец. Для автора 1С не создаётся фиктивный email. Передача доставки вузу - отдельный будущий адаптер.'),
        ('Приёмка в целевой среде', 'PDF: Обработка 1С - установка и работа', 'Windows ПРОФ + тестовый ЛК', 'Сборка EPF проверена нативно, формы требуют открытия/прав. Callbacks, MySQL/TLS, расписание и пользовательский пилот ещё подключаются владельцем.'),
    ]),
]


def lines(value, width):
    """Переносит только собственные подписи; не меняет исходные пути/параметры."""
    return textwrap.wrap(value, width, break_long_words=True, break_on_hyphens=False)


def node(x, y, title, path, functions, meaning):
    """Рисует один блок с точкой входа, путём и целью; все строки XML-экранируются."""
    parts = [f'<rect x="{x}" y="{y}" width="650" height="234" rx="15" fill="white" stroke="#c5d2cc"/>']
    cursor = y + 30
    for value, size, color, width in [(title, 22, '#173e32', 44), (path, 16, '#64746f', 58),
                                      (functions, 17, '#274e7a', 58), (meaning, 19, '#243a32', 55)]:
        for line in lines(value, width):
            parts.append(f'<text x="{x+18}" y="{cursor}" font-size="{size}" fill="{color}">{escape(line)}</text>')
            cursor += size + 5
        cursor += 3
    if cursor > y + 236:
        raise ValueError('SVG-блок переполнен: ' + title)
    return ''.join(parts)


def main():
    """Записывает SVG с масштабируемыми подписями и явными границами; сети/БД нет."""
    out = [f'<svg xmlns="http://www.w3.org/2000/svg" width="{W}" height="{H}" viewBox="0 0 {W} {H}">',
           '<defs><marker id="arrow" markerWidth="8" markerHeight="8" refX="7" refY="3" orient="auto"><path d="M0,0 L7,3 L0,6" fill="#537166"/></marker></defs>',
           '<rect width="100%" height="100%" fill="#f9fbfa"/><g font-family="DejaVu Sans, sans-serif">',
           '<text x="40" y="48" font-size="34" font-weight="bold" fill="#173e32">ПОКЕМОН: контроллер ЛК, обработка 1С и данные</text>',
           '<text x="40" y="83" font-size="20" fill="#64746f">10.12.2026 · application/assets/modules → «ЛК» · app/API/config/scripts → «Серверная часть» · ObjectModule/Forms → «Исходники 1С» · агент Codex</text>']
    for index, (title, fill, boxes) in enumerate(LANES):
        x = 40 + index * 700
        out += [f'<rect x="{x}" y="110" width="670" height="2420" rx="18" fill="{fill}"/>',
                f'<text x="{x+14}" y="148" font-size="27" font-weight="bold" fill="#173e32">{escape(title)}</text>']
        for number, box in enumerate(boxes):
            y = 175 + number * 258
            out.append(node(x + 10, y, *box))
            if number < len(boxes)-1:
                out.append(f'<path d="M{x+335},{y+235} V{y+256}" stroke="#537166" stroke-width="3" marker-end="url(#arrow)"/>')
    # Связь данных проходит в промежутке соседних колонок, не перекрывая подписи узлов.
    out += ['<path d="M750,1840 H725 V1066 H700" fill="none" stroke="#274e7a" stroke-width="3" marker-end="url(#arrow)"/>',
            '<text x="734" y="1450" transform="rotate(-90 734 1450)" text-anchor="middle" font-size="15" fill="#274e7a" stroke="#f9fbfa" stroke-width="6" paint-order="stroke">Персональные приглашения в БД</text>',
            '<rect x="40" y="2560" width="2770" height="110" rx="15" fill="#173e32"/>',
            '<text x="65" y="2593" font-size="24" fill="white">Общая собственная БД модуля: users / группы / requests.workflow / invitations / резерв / mappings / очередь / idempotency</text>',
            '<text x="65" y="2625" font-size="20" fill="white">Любая команда записи: свежая личность и права → общий command_mutex → проверки → транзакция → результат. SQL-параметры, не строковая подстановка.</text>',
            '<text x="65" y="2656" font-size="20" fill="white">Профиль движка, внешний lkstudent и источник расписания не смешиваются с этой схемой. Секреты хранятся только в закрытых конфигурациях.</text>', '</g></svg>']
    target = ROOT / 'output/diagrams/svgu-module-flow.svg'
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_text('\n'.join(out), encoding='utf-8')
    print(target)


if __name__ == '__main__':
    main()
