import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, existsSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createLimiter } from '../src/limits.mjs';

const tmp = () => join(mkdtempSync(join(tmpdir(), 'wwlimits-')), 'limits.json');

test('шестой запрос с одного IP за 10 минут отклоняется', () => {
  const l = createLimiter({ path: null });
  for (let i = 0; i < 5; i++) {
    assert.equal(l.check('ip1').allowed, true, `запрос ${i + 1} должен пройти`);
    l.record('ip1');
  }
  const v = l.check('ip1');
  assert.equal(v.allowed, false);
  assert.equal(v.reason, 'rate_limited');
  assert.ok(v.retryAfter > 0);
});

test('другой IP не задет', () => {
  const l = createLimiter({ path: null });
  for (let i = 0; i < 5; i++) l.record('ip1');
  assert.equal(l.check('ip2').allowed, true);
});

test('окно скользит: через 10 минут снова можно', () => {
  let now = Date.now();
  const l = createLimiter({ path: null, now: () => now });
  for (let i = 0; i < 5; i++) l.record('ip1');
  assert.equal(l.check('ip1').allowed, false);
  now += 10 * 60_000 + 1000;
  assert.equal(l.check('ip1').allowed, true);
});

test('суточный потолок', () => {
  let now = Date.now();
  const l = createLimiter({ path: null, perIpMax: 100, perDayMax: 20, now: () => now });
  for (let i = 0; i < 20; i++) { l.record('ip1'); now += 60_000; }
  const v = l.check('ip1');
  assert.equal(v.allowed, false);
  assert.equal(v.reason, 'rate_limited');
});

test('глобальный предохранитель отдаёт service_busy', () => {
  const l = createLimiter({ path: null, perIpMax: 1000, perDayMax: 1000, globalMax: 3 });
  for (let i = 0; i < 3; i++) l.record(`ip${i}`);
  const v = l.check('ip-new');
  assert.equal(v.allowed, false);
  assert.equal(v.reason, 'service_busy');
});

test('счётчики переживают рестарт процесса', () => {
  const path = tmp();
  try {
    const first = createLimiter({ path });
    for (let i = 0; i < 5; i++) first.record('ip1');
    assert.ok(existsSync(path), 'файл состояния должен быть создан');

    // новый экземпляр = имитация рестарта сервиса
    const second = createLimiter({ path });
    const v = second.check('ip1');
    assert.equal(v.allowed, false, 'лимит должен сохраниться после рестарта');
    assert.equal(v.reason, 'rate_limited');
  } finally {
    rmSync(path, { force: true });
  }
});

test('повреждённый файл состояния не роняет сервис', () => {
  const path = tmp();
  try {
    writeFileSync(path, '{ это не json');
    const l = createLimiter({ path });
    assert.equal(l.check('ip1').allowed, true);
  } finally {
    rmSync(path, { force: true });
  }
});
