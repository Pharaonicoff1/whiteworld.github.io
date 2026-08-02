import { test } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import { handleUpload } from '../src/pipeline.mjs';
import { createLimiter } from '../src/limits.mjs';
import { makePng, makePngWithText, makeJpeg } from './helpers.mjs';

const ORIGIN = 'https://whiteworld.su';

/** Поднимает сервис с подменёнными антиботом и MineSkin. */
function harness({ captchaOk = true, generateImpl, limiter } = {}) {
  const calls = { verify: 0, generate: 0, lastPng: null, lastVariant: null };

  const ctx = {
    config: {
      allowedOrigin: ORIGIN,
      expectedHostname: 'whiteworld.su',
      turnstileSecret: 'secret',
      mineskinKey: 'msk_test',
    },
    limiter: limiter || createLimiter({ path: null }),
    logger: { hashIp: (ip) => `h(${ip})`, write: () => {} },
    verifyImpl: async () => {
      calls.verify++;
      return captchaOk ? { ok: true } : { ok: false, reason: 'rejected' };
    },
    generateImpl: generateImpl || (async (png, variant) => {
      calls.generate++;
      calls.lastPng = Buffer.from(png);
      calls.lastVariant = variant;
      return { url: 'https://textures.minecraft.net/texture/' + 'a'.repeat(48), variant: 'classic' };
    }),
  };

  const server = http.createServer(async (req, res) => {
    try {
      const r = await handleUpload(req, ctx);
      res.writeHead(r.status, { 'content-type': 'application/json' });
      res.end(JSON.stringify(r.body));
    } catch {
      res.writeHead(500); res.end('{}');
    }
  });

  return { server, calls };
}

async function withServer(opts, fn) {
  const { server, calls } = harness(opts);
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const url = `http://127.0.0.1:${server.address().port}/api/skin-upload`;
  try { return await fn(url, calls); }
  finally { await new Promise((r) => server.close(r)); }
}

function upload(url, file, { origin = ORIGIN, token = 'tok', variant = 'auto', name = 'skin.png' } = {}) {
  const form = new FormData();
  if (file) form.append('file', new Blob([file], { type: 'image/png' }), name);
  form.append('variant', variant);
  const headers = {};
  if (origin) headers.origin = origin;
  if (token) headers['x-turnstile-token'] = token;
  return fetch(url, { method: 'POST', body: form, headers });
}

test('шаг 1: без Origin — 403, антибот даже не дёргается', async () => {
  await withServer({}, async (url, calls) => {
    const res = await upload(url, makePng(), { origin: null });
    assert.equal(res.status, 403);
    assert.equal((await res.json()).error, 'bad_origin');
    assert.equal(calls.verify, 0, 'проверка токена не должна была запускаться');
    assert.equal(calls.generate, 0);
  });
});

test('шаг 1: чужой Origin — 403', async () => {
  await withServer({}, async (url, calls) => {
    const res = await upload(url, makePng(), { origin: 'https://evil.example' });
    assert.equal(res.status, 403);
    assert.equal(calls.verify, 0);
  });
});

test('шаг 2: невалидный токен — 403, до MineSkin не доходит', async () => {
  await withServer({ captchaOk: false }, async (url, calls) => {
    const res = await upload(url, makePng());
    assert.equal(res.status, 403);
    assert.equal((await res.json()).error, 'captcha_failed');
    assert.equal(calls.verify, 1);
    assert.equal(calls.generate, 0);
  });
});

test('шаг 3: превышение лимита — 429, MineSkin не вызывается', async () => {
  const limiter = createLimiter({ path: null, perIpMax: 2 });
  await withServer({ limiter }, async (url, calls) => {
    for (let i = 0; i < 2; i++) assert.equal((await upload(url, makePng())).status, 200);
    const res = await upload(url, makePng());
    assert.equal(res.status, 429);
    assert.equal((await res.json()).error, 'rate_limited');
    assert.equal(calls.generate, 2, 'третий запрос не должен был дойти до MineSkin');
  });
});

test('шаг 5: JPG с расширением .png — 415, MineSkin не вызывается', async () => {
  await withServer({}, async (url, calls) => {
    const res = await upload(url, makeJpeg());
    assert.equal(res.status, 415);
    assert.equal((await res.json()).error, 'not_png');
    assert.equal(calls.generate, 0);
  });
});

test('шаг 5: 128x128 — 422 с размерами, MineSkin не вызывается', async () => {
  await withServer({}, async (url, calls) => {
    const res = await upload(url, makePng(128, 128));
    const body = await res.json();
    assert.equal(res.status, 422);
    assert.equal(body.error, 'bad_dimensions');
    assert.equal(body.width, 128);
    assert.equal(calls.generate, 0);
  });
});

test('шаг 6: в MineSkin уходит санитизированный файл без tEXt', async () => {
  await withServer({}, async (url, calls) => {
    const res = await upload(url, makePngWithText());
    assert.equal(res.status, 200);
    assert.ok(calls.lastPng, 'файл должен был уйти в MineSkin');
    assert.ok(!calls.lastPng.includes(Buffer.from('tEXt')), 'tEXt не должен уехать в апстрим');
    assert.ok(!calls.lastPng.includes(Buffer.from('secret-payload-should-not-survive')));
  });
});

test('успех: команда собрана с кавычками вокруг ссылки', async () => {
  await withServer({}, async (url) => {
    const res = await upload(url, makePng());
    const body = await res.json();
    assert.equal(res.status, 200);
    assert.equal(body.ok, true);
    assert.match(body.url, /^https:\/\/textures\.minecraft\.net\/texture\/[0-9a-f]+$/);
    assert.equal(body.command, `/skin url "${body.url}" classic`);
  });
});

test('variant передаётся в MineSkin как есть', async () => {
  await withServer({}, async (url, calls) => {
    await upload(url, makePng(), { variant: 'slim' });
    assert.equal(calls.lastVariant, 'slim');
  });
});

test('нет файла — 400', async () => {
  await withServer({}, async (url) => {
    const res = await upload(url, null);
    assert.equal(res.status, 400);
    assert.equal((await res.json()).error, 'no_file');
  });
});

test('ошибка MineSkin не протекает наружу', async () => {
  const generateImpl = async () => {
    const e = new Error('upstream said: secret internal detail msk_LEAK');
    e.code = 'mineskin_unavailable'; e.status = 502;
    throw e;
  };
  await withServer({ generateImpl }, async (url) => {
    const res = await upload(url, makePng());
    const text = await res.text();
    assert.equal(res.status, 500); // не MineskinError → internal
    assert.ok(!text.includes('msk_'), 'ключ или текст апстрима не должны попасть в ответ');
    assert.ok(!text.includes('secret internal detail'));
  });
});
