import { test } from 'node:test';
import assert from 'node:assert/strict';
import { generate, TEXTURE_URL_RE } from '../src/mineskin.mjs';

const GOOD_URL = 'https://textures.minecraft.net/texture/' + 'b'.repeat(48);
const png = Buffer.from([0x89, 0x50, 0x4e, 0x47]);

const done = (variant = 'classic', url = GOOD_URL) => ({
  job: { id: 'j1', status: 'completed' },
  skin: { variant, texture: { url: { skin: url }, data: { value: 'v', signature: 's' } } },
});

/** Подмена сети: plan — список ответов по порядку вызовов. */
function stub(plan) {
  const calls = [];
  let i = 0;
  const fetchImpl = async (url, opts = {}) => {
    calls.push({ url: String(url), method: opts.method || 'GET', headers: opts.headers, body: opts.body });
    const step = plan[Math.min(i++, plan.length - 1)];
    if (step.throw) throw step.throw;
    return new Response(step.body === undefined ? null : JSON.stringify(step.body), {
      status: step.status,
      headers: { 'content-type': 'application/json' },
    });
  };
  return { fetchImpl, calls };
}

test('200 сразу — результат без опроса', async () => {
  const { fetchImpl, calls } = stub([{ status: 200, body: done() }]);
  const r = await generate(png, 'auto', { fetchImpl, apiKey: 'msk_x' });
  assert.equal(r.url, GOOD_URL);
  assert.equal(r.variant, 'classic');
  assert.equal(calls.length, 1);
  assert.ok(calls[0].url.endsWith('/v2/queue'));
  assert.equal(calls[0].method, 'POST');
});

test('обязательные заголовки и поля формы', async () => {
  const { fetchImpl, calls } = stub([{ status: 200, body: done() }]);
  await generate(png, 'slim', { fetchImpl, apiKey: 'msk_secret' });
  assert.equal(calls[0].headers['User-Agent'], 'WhiteWorld/1.0 (whiteworld.su)');
  assert.equal(calls[0].headers.authorization, 'Bearer msk_secret');
  assert.equal(calls[0].body.get('variant'), 'slim');
  assert.equal(calls[0].body.get('visibility'), 'unlisted', 'скины не должны светиться в галерее');
  assert.ok(calls[0].body.get('file') instanceof Blob);
});

test('variant auto — поле не отправляется (сработает автодетект)', async () => {
  const { fetchImpl, calls } = stub([{ status: 200, body: done() }]);
  await generate(png, 'auto', { fetchImpl });
  assert.equal(calls[0].body.get('variant'), null);
});

test('без ключа заголовок Authorization отсутствует', async () => {
  const { fetchImpl, calls } = stub([{ status: 200, body: done() }]);
  await generate(png, 'auto', { fetchImpl });
  assert.equal(calls[0].headers.authorization, undefined);
});

test('202 — опрос до completed', async () => {
  const { fetchImpl, calls } = stub([
    { status: 202, body: { job: { id: 'job-9', status: 'waiting' } } },
    { status: 200, body: { job: { id: 'job-9', status: 'active' } } },
    { status: 200, body: done('slim') },
  ]);
  const r = await generate(png, 'auto', { fetchImpl });
  assert.equal(r.variant, 'slim');
  assert.ok(calls[1].url.endsWith('/v2/queue/job-9'));
  assert.equal(calls[1].method, 'GET');
});

test('job failed — generation_failed', async () => {
  const { fetchImpl } = stub([
    { status: 202, body: { job: { id: 'j', status: 'waiting' } } },
    { status: 200, body: { job: { id: 'j', status: 'failed' }, errors: [{ code: 'bad', message: 'nope' }] } },
  ]);
  await assert.rejects(() => generate(png, 'auto', { fetchImpl }), (e) => e.code === 'generation_failed');
});

test('429 — отдельный код mineskin_rate_limited', async () => {
  const { fetchImpl } = stub([{ status: 429, body: { errors: [{ code: 'rate_limit' }] } }]);
  await assert.rejects(() => generate(png, 'auto', { fetchImpl }),
    (e) => e.code === 'mineskin_rate_limited' && e.status === 429);
});

test('5xx — mineskin_unavailable', async () => {
  const { fetchImpl } = stub([{ status: 503, body: {} }]);
  await assert.rejects(() => generate(png, 'auto', { fetchImpl }), (e) => e.code === 'mineskin_unavailable');
});

test('сеть недоступна — mineskin_unavailable', async () => {
  const { fetchImpl } = stub([{ throw: new TypeError('fetch failed') }]);
  await assert.rejects(() => generate(png, 'auto', { fetchImpl }), (e) => e.code === 'mineskin_unavailable');
});

test('чужой домен в ответе наружу не уходит', async () => {
  for (const evil of [
    'https://evil.example/texture/aaaa',
    'http://textures.minecraft.net/texture/' + 'a'.repeat(48),
    'https://textures.minecraft.net.evil.com/texture/' + 'a'.repeat(48),
    'https://textures.minecraft.net/texture/../../etc/passwd',
  ]) {
    const { fetchImpl } = stub([{ status: 200, body: done('classic', evil) }]);
    await assert.rejects(() => generate(png, 'auto', { fetchImpl }),
      (e) => e.code === 'internal', `должен быть отклонён: ${evil}`);
  }
});

test('регулярка URL текстуры', () => {
  assert.ok(TEXTURE_URL_RE.test('https://textures.minecraft.net/texture/' + 'a'.repeat(32)));
  assert.ok(TEXTURE_URL_RE.test('https://textures.minecraft.net/texture/' + 'f'.repeat(64)));
  assert.ok(!TEXTURE_URL_RE.test('https://textures.minecraft.net/texture/' + 'a'.repeat(31)));
  assert.ok(!TEXTURE_URL_RE.test('https://textures.minecraft.net/texture/ZZZZ' + 'a'.repeat(32)));
});
