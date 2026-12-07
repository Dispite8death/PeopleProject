/** @module portal-events/navigation Проверка переходов и отправок в пределах своего раздела ЛК. */

/**
 * Разрешает same-origin URL только внутри серверного basePath модуля.
 * @param {HTMLElement} root Собственный контейнер с data-base-path и ownerDocument.baseURI.
 * @param {string} target Адрес из action формы либо проверенного ответа контроллера.
 * @returns {string|null} Корневой путь с query/hash либо null; внешнего перехода не выполняет.
 */
export function localURL(root, target) {
  try {
    if (typeof target !== 'string' || !target) return null;
    const prefix = String(root.dataset.basePath || '').replace(/\/+$/, '');
    if (!/^\/(?!\/)/.test(prefix) || /[\x00-\x20\\]/.test(prefix)) return null;
    const base = new URL(root.ownerDocument.baseURI);
    const url = new URL(target, base);
    if (url.origin !== base.origin || url.username || url.password) return null;
    const decoded = decodeURIComponent(url.pathname);
    if (/[\x00-\x20\\]/.test(decoded) || /(?:^|\/)\.\.(?:\/|$)/.test(decoded)) return null;
    if (decoded !== prefix && !decoded.startsWith(prefix + '/')) return null;
    return url.pathname + url.search + url.hash;
  } catch {
    return null;
  }
}

/**
 * Выполняет стандартную навигацию в том же окне; хост может передать свой navigate в mount().
 * @param {HTMLElement} root Контейнер с собственным document; глобальный router не подменяется.
 * @param {string} url Уже разрешённый localURL корневой путь раздела.
 * @returns {void} Передаёт переход обычному location.assign браузера.
 */
export function browserNavigate(root, url) {
  root.ownerDocument.defaultView.location.assign(url);
}
