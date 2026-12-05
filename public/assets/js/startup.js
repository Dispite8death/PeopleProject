(function (window, document) {
  'use strict';

  var owner = document.currentScript;
  var source = owner ? owner.getAttribute('data-app-src') : null;
  var app = document.getElementById('app');
  var bundle = null;
  var watchdog = null;
  var state = 'pending';

  function stopWatching(removeReady) {
    if (watchdog !== null) {
      window.clearTimeout(watchdog);
      watchdog = null;
    }
    window.removeEventListener('error', runtimeError);
    window.removeEventListener('unhandledrejection', rejectedPromise);
    if (removeReady) {
      document.removeEventListener('pokemon:ready', ready);
      window.removeEventListener('pokemon:ready', ready);
    }
    if (bundle) {
      bundle.onerror = null;
      bundle.onload = null;
    }
  }

  function ready() {
    state = 'ready';
    stopWatching(true);
    if (app) app.removeAttribute('data-startup-error');
  }

  function appendText(parent, tag, text) {
    var element = document.createElement(tag);
    element.textContent = text;
    parent.appendChild(element);
    return element;
  }

  function fail(code) {
    if (state !== 'pending') return;
    // A rendered form must survive even if its ready event was missed.
    if (!app || !app.querySelector('.initial-loading[aria-busy="true"]')) {
      ready();
      return;
    }
    state = 'failed';
    // Retain only ready: a slow bundle may still finish and render normally.
    stopWatching(false);
    app.setAttribute('data-startup-error', code);
    while (app.firstChild) app.removeChild(app.firstChild);
    var main = document.createElement('main');
    main.className = 'initial-loading';
    main.setAttribute('role', 'alert');
    appendText(main, 'h1', 'Не удалось загрузить приложение');
    appendText(main, 'p', 'Проверьте подключение к интернету и попробуйте обновить страницу.');
    var retry = appendText(main, 'button', 'Обновить страницу');
    retry.type = 'button';
    retry.className = 'button primary';
    retry.addEventListener('click', function () { window.location.reload(); });
    app.appendChild(main);
  }

  function runtimeError() { fail('script-runtime'); }
  function rejectedPromise() { fail('promise-rejection'); }

  document.addEventListener('pokemon:ready', ready);
  window.addEventListener('pokemon:ready', ready);
  window.addEventListener('error', runtimeError);
  window.addEventListener('unhandledrejection', rejectedPromise);

  // A literal same-origin asset path supplied by the server, never location,
  // fragment or arbitrary query parameters. The optional query is a build id.
  if (!source || !/^\/assets\/js\/app\.bundle\.js(?:\?v(?:=[A-Za-z0-9._-]+)?)?$/.test(source)) {
    fail('configuration');
    return;
  }

  bundle = document.createElement('script');
  bundle.type = 'text/javascript';
  bundle.async = true;
  bundle.src = source;
  bundle.onerror = function () { fail('script-load'); };
  // Download/evaluation completion is earlier than asynchronous app readiness.
  bundle.onload = function () {};
  watchdog = window.setTimeout(function () { fail('timeout'); }, 20000);
  try {
    (document.head || document.body).appendChild(bundle);
  } catch (error) {
    fail('script-load');
  }
}(window, document));
