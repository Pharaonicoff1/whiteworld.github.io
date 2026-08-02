/**
 * Достоверная имитация challenges.cloudflare.com/turnstile/v0/api.js.
 *
 * Ключевое поведение настоящего скрипта, которое мы воспроизводим:
 * он читает имя функции из ?onload=... и вызывает её СРАЗУ при своём
 * выполнении. Если функции на тот момент нет — он просто ничего не делает
 * и виджет никогда не рендерится.
 */
(function () {
  var me = document.currentScript;
  var onloadName = null;
  if (me && me.src) {
    var m = me.src.match(/[?&]onload=([^&]+)/);
    if (m) onloadName = decodeURIComponent(m[1]);
  }

  // Настоящий api.js считает уже занятый window.turnstile признаком
  // повторного подключения и молча уходит, не установив свой API:
  // "[Cloudflare Turnstile] Turnstile already has been loaded.
  //  Was Turnstile imported multiple times?"
  // Занять это имя может не только второй тег скрипта, но и обычный
  // <div id="turnstile"> — браузер сам заводит такое свойство window.
  if (window.turnstile) {
    window.__turnstileScriptRan = true;
    window.__turnstileNameTaken = true;
    return;
  }

  window.turnstile = {
    render: function (el, opts) {
      window.__tsRenderOpts = opts || {};
      window.__tsCallback = opts && opts.callback;
      return 'mock-widget-1';
    },
    reset: function () {},
    execute: function () {
      setTimeout(function () {
        if (window.__tsCallback) window.__tsCallback('mock-token');
      }, 20);
    }
  };

  window.__turnstileScriptRan = true;

  if (!onloadName) {
    // страница не просила колбэк — значит и промахнуться нечем
    window.__turnstileOnloadRequested = false;
  } else if (typeof window[onloadName] === 'function') {
    window.__turnstileOnloadRequested = true;
    window[onloadName]();
    window.__turnstileOnloadCalled = true;
  } else {
    // именно этот путь и ломал страницу в бою
    window.__turnstileOnloadRequested = true;
    window.__turnstileOnloadMissed = true;
  }
})();
