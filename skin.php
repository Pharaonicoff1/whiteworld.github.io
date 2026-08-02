<?php
/**
 * Заголовки безопасности выставляются здесь через header(), а не в конфиге
 * веб-сервера: на shared-хостинге без SSH нет доступа к правке nginx/Apache,
 * а PHP-заголовки работают одинаково под любым веб-сервером. Именно поэтому
 * страница — .php, а не статический .html, хотя ниже — обычная разметка.
 */
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('X-Frame-Options: DENY');
header('Strict-Transport-Security: max-age=63072000; includeSubDomains');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob: https://textures.minecraft.net; script-src 'self' https://challenges.cloudflare.com; style-src 'self'; font-src 'self'; connect-src 'self' https://challenges.cloudflare.com; frame-src https://challenges.cloudflare.com; object-src 'none'; base-uri 'none'; form-action 'none'");

/**
 * Дописывает к адресу статики метку времени изменения файла.
 *
 * Перед сайтом стоит CDN, а у игроков — кэш браузера: без этого после
 * обновления css/js люди ещё сутками получают старую версию. Метка меняется
 * сама при любой правке файла, вручную ничего бампать не нужно.
 */
function asset(string $path): string
{
    $file = __DIR__ . $path;
    return $path . '?v=' . (is_file($file) ? filemtime($file) : time());
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>WhiteWorld » Загрузка скина</title>
<link rel="icon" href="/icon.png" type="image/png">
<link rel="canonical" href="https://whiteworld.su/skin">
<meta name="description" content="Загрузи PNG-скин и получи готовую команду для смены скина на Minecraft-сервере WhiteWorld. Форматы 64×64 и 64×32, классическая и тонкая модель рук.">
<meta property="og:type" content="website">
<meta property="og:site_name" content="WhiteWorld">
<meta property="og:locale" content="ru_RU">
<meta property="og:title" content="Загрузка скина — WhiteWorld">
<meta property="og:description" content="Загрузи PNG-скин и получи готовую команду для игры на WhiteWorld.">
<meta property="og:url" content="https://whiteworld.su/skin">
<meta property="og:image" content="https://whiteworld.su/og-image.png">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:image" content="https://whiteworld.su/og-image.png">
<link rel="stylesheet" href="<?= asset('/assets/fonts.css') ?>">
<link rel="stylesheet" href="<?= asset('/assets/skin.css') ?>">
</head>
<body>

<nav>
  <a href="/index.html" class="nav-logo">
    <img src="/LogoSite.png" alt="WhiteWorld">
  </a>
  <div class="nav-title">Скины</div>
  <a href="/index.html" class="nav-back"><span class="nav-back-text">На главную</span></a>
</nav>

<div class="page-hero">
  <div class="page-tag">Скины</div>
  <h1 class="page-title">Загрузка скина</h1>
  <p class="page-meta">Загрузи PNG-скин и получи готовую команду для игры на WhiteWorld. Файл нигде не сохраняется — он сразу уходит в генератор текстур.</p>
</div>

<div class="content">

  <section class="block">
    <div class="tool">

      <label class="drop" id="drop">
        <input type="file" id="fileInput" accept="image/png,.png">
        <span class="drop-body">
          <span class="drop-icon">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
          </span>
          <span class="drop-title">Перетащи скин сюда или нажми, чтобы выбрать</span>
          <span class="drop-hint">PNG, 64×64 или 64×32, до 2 МБ</span>
        </span>
      </label>

      <div class="file-row" id="fileRow">
        <img class="file-thumb" id="fileThumb" alt="">
        <div class="file-info">
          <div class="file-name" id="fileName"></div>
          <div class="file-size" id="fileSize"></div>
        </div>
        <button type="button" class="file-reset" id="fileReset">Убрать</button>
      </div>

      <div class="preview-wrap" id="previewWrap">
        <canvas id="skinCanvas" width="250" height="330"></canvas>
        <img class="preview-flat" id="previewFlat" alt="Превью скина" hidden>
        <div class="preview-note" id="previewNote" hidden>Плоское превью</div>
      </div>

      <div>
        <div class="section-heading">Модель рук</div>
        <div class="variants" role="radiogroup" aria-label="Модель рук">
          <label class="variant checked">
            <input type="radio" name="variant" value="auto" checked>
            <span class="variant-dot" aria-hidden="true"></span>
            <span>
              <span class="variant-label">Автоопределение</span>
              <span class="variant-sub">Определим сами</span>
            </span>
          </label>
          <label class="variant">
            <input type="radio" name="variant" value="classic">
            <span class="variant-dot" aria-hidden="true"></span>
            <span>
              <span class="variant-label">Классическая</span>
              <span class="variant-sub">Steve, 4 пикселя</span>
            </span>
          </label>
          <label class="variant">
            <input type="radio" name="variant" value="slim">
            <span class="variant-dot" aria-hidden="true"></span>
            <span>
              <span class="variant-label">Тонкая</span>
              <span class="variant-sub">Alex, 3 пикселя</span>
            </span>
          </label>
        </div>
      </div>

      <div class="alert" id="alert" role="alert" aria-live="assertive">
        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="13"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <span id="alertText"></span>
      </div>

      <!-- Невидимый виджет Turnstile. Замени data-sitekey на свой ключ.

           id НЕ должен называться "turnstile": браузер заводит для каждого
           id одноимённое свойство window, поэтому window.turnstile указывал
           бы на этот <div>. api.js от Cloudflare считает непустой
           window.turnstile признаком повторного подключения, пишет в консоль
           "Turnstile already has been loaded" и не устанавливает свой API —
           виджет не создаётся вообще. -->
      <div class="turnstile-holder">
        <div id="turnstile-widget" data-sitekey="TURNSTILE_SITE_KEY"></div>
      </div>

      <button type="button" class="submit" id="submitBtn" disabled>
        <span class="spinner" id="spinner" hidden></span>
        <span id="submitText">Получить команду</span>
      </button>
    </div>
  </section>

  <section class="block result" id="result" aria-live="polite">
    <div class="result-title">Команда готова</div>
    <div class="command-box">
      <div class="command-text" id="commandText"></div>
      <button type="button" class="copy-btn" id="copyBtn">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
        <span id="copyLabel">Скопировать</span>
      </button>
    </div>
    <p class="result-hint">Вставь в чат на <code>play.whiteworld.su</code>. Кавычки вокруг ссылки убирать нельзя — без них SkinsRestorer не примет команду.</p>
  </section>

  <section class="block">
    <div class="section-heading">Если что-то не так</div>
    <p class="section-text">Скин должен быть <strong>PNG 64×64</strong> (современный формат) или <strong>64×32</strong> (старый). Другие размеры Minecraft не примет.</p>
    <p class="section-text">Не знаешь свою модель рук — оставь автоопределение, генератор разберётся сам.</p>
    <p class="section-text">Команда не срабатывает или скин не меняется — напиши нам в <a class="link" href="https://discord.gg/A2W7QHUzTp" target="_blank" rel="noopener noreferrer">Discord</a> или <a class="link" href="https://t.me/+wFmcQFtHKnw1YjIy" target="_blank" rel="noopener noreferrer">Telegram</a>.</p>
  </section>

</div>

<footer class="page-footer">
  <span class="footer-brand">WhiteWorld · Скины</span>
  <span class="footer-note">Генерация через MineSkin</span>
</footer>

<!-- skin.js идёт ПЕРВЫМ: defer-скрипты выполняются по порядку, и иначе
     логика страницы ждала бы загрузки 466-килобайтного бандла превью. -->
<script src="<?= asset('/assets/skin.js') ?>" defer></script>
<script src="<?= asset('/assets/vendor/skinview3d.bundle.js') ?>" defer></script>
<!-- Без onload=: имя глобальной функции Cloudflare ищет сразу после выполнения
     api.js, а он async и легко обгоняет defer-скрипты страницы. skin.js
     дожидается api.js сам, опросом. -->
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit" async defer></script>
</body>
</html>
