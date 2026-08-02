/**
 * Клиент MineSkin API v2.
 *
 * Схемы сверены с OpenAPI-операциями из исходников docs.mineskin.org
 * (github.com/MineSkin/docs, docs/mineskin-api/*.api.mdx):
 *
 *   POST /v2/queue           multipart, поле файла `file` (required),
 *                            variant: classic|slim|unknown (default unknown),
 *                            visibility: public|unlisted|private
 *                            → 200 Job Completed | 202 Job Processing | 400 | 429 | 500
 *   GET  /v2/queue/{jobId}   → job.status: unknown|waiting|active|failed|completed
 *
 *   готовый скин: skin.texture.url.skin, skin.variant
 *   ошибки: errors[] = [{ code, message }]
 *
 * Заголовок User-Agent помечен в спецификации как required.
 */

const BASE = 'https://api.mineskin.org';
const USER_AGENT = 'WhiteWorld/1.0 (whiteworld.su)';
const POLL_INTERVAL_MS = 1500;

/**
 * Итоговый URL обязан быть ссылкой на текстуру Minecraft и ничем иным.
 * Это защита на случай, если апстрим скомпрометирован или сменит формат:
 * страница не должна отрендерить произвольную ссылку.
 */
export const TEXTURE_URL_RE = /^https:\/\/textures\.minecraft\.net\/texture\/[0-9a-f]{32,64}$/;

export class MineskinError extends Error {
  constructor(code, status = 502) {
    super(code);
    this.code = code;
    this.status = status;
  }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function headers(apiKey) {
  const h = { 'User-Agent': USER_AGENT, accept: 'application/json' };
  if (apiKey) h.authorization = `Bearer ${apiKey}`;
  return h;
}

async function call(url, options, deadline, fetchImpl) {
  const left = deadline - Date.now();
  if (left <= 0) throw new MineskinError('timeout', 504);

  let res;
  try {
    res = await fetchImpl(url, { ...options, signal: AbortSignal.timeout(left) });
  } catch (err) {
    if (err?.name === 'TimeoutError' || err?.name === 'AbortError') {
      throw new MineskinError('timeout', 504);
    }
    throw new MineskinError('mineskin_unavailable', 502);
  }

  if (res.status === 429) throw new MineskinError('mineskin_rate_limited', 429);

  let body = null;
  try { body = await res.json(); } catch { body = null; }
  return { res, body };
}

async function poll(jobId, deadline, apiKey, fetchImpl) {
  for (;;) {
    const left = deadline - Date.now();
    if (left <= 0) throw new MineskinError('timeout', 504);

    await sleep(Math.min(POLL_INTERVAL_MS, left));
    if (Date.now() >= deadline) throw new MineskinError('timeout', 504);

    const { res, body } = await call(
      `${BASE}/v2/queue/${encodeURIComponent(jobId)}`,
      { method: 'GET', headers: headers(apiKey) },
      deadline,
      fetchImpl,
    );

    if (res.status >= 500) continue; // временная беда апстрима — пробуем ещё в пределах бюджета
    if (!res.ok) throw new MineskinError('generation_failed', 502);

    const status = body?.job?.status;
    if (status === 'completed' && body?.skin) return body.skin;
    if (status === 'failed') throw new MineskinError('generation_failed', 502);
    // unknown | waiting | active — ждём дальше
  }
}

/**
 * Ставит скин в очередь и дожидается результата.
 *
 * @param {Buffer} png санитизированный PNG
 * @param {'classic'|'slim'|'auto'} variant
 * @returns {Promise<{url:string,variant:'classic'|'slim'}>}
 */
export async function generate(png, variant, {
  apiKey,
  budgetMs = 25_000,
  fetchImpl = fetch,
} = {}) {
  const deadline = Date.now() + budgetMs;

  const form = new FormData();
  form.append('file', new Blob([png], { type: 'image/png' }), 'skin.png');
  // для «авто» поле не отправляем — сработает значение по умолчанию unknown,
  // и модель определит сам MineSkin
  if (variant === 'classic' || variant === 'slim') form.append('variant', variant);
  // скины игроков не должны попадать в публичную галерею
  form.append('visibility', 'unlisted');

  const { res, body } = await call(
    `${BASE}/v2/queue`,
    { method: 'POST', headers: headers(apiKey), body: form },
    deadline,
    fetchImpl,
  );

  if (res.status >= 500) throw new MineskinError('mineskin_unavailable', 502);
  if (!res.ok && res.status !== 202) throw new MineskinError('generation_failed', 502);

  // 200 — результат пришёл сразу (например, такой скин уже генерировали)
  const skin = body?.skin ?? (await pollFrom(body, deadline, apiKey, fetchImpl));

  const url = skin?.texture?.url?.skin;
  if (typeof url !== 'string' || !TEXTURE_URL_RE.test(url)) {
    // формат не тот, что мы ожидаем — наружу не отдаём ничего
    throw new MineskinError('internal', 502);
  }

  return { url, variant: skin?.variant === 'slim' ? 'slim' : 'classic' };
}

function pollFrom(body, deadline, apiKey, fetchImpl) {
  const jobId = body?.job?.id;
  if (!jobId) throw new MineskinError('mineskin_unavailable', 502);
  return poll(jobId, deadline, apiKey, fetchImpl);
}
