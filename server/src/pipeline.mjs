/**
 * Конвейер обработки загрузки. Шаги идут строго по порядку, и каждый
 * следующий выполняется только если предыдущий прошёл:
 *
 *   1. Origin/Referer
 *   2. антибот-токен
 *   3. лимиты (IP + глобальный)
 *   4. чтение тела с жёстким кап-лимитом
 *   5. валидация PNG
 *   6. санитизация PNG
 *   7. запрос в MineSkin
 *   8. валидация ответа MineSkin
 *   9. отдача результата
 *
 * Порядок не косметический: токен приходит ЗАГОЛОВКОМ, поэтому без него
 * тело запроса даже не начинает разбираться.
 */

import Busboy from 'busboy';
import { validateAndSanitize } from './png.mjs';
import { verifyTurnstile } from './turnstile.mjs';
import { generate, MineskinError } from './mineskin.mjs';
import { sha256 } from './log.mjs';

const MAX_FILE_BYTES = 2 * 1024 * 1024;

const err = (status, error, extra = {}) => ({ status, body: { ok: false, error, ...extra } });

/** Заголовкам от прокси доверяем только если соединение пришло с петли. */
export function clientIp(req) {
  const socketAddr = req.socket?.remoteAddress || '';
  const loopback = socketAddr === '127.0.0.1' || socketAddr === '::1' || socketAddr === '::ffff:127.0.0.1';
  if (!loopback) return socketAddr;

  const real = req.headers['x-real-ip'];
  if (typeof real === 'string' && real.trim()) return real.trim();

  const fwd = req.headers['x-forwarded-for'];
  if (typeof fwd === 'string' && fwd.trim()) return fwd.split(',')[0].trim();

  return socketAddr;
}

/** Шаг 4: читаем тело, обрывая соединение при превышении лимита. */
function readUpload(req) {
  return new Promise((resolve) => {
    let bb;
    try {
      bb = Busboy({
        headers: req.headers,
        limits: { files: 1, fileSize: MAX_FILE_BYTES, fields: 4, parts: 6, fieldSize: 1024 },
      });
    } catch {
      resolve({ ok: false, error: 'bad_request' });
      return;
    }

    const chunks = [];
    let size = 0;
    let variant = 'auto';
    let done = false;

    const finish = (result) => {
      if (done) return;
      done = true;
      resolve(result);
    };

    /** Превышение лимита — рвём соединение, а не копим данные в памяти. */
    const abort = (error) => {
      finish({ ok: false, error });
      req.unpipe?.(bb);
      req.destroy();
    };

    bb.on('file', (name, stream, info) => {
      if (name !== 'file') { stream.resume(); return; }
      // расширению и Content-Type не верим — проверять будем сами байты
      stream.on('data', (c) => { size += c.length; chunks.push(c); });
      stream.on('limit', () => abort('file_too_large'));
      stream.on('error', () => abort('bad_request'));
    });

    bb.on('field', (name, value) => {
      if (name === 'variant') variant = String(value);
      // Полей url/image_url/user не существует: эндпоинт принимает только
      // загрузку файла, чтобы не открывать вектор SSRF.
    });

    bb.on('error', () => abort('bad_request'));
    bb.on('close', () => {
      if (done) return;
      if (!chunks.length) finish({ ok: false, error: 'no_file' });
      else if (size > MAX_FILE_BYTES) finish({ ok: false, error: 'file_too_large' });
      else finish({ ok: true, buffer: Buffer.concat(chunks, size), variant });
    });

    req.pipe(bb);
  });
}

export async function handleUpload(req, ctx) {
  const {
    config, limiter, logger,
    fetchImpl = fetch,
    generateImpl = generate,
    verifyImpl = verifyTurnstile,
  } = ctx;

  const ip = clientIp(req);
  const ipKey = logger.hashIp(ip);
  const log = (result, extra = {}) => logger.write({ ip: ipKey, result, ...extra });

  // --- 1. Origin ---
  const origin = req.headers.origin;
  if (!origin || origin !== config.allowedOrigin) {
    log('bad_origin');
    return err(403, 'bad_origin');
  }
  const referer = req.headers.referer;
  if (referer && !referer.startsWith(`${config.allowedOrigin}/`)) {
    log('bad_origin');
    return err(403, 'bad_origin');
  }

  // --- 2. антибот (токен в заголовке, тело ещё не тронуто) ---
  const token = req.headers['x-turnstile-token'];
  const captcha = await verifyImpl(typeof token === 'string' ? token : '', ip, {
    secret: config.turnstileSecret,
    expectedHostname: config.expectedHostname,
    fetchImpl,
  });
  if (!captcha.ok) {
    log('captcha_failed', { reason: captcha.reason });
    return err(403, 'captcha_failed');
  }

  // --- 3. лимиты ---
  const verdict = limiter.check(ipKey);
  if (!verdict.allowed) {
    log(verdict.reason);
    return err(
      verdict.reason === 'service_busy' ? 503 : 429,
      verdict.reason,
      { retryAfter: verdict.retryAfter },
    );
  }

  // --- 4. чтение тела ---
  const upload = await readUpload(req);
  if (!upload.ok) {
    log(upload.error);
    return err(upload.error === 'file_too_large' ? 413 : 400, upload.error);
  }

  const pngHash = sha256(upload.buffer);

  // --- 5 и 6. валидация и санитизация (пиксели не декодируем) ---
  const checked = validateAndSanitize(upload.buffer);
  upload.buffer.fill(0); // исходник в памяти больше не нужен
  if (!checked.ok) {
    log(checked.error, { png: pngHash });
    const status = checked.error === 'bad_dimensions' ? 422 : 415;
    return err(status, checked.error,
      checked.error === 'bad_dimensions' ? { width: checked.width, height: checked.height } : {});
  }

  // --- 7. MineSkin (расход списываем до вызова: он стоит квоты) ---
  limiter.record(ipKey);

  try {
    const { url, variant } = await generateImpl(checked.sanitized, upload.variant, {
      apiKey: config.mineskinKey,
      fetchImpl,
    });
    checked.sanitized.fill(0);

    // --- 8 и 9. ответ уже проверен регуляркой внутри generate ---
    const texture = url.slice(url.lastIndexOf('/') + 1);
    log('ok', { png: pngHash, texture, variant });

    return {
      status: 200,
      body: { ok: true, url, variant, command: `/skin url "${url}" ${variant}` },
    };
  } catch (e) {
    checked.sanitized.fill(0);
    const code = e instanceof MineskinError ? e.code : 'internal';
    const status = e instanceof MineskinError ? e.status : 500;
    log(code, { png: pngHash });
    return err(status, code); // текст ошибки апстрима наружу не уходит
  }
}
