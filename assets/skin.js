/* Страница загрузки скинов WhiteWorld.
 *
 * Файл внешний, потому что на /skin действует строгая CSP без unsafe-inline.
 * Команда и URL вставляются в DOM ТОЛЬКО через textContent — innerHTML в этом
 * файле не используется нигде.
 *
 * Клиентская валидация здесь нужна только для мгновенного отклика. Главной
 * остаётся серверная: сюда игрок может подсунуть что угодно.
 */
(function () {
  'use strict';

  var ENDPOINT = '/api/skin-upload.php';
  var MAX_BYTES = 2 * 1024 * 1024;
  var PNG_MAGIC = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a];

  var ERRORS = {
    not_png: 'Это не PNG-файл. Даже если расширение .png, внутри должен быть настоящий PNG — пересохрани картинку в этом формате.',
    bad_dimensions: 'Неподходящий размер скина. Нужен PNG 64×64 или 64×32.',
    bad_png_format: 'Заголовок PNG повреждён: указано несуществующее сочетание глубины цвета и типа. Пересохрани картинку в графическом редакторе.',
    apng_not_allowed: 'Это анимированный PNG. Скин должен быть обычной неподвижной картинкой.',
    corrupt_png: 'Файл повреждён и не читается. Попробуй скачать или сохранить скин заново.',
    file_too_large: 'Файл слишком большой — максимум 2 МБ. Обычный скин весит несколько килобайт.',
    no_file: 'Файл не выбран. Перетащи PNG в поле выше или нажми на него.',
    bad_request: 'Не удалось прочитать файл. Попробуй выбрать его заново.',
    bad_origin: 'Запрос отклонён. Открой страницу заново с сайта whiteworld.su.',
    captcha_failed: 'Не пройдена проверка «я не робот». Обнови страницу и попробуй ещё раз.',
    rate_limited: 'Слишком много запросов. Можно 5 скинов за 10 минут — подожди немного и попробуй снова.',
    service_busy: 'Сервис сейчас перегружен запросами. Попробуй через несколько минут.',
    mineskin_rate_limited: 'Генератор текстур сейчас перегружен. Подожди минуту и попробуй ещё раз.',
    mineskin_unavailable: 'Генератор текстур недоступен. Попробуй чуть позже — дело не в твоём скине.',
    timeout: 'Генерация заняла слишком долго. Попробуй ещё раз — обычно со второй попытки всё проходит.',
    generation_failed: 'Не получилось сгенерировать текстуру из этого файла. Проверь, что это обычный скин Minecraft.',
    method_not_allowed: 'Что-то пошло не так с запросом. Обнови страницу.',
    internal: 'Внутренняя ошибка. Попробуй ещё раз, а если повторится — напиши нам в Discord.',
    network: 'Нет связи с сервером. Проверь интернет и попробуй снова.',
    captcha_unavailable: 'Проверка «я не робот» не загрузилась. Обнови страницу или отключи блокировщик.'
  };

  var $ = function (id) { return document.getElementById(id); };
  var drop = $('drop'), fileInput = $('fileInput');
  var fileRow = $('fileRow'), fileThumb = $('fileThumb'), fileName = $('fileName'), fileSize = $('fileSize');
  var fileReset = $('fileReset');
  var previewWrap = $('previewWrap'), skinCanvas = $('skinCanvas');
  var previewFlat = $('previewFlat'), previewNote = $('previewNote');
  var alertBox = $('alert'), alertText = $('alertText');
  var submitBtn = $('submitBtn'), submitText = $('submitText'), spinner = $('spinner');
  var result = $('result'), commandText = $('commandText'), copyBtn = $('copyBtn'), copyLabel = $('copyLabel');

  var currentFile = null, currentUrl = null;
  var viewer = null, viewerFailed = false, waitingForViewer = false;
  var widgetId = null, tokenResolve = null, lastTurnstileError = null;
  var renderTries = 0, lastRenderFailure = null, widgetUsed = false;

  /* ---------- вспомогательное ---------- */

  function showError(code, extra) {
    var msg = ERRORS[code] || ERRORS.internal;
    if (code === 'bad_dimensions' && extra && extra.width) {
      msg += ' У тебя ' + extra.width + '×' + extra.height + '.';
    }
    // Код от Turnstile — единственная зацепка, если виджет не отдал токен.
    // Человеческая фраза остаётся первой, код идёт хвостом для поддержки.
    if (code === 'captcha_unavailable' && lastTurnstileError) {
      msg += ' (код ' + lastTurnstileError + ')';
    }
    alertText.textContent = msg; // только textContent, никакого innerHTML
    alertBox.classList.add('show');
  }
  function clearError() { alertBox.classList.remove('show'); }

  function humanSize(bytes) {
    if (bytes < 1024) return bytes + ' Б';
    if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1).replace('.0', '') + ' КБ';
    return (bytes / 1024 / 1024).toFixed(2) + ' МБ';
  }

  /* ---------- клиентская валидация (дубль серверной) ---------- */

  function validate(file) {
    return file.slice(0, 24).arrayBuffer().then(function (buf) {
      var head = new Uint8Array(buf);
      if (file.size > MAX_BYTES) return { code: 'file_too_large' };
      if (head.length < 24) return { code: 'not_png' };
      for (var i = 0; i < PNG_MAGIC.length; i++) {
        if (head[i] !== PNG_MAGIC[i]) return { code: 'not_png' };
      }
      if (!(head[12] === 0x49 && head[13] === 0x48 && head[14] === 0x44 && head[15] === 0x52)) {
        return { code: 'not_png' };
      }
      var dv = new DataView(buf);
      var w = dv.getUint32(16), h = dv.getUint32(20);
      if (!((w === 64 && h === 64) || (w === 64 && h === 32))) {
        return { code: 'bad_dimensions', width: w, height: h };
      }
      return null;
    });
  }

  /* ---------- превью ---------- */

  function selectedVariant() {
    var el = document.querySelector('input[name="variant"]:checked');
    return el ? el.value : 'auto';
  }

  function flatPreview(url) {
    skinCanvas.hidden = true;
    previewFlat.src = url;
    previewFlat.hidden = false;
    previewNote.hidden = false;
  }

  function render3d(url) {
    if (viewerFailed) { flatPreview(url); return; }

    // Библиотека лежит локально, но могла ещё не догрузиться. Это НЕ повод
    // ставить крест на 3D: показываем плоское превью и возвращаемся, когда
    // бандл появится. Окончательным сбоем считаем только реальную ошибку.
    if (typeof window.skinview3d === 'undefined') {
      flatPreview(url);
      if (!waitingForViewer) {
        waitingForViewer = true;
        var tries = 0;
        var timer = setInterval(function () {
          if (typeof window.skinview3d !== 'undefined') {
            clearInterval(timer);
            waitingForViewer = false;
            if (currentUrl) render3d(currentUrl);
          } else if (tries++ > 40) {
            clearInterval(timer);
            waitingForViewer = false;
            viewerFailed = true;
          }
        }, 250);
      }
      return;
    }

    try {
      var model = selectedVariant() === 'slim' ? 'slim' : 'default';
      if (!viewer) {
        viewer = new window.skinview3d.SkinViewer({ canvas: skinCanvas, width: 250, height: 330 });
        viewer.autoRotate = true;
        viewer.animation = new window.skinview3d.WalkingAnimation();
        if (viewer.controls) viewer.controls.enableZoom = false;
      }
      skinCanvas.hidden = false;
      previewFlat.hidden = true;
      previewNote.hidden = true;
      viewer.loadSkin(url, { model: model }).catch(function () {
        viewerFailed = true;
        flatPreview(url);
      });
    } catch (e) {
      viewerFailed = true;
      flatPreview(url);
    }
  }

  /* ---------- выбор файла ---------- */

  function acceptFile(file) {
    clearError();
    result.classList.remove('show');
    if (!file) return;

    validate(file).then(function (problem) {
      if (problem) { showError(problem.code, problem); reset(); return; }

      currentFile = file;
      if (currentUrl) URL.revokeObjectURL(currentUrl);
      currentUrl = URL.createObjectURL(file);

      fileName.textContent = file.name;
      fileSize.textContent = humanSize(file.size);
      fileThumb.src = currentUrl;
      fileRow.classList.add('show');
      previewWrap.classList.add('show');
      submitBtn.disabled = false;

      render3d(currentUrl);
    }).catch(function () { showError('bad_request'); });
  }

  function reset() {
    currentFile = null;
    if (currentUrl) { URL.revokeObjectURL(currentUrl); currentUrl = null; }
    fileInput.value = '';
    fileRow.classList.remove('show');
    previewWrap.classList.remove('show');
    result.classList.remove('show');
    submitBtn.disabled = true;
  }

  fileInput.addEventListener('change', function () {
    acceptFile(fileInput.files && fileInput.files[0]);
  });

  fileReset.addEventListener('click', function (e) {
    e.preventDefault(); e.stopPropagation();
    clearError(); reset();
  });

  ['dragenter', 'dragover'].forEach(function (ev) {
    drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('dragover'); });
  });
  ['dragleave', 'drop'].forEach(function (ev) {
    drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('dragover'); });
  });
  drop.addEventListener('drop', function (e) {
    var f = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
    if (f) acceptFile(f);
  });

  Array.prototype.forEach.call(document.querySelectorAll('input[name="variant"]'), function (radio) {
    radio.addEventListener('change', function () {
      Array.prototype.forEach.call(document.querySelectorAll('.variant'), function (el) {
        el.classList.toggle('checked', !!el.querySelector('input:checked'));
      });
      if (currentUrl && !viewerFailed) render3d(currentUrl);
    });
  });

  /* ---------- Turnstile (невидимый режим) ---------- */

  /**
   * Виджет создаём сами (render=explicit), но БЕЗ параметра onload у api.js.
   * onload — это имя глобальной функции, которую Cloudflare ищет сразу после
   * выполнения своего скрипта. api.js помечен async, этот файл — defer, и
   * порядок между ними не определён: когда api.js успевает первым, функции
   * ещё нет, Cloudflare пишет в консоль «Unable to find onload callback» и
   * дальше не инициализируется. Опрос ниже покрывает оба порядка сам, поэтому
   * onload не нужен вовсе — а без него и ломаться нечему.
   *
   * Параметры render() — только из таблицы конфигурации Turnstile:
   *   execution: 'execute'  — проверка запускается не при загрузке страницы,
   *                           а нашим turnstile.execute() по нажатию кнопки;
   *   appearance: 'execute' — до этого момента виджет не показывается.
   * Значения size: 'invisible' в API нет (допустимы normal/flexible/compact) —
   * невидимость задаётся типом виджета в панели Cloudflare, а не здесь.
   */

  /**
   * Возвращает API Turnstile — или null, если его ещё нет.
   *
   * Проверять window.turnstile на истинность недостаточно: браузер заводит
   * одноимённое свойство window для каждого id в разметке, и любой элемент
   * с id="turnstile" молча подменил бы собой API. Поэтому спрашиваем именно
   * про метод, которым собираемся пользоваться.
   */
  function turnstileApi() {
    var t = window.turnstile;
    return (t && typeof t.render === 'function') ? t : null;
  }

  function initTurnstile() {
    var api = turnstileApi();
    if (widgetId !== null || !api) return;
    var holder = $('turnstile-widget');
    if (!holder) return;
    renderTries++;
    try {
      var id = api.render(holder, {
        sitekey: holder.getAttribute('data-sitekey'),
        execution: 'execute',
        appearance: 'execute',
        'response-field': false, // формы тут нет, скрытый input не нужен
        callback: function (token) { if (tokenResolve) tokenResolve(token); },
        'error-callback': function (code) {
          // код нужен, чтобы сбой можно было разобрать: без него виджет
          // падает молча и снаружи не видно вообще ничего
          lastTurnstileError = code;
          if (window.console && console.warn) console.warn('Turnstile error:', code);
          if (tokenResolve) tokenResolve(null);
        }
      });
      // render() возвращает undefined, если в контейнере уже есть виджет.
      // Принять такое значение нельзя: undefined !== null, опрос бы решил,
      // что всё готово, а execute(undefined) потом ушёл бы в никуда.
      widgetId = (id === undefined || id === null) ? null : id;
      if (widgetId === null) {
        lastRenderFailure = 'render() вернул undefined';
        holder.textContent = ''; // освобождаем контейнер под повтор
      } else {
        lastRenderFailure = null;
      }
    } catch (e) {
      // причину прячем от посетителя, но храним: без неё сбой неразличим
      lastRenderFailure = 'исключение: ' + (e && e.message ? e.message : String(e));
      widgetId = null;
    }
  }

  initTurnstile(); // если api.js уже успел выполниться

  (function pollForTurnstile() {
    var tries = 0;
    var timer = setInterval(function () {
      if (widgetId !== null || tries++ > 60) { clearInterval(timer); return; }
      initTurnstile();
    }, 250);
  })();

  /** Запрашивает свежий одноразовый токен у уже созданного виджета. */
  function requestToken(resolve) {
    var settled = false;
    var finish = function (token) {
      if (settled) return;
      settled = true;
      clearTimeout(guard);
      tokenResolve = null;
      resolve(token);
    };
    var guard = setTimeout(function () { finish(null); }, 20000);

    tokenResolve = finish;
    try {
      var api = turnstileApi();
      // Токен одноразовый: перед повторной отправкой виджет нужно сбросить.
      // Но только перед повторной — на свежесозданном виджете сбрасывать
      // нечего, а лишний reset() гасил бы ещё не начавшуюся проверку.
      if (widgetUsed) api.reset(widgetId);
      widgetUsed = true;
      api.execute(widgetId);
    } catch (e) {
      finish(null);
    }
  }

  function getToken() {
    return new Promise(function (resolve) {
      var waited = 0;
      (function attempt() {
        initTurnstile();
        if (turnstileApi() && widgetId !== null) { requestToken(resolve); return; }
        if (waited >= 5000) { resolve(null); return; } // api.js так и не приехал
        waited += 200;
        setTimeout(attempt, 200);
      })();
    });
  }

  /* ---------- отправка ---------- */

  function setLoading(on) {
    submitBtn.disabled = on || !currentFile;
    spinner.hidden = !on;
    submitText.textContent = on ? 'Генерируем текстуру…' : 'Получить команду';
  }

  submitBtn.addEventListener('click', function () {
    if (!currentFile) return;
    clearError();
    result.classList.remove('show');
    setLoading(true);

    getToken().then(function (token) {
      if (!token) { setLoading(false); showError('captcha_unavailable'); return null; }

      var form = new FormData();
      form.append('file', currentFile);
      form.append('variant', selectedVariant());

      return fetch(ENDPOINT, {
        method: 'POST',
        body: form,
        headers: { 'X-Turnstile-Token': token }
      }).then(function (res) {
        return res.json().catch(function () { return null; }).then(function (data) {
          return { status: res.status, data: data };
        });
      }).then(function (r) {
        setLoading(false);
        if (!r.data) { showError('internal'); return; }
        if (!r.data.ok) { showError(r.data.error, r.data); return; }

        commandText.textContent = r.data.command; // только textContent
        result.classList.add('show');
        result.scrollIntoView({ block: 'nearest' });
      });
    }).catch(function () {
      setLoading(false);
      showError('network');
    });
  });

  /* ---------- копирование ---------- */

  var copyTimer;
  copyBtn.addEventListener('click', function () {
    var text = commandText.textContent;
    var done = function () {
      copyLabel.textContent = 'Скопировано';
      copyBtn.classList.add('copied');
      clearTimeout(copyTimer);
      copyTimer = setTimeout(function () {
        copyLabel.textContent = 'Скопировать';
        copyBtn.classList.remove('copied');
      }, 1800);
    };

    function fallbackCopy() {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', '');
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      try { document.execCommand('copy'); done(); } catch (e) { /* скопирует вручную */ }
      document.body.removeChild(ta);
    }

    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done, fallbackCopy);
    } else {
      fallbackCopy();
    }
  });

  /* ---------- самодиагностика: открыть /skin?debug=1 ---------- */

  if (location.search.indexOf('debug=1') !== -1) (function () {
    // Нарушения CSP видно только так: обычный посетитель их не замечает,
    // а без них непонятно, что политика режет чужой скрипт или кадр.
    var violations = [];
    document.addEventListener('securitypolicyviolation', function (e) {
      violations.push(e.violatedDirective + ' -> ' + (e.blockedURI || '(inline)'));
    });

    var panel = document.createElement('pre');
    panel.style.cssText = 'position:fixed;left:0;right:0;bottom:0;max-height:45vh;overflow:auto;'
      + 'margin:0;padding:10px;background:#111;color:#0f0;'
      + 'font:12px/1.5 monospace;z-index:99999;white-space:pre-wrap';
    document.body.appendChild(panel);

    setInterval(function () {
      var tags = document.querySelectorAll('script[src*="turnstile"]').length;
      var lines = [
        'ДИАГНОСТИКА /skin?debug=1',
        'тегов api.js на странице: ' + tags + (tags > 1 ? '   <-- ДУБЛИКАТ!' : ''),
        // просто «есть» здесь однажды уже обмануло: window.turnstile был
        // <div id="turnstile">, а не API Cloudflare
        'window.turnstile: ' + (!window.turnstile ? 'НЕТ'
          : turnstileApi() ? 'есть, настоящий API'
          : 'ПОДМЕНЁН: ' + (window.turnstile.tagName
              ? '<' + window.turnstile.tagName.toLowerCase() + ' id="turnstile">'
              : 'объект без render()')),
        'window.skinview3d: ' + (window.skinview3d ? 'есть' : 'нет'),
        'widgetId: ' + JSON.stringify(widgetId),
        'попыток render(): ' + renderTries,
        'причина отказа render(): ' + (lastRenderFailure === null ? '—' : lastRenderFailure),
        'последняя ошибка виджета: ' + (lastTurnstileError === null ? '—' : lastTurnstileError),
        'нарушений CSP: ' + violations.length
      ];
      if (violations.length) {
        lines = lines.concat(violations.slice(-6).map(function (v) { return '  ' + v; }));
      }
      panel.textContent = lines.join('\n'); // только textContent
    }, 500);
  })();
})();
