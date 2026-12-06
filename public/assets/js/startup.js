/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module startup.js
 */

{
  'use strict';
  const owner = document.currentScript;
  const loader = {
    source: owner ? owner.getAttribute('data-app-src') : null,
    app: document.getElementById('app'),
    module: null,
    watchdog: null,
    state: 'pending'
  };
  /**
   * Снимает наблюдение за запуском и при необходимости обработчики готовности.
   * @param {boolean} removeReady Нужно ли снять также обработчики готовности.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с DOM, таймером и событиями запуска; учётные данные и адрес страницы не читает.
   */
  function stopWatching(removeReady) {
    if (loader.watchdog !== null) window.clearTimeout(loader.watchdog);
    loader.watchdog = null;
    window.removeEventListener('error', runtimeError);
    window.removeEventListener('unhandledrejection', rejectedPromise);
    if (removeReady) {
      document.removeEventListener('pokemon:ready', ready);
      window.removeEventListener('pokemon:ready', ready);
    }
    if (loader.module) {
      loader.module.onerror = null;
      loader.module.onload = null;
    }
  }
  /**
   * Фиксирует готовность приложения и защищает уже открытую форму от поздних ошибок.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с DOM, таймером и событиями запуска; учётные данные и адрес страницы не читает.
   */
  function ready() {
    loader.state = 'ready';
    stopWatching(true);
    if (loader.app) loader.app.removeAttribute('data-startup-error');
  }
  /**
   * Добавляет элемент с безопасным textContent вместо HTML ошибки.
   * @param {HTMLElement} parent Родитель добавляемого элемента.
   * @param {string} tag Известное имя создаваемого HTML-элемента.
   * @param {string} text Текст поля либо безопасного уведомления.
   * @returns {HTMLElement} Созданный и добавленный элемент с безопасным текстом.
   * @remarks Работает только с DOM, таймером и событиями запуска; учётные данные и адрес страницы не читает.
   */
  function appendText(parent, tag, text) {
    const element = document.createElement(tag);
    element.textContent = text;
    parent.appendChild(element);
    return element;
  }
  /**
   * Показывает фиксированную ошибку запуска, не раскрывая техническое содержимое.
   * @param {string} code Безопасный код состояния, не секрет доступа.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с DOM, таймером и событиями запуска; учётные данные и адрес страницы не читает.
   */
  function fail(code) {
    if (loader.state !== 'pending') return;
    // Уже открытая форма сохраняется, даже если событие готовности запоздало.
    if (!loader.app || !loader.app.querySelector('.initial-loading[aria-busy="true"]')) {
      ready();
      return;
    }
    loader.state = 'failed';
    stopWatching(false);
    loader.app.setAttribute('data-startup-error', code);
    while (loader.app.firstChild) loader.app.removeChild(loader.app.firstChild);
    const main = document.createElement('main');
    main.className = 'initial-loading';
    main.setAttribute('role', 'alert');
    appendText(main, 'h1', 'Не удалось загрузить приложение');
    appendText(main, 'p', 'Проверьте подключение к интернету и попробуйте обновить страницу.');
    const retry = appendText(main, 'button', 'Обновить страницу');
    retry.type = 'button';
    retry.className = 'button primary';
    retry.addEventListener('click',
    /**
     * Перезагружает страницу после явно выбранной повторной попытки запуска.
     * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
     * @remarks Работает только с DOM, таймером и событиями запуска; учётные данные и адрес страницы не читает.
     */
    function reloadPage() {
      window.location.reload();
    });
    loader.app.appendChild(main);
  }
  /**
   * Преобразует раннюю ошибку скрипта в безопасное состояние запуска.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с DOM, таймером и событиями запуска; учётные данные и адрес страницы не читает.
   */
  function runtimeError() {
    fail('script-runtime');
  }
  /**
   * Обрабатывает отклонение Promise до готовности приложения.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с DOM, таймером и событиями запуска; учётные данные и адрес страницы не читает.
   */
  function rejectedPromise() {
    fail('promise-rejection');
  }
  /**
   * Подключает только собственный entry ESM и наблюдает за его готовностью.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с DOM, таймером и событиями запуска; учётные данные и адрес страницы не читает.
   */
  function startLoader() {
    document.addEventListener('pokemon:ready', ready);
    window.addEventListener('pokemon:ready', ready);
    window.addEventListener('error', runtimeError);
    window.addEventListener('unhandledrejection', rejectedPromise);
    // Разрешены только собственные entry-модули; адресная строка не используется.
    const allowed = /^\/assets\/js\/(?:build\/[a-f0-9]{16}\/)?app\.js(?:\?v(?:=[A-Za-z0-9._-]+)?)?$/;
    if (!loader.source || !allowed.test(loader.source)) {
      fail('configuration');
      return;
    }
    loader.module = document.createElement('script');
    loader.module.type = 'module';
    loader.module.async = true;
    loader.module.src = loader.source;
    loader.module.onerror =
    /**
     * Показывает безопасное пояснение ошибки загрузки собственного ESM-графа.
     * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
     * @remarks Работает только с DOM, таймером и событиями запуска; учётные данные и адрес страницы не читает.
     */
    function moduleError() {
      fail('script-load');
    };
    loader.module.onload =
    /**
     * Сохраняет ожидание pokemon:ready после события load; асинхронный вход ещё может выполняться.
     * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
     * @remarks Работает только с DOM, таймером и событиями запуска; учётные данные и адрес страницы не читает.
     */
    function moduleEvaluated() {};
    loader.watchdog = window.setTimeout(
    /**
     * Показывает безопасную ошибку, если приложение не объявило готовность за 20 секунд.
     * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
     * @remarks Работает только с DOM, таймером и событиями запуска; учётные данные и адрес страницы не читает.
     */
    function startupTimeout() {
      fail('timeout');
    }, 20000);
    try {
      (document.head || document.body).appendChild(loader.module);
    } catch {
      fail('script-load');
    }
  }
  startLoader();
}
