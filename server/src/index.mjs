/**
 * HTTP-сервис генерации скинов WhiteWorld.
 *
 * Слушает ТОЛЬКО 127.0.0.1 — наружу его публикует nginx, порт в фаервол
 * открывать не нужно. Один рабочий маршрут: POST /api/skin-upload.
 */

import http from 'node:http';
import { createLimiter } from './limits.mjs';
import { createLogger } from './log.mjs';
import { handleUpload } from './pipeline.mjs';

const num = (v, def) => {
  const n = Number(v);
  return Number.isFinite(n) && n > 0 ? n : def;
};

const config = {
  port: num(process.env.PORT, 8787),
  host: '127.0.0.1',
  allowedOrigin: process.env.ALLOWED_ORIGIN || 'https://whiteworld.su',
  expectedHostname: process.env.EXPECTED_HOSTNAME || 'whiteworld.su',
  mineskinKey: process.env.MINESKIN_API_KEY || '',
  turnstileSecret: process.env.TURNSTILE_SECRET_KEY || '',
  statePath: process.env.STATE_PATH || '/var/lib/whiteworld-skin/limits.json',
  logPath: process.env.LOG_PATH || '/var/log/whiteworld-skin/skin.log',
  logSalt: process.env.LOG_SALT || '',
};

if (!config.turnstileSecret) {
  console.error('[skin] TURNSTILE_SECRET_KEY не задан — все запросы будут отклоняться');
}
if (!config.logSalt) {
  console.error('[skin] LOG_SALT не задан — хеши IP будут предсказуемыми');
}
if (!config.mineskinKey) {
  console.error('[skin] MINESKIN_API_KEY не задан — работаем на анонимных лимитах MineSkin');
}

const limiter = createLimiter({
  path: config.statePath,
  perIpMax: num(process.env.RATE_PER_IP, 5),
  perDayMax: num(process.env.RATE_PER_IP_DAY, 20),
  globalMax: num(process.env.RATE_GLOBAL_HOUR, 60),
});

const logger = createLogger({ path: config.logPath, salt: config.logSalt });

function send(res, status, body, extraHeaders = {}) {
  const payload = JSON.stringify(body);
  res.writeHead(status, {
    'content-type': 'application/json; charset=utf-8',
    'cache-control': 'no-store',
    'x-content-type-options': 'nosniff',
    ...extraHeaders,
  });
  res.end(payload);
}

/** CORS: строго один источник, никаких звёздочек. */
function corsHeaders(origin) {
  if (origin !== config.allowedOrigin) return {};
  return {
    'access-control-allow-origin': config.allowedOrigin,
    'access-control-allow-methods': 'POST, OPTIONS',
    'access-control-allow-headers': 'content-type, x-turnstile-token',
    'access-control-max-age': '600',
    vary: 'Origin',
  };
}

const server = http.createServer(async (req, res) => {
  const origin = req.headers.origin;
  const cors = corsHeaders(origin);

  // preflight обрабатываем явно
  if (req.method === 'OPTIONS') {
    if (!Object.keys(cors).length) { res.writeHead(403); res.end(); return; }
    res.writeHead(204, cors);
    res.end();
    return;
  }

  const path = (req.url || '').split('?')[0];

  if (path !== '/api/skin-upload') { send(res, 404, { ok: false, error: 'not_found' }); return; }
  if (req.method !== 'POST') {
    send(res, 405, { ok: false, error: 'method_not_allowed' }, { allow: 'POST, OPTIONS' });
    return;
  }

  try {
    const result = await handleUpload(req, { config, limiter, logger });
    const headers = { ...cors };
    if (result.body?.retryAfter) headers['retry-after'] = String(result.body.retryAfter);
    send(res, result.status, result.body, headers);
  } catch {
    // наружу — только код, никаких стектрейсов
    send(res, 500, { ok: false, error: 'internal' }, cors);
  }
});

server.headersTimeout = 15_000;
server.requestTimeout = 40_000;

server.listen(config.port, config.host, () => {
  console.log(`[skin] слушает http://${config.host}:${config.port}`);
});

for (const sig of ['SIGTERM', 'SIGINT']) {
  process.on(sig, () => server.close(() => process.exit(0)));
}
