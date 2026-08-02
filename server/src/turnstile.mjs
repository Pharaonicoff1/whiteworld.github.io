/**
 * Проверка антибот-токена Cloudflare Turnstile.
 *
 * Схема подтверждена по исходникам документации Cloudflare
 * (cloudflare-docs, turnstile/get-started/server-side-validation):
 *   POST https://challenges.cloudflare.com/turnstile/v0/siteverify
 *   принимает application/json или x-www-form-urlencoded, отвечает JSON
 *   обязательные поля: secret, response; опционально remoteip
 *   ответ: { success: boolean, "error-codes": string[], hostname, ... }
 *   токен живёт 300 с, одноразовый (повтор → timeout-or-duplicate),
 *   максимальная длина — 2048 символов.
 */

const SITEVERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
const MAX_TOKEN_LEN = 2048;

export async function verifyTurnstile(token, ip, {
  secret,
  expectedHostname,
  timeoutMs = 8000,
  fetchImpl = fetch,
} = {}) {
  // Секрет не настроен — закрываемся, а не пропускаем. Открытый эндпоинт
  // без антибота хуже, чем временно неработающий.
  if (!secret) return { ok: false, reason: 'not_configured' };

  if (typeof token !== 'string' || token.length === 0 || token.length > MAX_TOKEN_LEN) {
    return { ok: false, reason: 'bad_token' };
  }

  let res;
  try {
    res = await fetchImpl(SITEVERIFY, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ secret, response: token, ...(ip ? { remoteip: ip } : {}) }),
      signal: AbortSignal.timeout(timeoutMs),
    });
  } catch {
    return { ok: false, reason: 'verify_unavailable' };
  }

  if (!res.ok) return { ok: false, reason: 'verify_unavailable' };

  let body;
  try {
    body = await res.json();
  } catch {
    return { ok: false, reason: 'verify_unavailable' };
  }

  if (body?.success !== true) {
    const codes = Array.isArray(body?.['error-codes']) ? body['error-codes'] : [];
    return { ok: false, reason: 'rejected', codes };
  }

  // токен выдан для нашего домена, а не подобран с чужого сайта
  if (expectedHostname && body.hostname && body.hostname !== expectedHostname) {
    return { ok: false, reason: 'bad_hostname' };
  }

  return { ok: true };
}
