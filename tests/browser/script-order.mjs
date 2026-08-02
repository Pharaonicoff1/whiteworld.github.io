/**
 * Тест гонки загрузки скриптов на странице /skin.
 *
 * Настоящий api.js от Cloudflare помечен async и выполняется сразу после
 * скачивания, а skin.js — defer и стоит после 466-килобайтного бандла
 * skinview3d. На быстром CDN Cloudflare выигрывает гонку: он зовёт
 * onTurnstileLoad раньше, чем skin.js успел её объявить.
 *
 * Проверяем ОБА порядка загрузки — страница обязана работать в любом.
 */
import { createRequire } from 'node:module';
import { execSync } from 'node:child_process';
import fs from 'node:fs';
const require = createRequire(import.meta.url);
const { chromium } = require(execSync('npm root -g').toString().trim() + '/playwright');

// Требует поднятой копии сайта: php -S 127.0.0.1:8098 (см. README).
// Путь к валидному тестовому PNG задаётся через SKIN_FIXTURE.
const BASE = process.env.SKIN_BASE || 'http://127.0.0.1:8098/skin';
const FIXTURE = process.env.SKIN_FIXTURE || '/tmp/skin-fixtures/valid64.png';
const MOCK = fs.readFileSync(new URL('./mock-turnstile.js', import.meta.url), 'utf8');

let pass = 0, fail = 0;
const ok = (n, c, x = '') => { if (c) { pass++; console.log(`  ok - ${n}`); } else { fail++; console.log(`  FAIL - ${n}  ${x}`); } };

/**
 * @param slowBundleMs задержка отдачи skinview3d.bundle.js. Чем больше,
 *   тем позже выполнится skin.js — так воспроизводится боевая гонка.
 */
async function run(browser, label, slowBundleMs) {
  const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));

  // подменяем настоящий CDN Cloudflare достоверной имитацией
  await page.route('**/turnstile/v0/api.js*', (route) =>
    route.fulfill({ status: 200, contentType: 'text/javascript', body: MOCK }));

  // притормаживаем тяжёлый бандл, чтобы skin.js выполнился позже Turnstile
  await page.route('**/skinview3d.bundle.js*', async (route) => {
    await new Promise((r) => setTimeout(r, slowBundleMs));
    route.continue();
  });

  const requests = [];
  page.on('request', (r) => { if (r.url().includes('skin-upload.php')) requests.push(r); });

  await page.goto(BASE, { waitUntil: 'load' });
  await page.waitForTimeout(slowBundleMs + 800);

  const state = await page.evaluate(() => ({
    scriptRan: !!window.__turnstileScriptRan,
    onloadRequested: !!window.__turnstileOnloadRequested,
    onloadMissed: !!window.__turnstileOnloadMissed,
    nameTaken: !!window.__turnstileNameTaken,
    shadowId: (function () {
      var el = document.getElementById('turnstile');
      return el ? el.tagName.toLowerCase() : null;
    })(),
    opts: window.__tsRenderOpts || null,
  }));
  console.log(`      [${label}] api.js выполнился: ${state.scriptRan}, onload запрошен: ${state.onloadRequested}`);

  ok(`[${label}] в разметке нет id="turnstile"`, state.shadowId === null,
    `<${state.shadowId} id="turnstile"> занимает window.turnstile и api.js не устанавливает свой API`);
  ok(`[${label}] имя window.turnstile свободно для api.js`, !state.nameTaken,
    'api.js увидел занятый window.turnstile и ушёл, не установив API');
  ok(`[${label}] api.js подключён без onload=`, !state.onloadRequested,
    'onload= в URL снова появился — вернулась гонка, из-за которой виджет молча не создавался');
  ok(`[${label}] render() всё-таки вызван`, !!state.opts);
  if (state.opts) {
    // сверено с таблицей конфигурации Turnstile: size принимает только
    // normal/flexible/compact, невидимость задаётся типом виджета в панели
    ok(`[${label}] size не выдуман`, !('size' in state.opts)
      || ['normal', 'flexible', 'compact'].indexOf(state.opts.size) !== -1, String(state.opts.size));
    ok(`[${label}] execution из документации`, state.opts.execution === 'execute', String(state.opts.execution));
    ok(`[${label}] appearance из документации`,
      ['always', 'execute', 'interaction-only'].indexOf(state.opts.appearance) !== -1, String(state.opts.appearance));
  }

  await page.setInputFiles('#fileInput', FIXTURE);
  await page.waitForTimeout(400);
  await page.click('#submitBtn');
  await page.waitForTimeout(2500);

  const alertText = await page.textContent('#alertText');
  const alertShown = await page.isVisible('#alert');
  const gotResult = await page.isVisible('#result');

  ok(`[${label}] запрос на сервер отправлен`, requests.length > 0,
    `запросов: ${requests.length}, ошибка на экране: "${alertShown ? alertText : '—'}"`);
  ok(`[${label}] команда показана`, gotResult, alertShown ? `вместо неё ошибка: "${alertText}"` : '');
  ok(`[${label}] без ошибок JS`, errors.length === 0, errors.join('; '));

  await page.close();
}

(async () => {
  // счётчики лимитов не должны тянуться из прошлых прогонов
  const state = process.env.SKIN_STATE;
  if (state) fs.rmSync(state, { force: true });

  const browser = await chromium.launch();

  console.log('\n=== Порядок А: skin.js успевает первым (бандл быстрый) ===');
  await run(browser, 'skin.js первым', 0);

  console.log('\n=== Порядок Б: Turnstile первым — боевой сценарий ===');
  await run(browser, 'Turnstile первым', 1200);

  console.log(`\n---\nПройдено: ${pass}   Провалено: ${fail}\n`);
  await browser.close();
  process.exit(fail ? 1 : 0);
})();
