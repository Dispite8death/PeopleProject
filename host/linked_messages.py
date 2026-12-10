"""Строгое извлечение user-visible ввода из штатного linked-chat envelope, не общих tools."""

import html
import re


ENVELOPE = re.compile(
    r"\A<codex_delegation>\n  <source_thread_id>([^<]*)</source_thread_id>"
    r"\n  <input>([^<]*)</input>\n</codex_delegation>\Z", re.S)


def linked_input(item: dict, caller_thread_id: str | None) -> str | None:
    """Берёт только полный send_message envelope нашего caller; ID и прочие outputs не выдаёт.

    Отсутствующий caller, чужой source, partial/truncated и неканоническая XML-строка
    дают None. Текст декодируется ровно один раз и остаётся обычными данными для UI.
    Сеть/файлы/БД не используются; принадлежность к конкретному relay receipt не заявляется.
    """
    if not isinstance(caller_thread_id, str) or not caller_thread_id:
        return None
    if (item.get("type") != "functionCallOutput" or item.get("namespace") != "codex_app"
            or item.get("name") != "send_message_to_thread"):
        return None
    output = item.get("output")
    if not isinstance(output, dict) or output.get("truncated") is not False:
        return None
    text = output.get("text")
    if not isinstance(text, str) or len(text) > 200000:
        return None
    match = ENVELOPE.fullmatch(text)
    if match is None:
        return None
    source, encoded_input = match.groups()
    if source != html.escape(caller_thread_id, quote=False):
        return None
    value = html.unescape(encoded_input)
    if html.escape(value, quote=False) != encoded_input:
        return None
    return value or None


def linked_input_missing(item: dict, caller_thread_id: str | None) -> bool:
    """Помечает пропуск только после полного доверенного source-заголовка; partial source не угадывает."""
    if not isinstance(caller_thread_id, str) or not caller_thread_id:
        return False
    if (item.get("type") != "functionCallOutput" or item.get("namespace") != "codex_app"
            or item.get("name") != "send_message_to_thread"):
        return False
    output = item.get("output")
    text = output.get("text") if isinstance(output, dict) else None
    prefix = ("<codex_delegation>\n  <source_thread_id>"
              + html.escape(caller_thread_id, quote=False) + "</source_thread_id>\n  <input>")
    return isinstance(text, str) and text.startswith(prefix) and linked_input(item, caller_thread_id) is None
