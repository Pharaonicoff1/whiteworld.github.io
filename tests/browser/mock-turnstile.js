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

  window.turnstile = {
    render: function (el, opts) {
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

  if (onloadName && typeof window[onloadName] === 'function') {
    window[onloadName]();
    window.__turnstileOnloadCalled = true;
  } else {
    // именно этот путь и ломает страницу в бою
    window.__turnstileOnloadMissed = true;
  }
})();
