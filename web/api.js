let csrf = '';
const messages = {
  desktop_socket_changed:'Подключение к Codex изменилось. Переподключите домашний агент.',
  mutation_disabled:'Отправка на домашнем агенте пока выключена.',
  desktop_tool_failed:'Codex не выполнил запрос. Подключение к приложению требует проверки.',
  inbox_storage_full:'На домашнем компьютере мало свободного места для вложения. Освободите место и отправьте файл снова.',
  project_registration_disabled:'Добавление новых проектов пока выключено. Доступны проекты, уже открытые в Codex.',
  delivery_uncertain:'Результат неизвестен — проверьте чат перед повтором.',
  ordinary_chatgpt_create_unavailable:'Создание обычного чата ChatGPT пока недоступно.',
  ordinary_chatgpt_attachments_unavailable:'Вложения обычного ChatGPT пока недоступны.',
  effort_requires_new_turn:'Codex уже начал ход. Отправьте дополнение с настройкой «Как в чате».',
  thread_effort_unavailable:'Эта модель или уровень сейчас недоступны. Обновите чат и проверьте выбор.',
  model_connection_unavailable:'Подключение к Desktop изменилось. Проверьте модель или выберите «Как в чате».',
  desktop_request_rejected:'Desktop отклонил запрос. Проверьте выбранный чат и разрешения на компьютере.',
  shared_desktop_unverified:'Общее подключение к Desktop не подтверждено. Проверьте агент.',
  thread_scope_mismatch:'Desktop вернул данные другого чата. Обновите список.',
  too_many_reads:'Загружается слишком много страниц. Повторите чтение через несколько секунд.',
  thread_state_changed:'Состояние чата изменилось. Обновите историю перед отправкой.',
  host_offline:'Домашний компьютер сейчас не на связи.'
};

/** Известные служебные коды переводятся; неизвестный текст всё равно выводится через textContent. */
export function safeMessage(value,fallback = 'Запрос не выполнен.') {
  const text = typeof value === 'string' ? value : value?.message || value?.code;
  return messages[text] || (typeof text === 'string' ? text : fallback);
}

/** Ошибка безопасного API: status/code нужны для обработки входа и неизвестной доставки. */
export class ApiError extends Error {
  constructor(message, status = 0, code = '') {
    super(message);
    this.status = status;
    this.code = code;
  }
}

/** Сохраняет CSRF только в памяти страницы; секреты не попадают в browser storage. */
export function session(value) {
  csrf = typeof value?.csrfToken === 'string' ? value.csrfToken : '';
}

/** Same-origin JSON/multipart запрос. Не повторяет POST автоматически. */
export async function api(path, options = {}) {
  const headers = new Headers(options.headers || {});
  const method = options.method || 'GET';
  let body = options.body;
  if (body && !(body instanceof FormData)) {
    headers.set('Content-Type', 'application/json');
    body = JSON.stringify(body);
  }
  if (method !== 'GET' && csrf) headers.set('X-CSRF-Token', csrf);
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(),options.body instanceof FormData ? 120000 : 30000);
  let response;
  try {
    response = await fetch(path, {method, headers, body, signal:controller.signal, credentials: 'same-origin', cache: 'no-store'});
  } catch {
    clearTimeout(timer);
    throw new ApiError(controller.signal.aborted ? 'Сервер не ответил вовремя. Проверяем состояние операции.' : 'Сервер недоступен. Проверьте подключение к сети.');
  }
  let value;
  try { value = await response.json(); }
  catch {
    clearTimeout(timer);
    if (controller.signal.aborted) throw new ApiError('Время ожидания ответа истекло.');
    throw new ApiError('Сервер вернул неподдерживаемый ответ.',response.status);
  }
  clearTimeout(timer);
  if (!response.ok) {
    const error = value?.error;
    const message = typeof error === 'string' ? error : error?.message;
    if (response.status === 401) window.dispatchEvent(new Event('remote-auth-required'));
    throw new ApiError(safeMessage(message), response.status, error?.code || '');
  }
  return value;
}

/** Кодирует только query-параметры; хост API всегда остаётся текущим origin. */
export function query(path, values) {
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(values)) {
    if (value !== undefined && value !== null && value !== '') params.set(key, value);
  }
  return path + (params.size ? '?' + params.toString() : '');
}
