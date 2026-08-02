import { test } from 'node:test';
import assert from 'node:assert/strict';
import { validateAndSanitize } from '../src/png.mjs';
import {
  MAGIC, chunk, ihdr, idat, iend, makePng, makePngWithText, makeJpeg,
} from './helpers.mjs';

test('валидный скин 64x64 проходит', () => {
  const r = validateAndSanitize(makePng(64, 64));
  assert.equal(r.ok, true);
  assert.equal(r.width, 64);
  assert.equal(r.height, 64);
});

test('валидный скин 64x32 проходит', () => {
  const r = validateAndSanitize(makePng(64, 32));
  assert.equal(r.ok, true);
  assert.equal(r.height, 32);
});

test('color type 2 (RGB) допускается', () => {
  const r = validateAndSanitize(makePng(64, 64, { colorType: 2 }));
  assert.equal(r.ok, true);
});

test('JPEG с расширением .png отбивается по сигнатуре', () => {
  const r = validateAndSanitize(makeJpeg());
  assert.equal(r.ok, false);
  assert.equal(r.error, 'not_png');
});

test('128x128 — отказ по разрешению, с указанием реального размера', () => {
  const r = validateAndSanitize(makePng(128, 128));
  assert.equal(r.ok, false);
  assert.equal(r.error, 'bad_dimensions');
  assert.equal(r.width, 128);
  assert.equal(r.height, 128);
});

test('bit depth 16 — отказ', () => {
  const png = Buffer.concat([MAGIC, ihdr(64, 64, { bitDepth: 16 }), idat(64, 64), iend()]);
  assert.equal(validateAndSanitize(png).error, 'bad_png_format');
});

test('grayscale (color type 0) — отказ', () => {
  const png = Buffer.concat([MAGIC, ihdr(64, 64, { colorType: 0 }), idat(64, 64), iend()]);
  assert.equal(validateAndSanitize(png).error, 'bad_png_format');
});

test('APNG (чанк acTL) — отказ', () => {
  const actl = chunk('acTL', Buffer.alloc(8));
  const png = Buffer.concat([MAGIC, ihdr(64, 64), actl, idat(64, 64), iend()]);
  assert.equal(validateAndSanitize(png).error, 'apng_not_allowed');
});

test('битый CRC — отказ', () => {
  const bad = chunk('IDAT', Buffer.from([1, 2, 3]), { breakCrc: true });
  const png = Buffer.concat([MAGIC, ihdr(64, 64), bad, iend()]);
  assert.equal(validateAndSanitize(png).error, 'corrupt_png');
});

test('обрезанный файл — отказ', () => {
  const png = makePng(64, 64).subarray(0, 40);
  assert.equal(validateAndSanitize(png).ok, false);
});

test('без IDAT — отказ', () => {
  const png = Buffer.concat([MAGIC, ihdr(64, 64), iend()]);
  assert.equal(validateAndSanitize(png).error, 'corrupt_png');
});

test('данные после IEND отбрасываются', () => {
  const png = Buffer.concat([makePng(64, 64), Buffer.from('ЗЛОВРЕДНЫЙ ХВОСТ ПОСЛЕ IEND')]);
  const r = validateAndSanitize(png);
  assert.equal(r.ok, true);
  assert.ok(!r.sanitized.includes(Buffer.from('ХВОСТ')), 'хвост не должен попасть в результат');
});

test('санитизация выбрасывает tEXt и eXIf — побайтовая проверка', () => {
  const src = makePngWithText();
  assert.ok(src.includes(Buffer.from('tEXt')), 'исходник должен содержать tEXt');
  assert.ok(src.includes(Buffer.from('secret-payload-should-not-survive')));

  const r = validateAndSanitize(src);
  assert.equal(r.ok, true);

  assert.ok(!r.sanitized.includes(Buffer.from('tEXt')), 'tEXt обязан исчезнуть');
  assert.ok(!r.sanitized.includes(Buffer.from('eXIf')), 'eXIf обязан исчезнуть');
  assert.ok(!r.sanitized.includes(Buffer.from('secret-payload-should-not-survive')),
    'полезная нагрузка не должна пережить санитизацию');
});

test('результат санитизации сам проходит валидацию повторно', () => {
  const r1 = validateAndSanitize(makePngWithText());
  const r2 = validateAndSanitize(r1.sanitized);
  assert.equal(r2.ok, true);
  assert.equal(r2.width, 64);
});

test('в результате остаются только критические чанки', () => {
  const r = validateAndSanitize(makePngWithText());
  const types = [];
  let o = 8;
  while (o < r.sanitized.length) {
    const len = r.sanitized.readUInt32BE(o);
    types.push(r.sanitized.toString('latin1', o + 4, o + 8));
    o += 12 + len;
  }
  assert.deepEqual(types, ['IHDR', 'IDAT', 'IEND']);
});

test('пустой и мусорный ввод не роняет парсер', () => {
  for (const input of [Buffer.alloc(0), Buffer.alloc(8), Buffer.from('nonsense'), MAGIC]) {
    const r = validateAndSanitize(input);
    assert.equal(r.ok, false);
  }
});
