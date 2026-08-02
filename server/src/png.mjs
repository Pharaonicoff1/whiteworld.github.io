/**
 * Разбор, валидация и санитизация PNG — без единой зависимости.
 *
 * Принципиально: пиксельные данные НЕ декодируются. Мы ходим только по
 * структуре чанков. Это снимает целый класс рисков — zip-бомбы и уязвимости
 * в декодерах изображений, — потому что распаковкой IDAT мы не занимаемся.
 *
 * Формат PNG: 8-байтовая сигнатура, далее чанки
 *   [длина: 4 BE][тип: 4][данные: длина][CRC32: 4 BE]
 * CRC считается по типу + данным.
 */

const MAGIC = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);

/** Чанки, которые переживают санитизацию. Всё остальное выбрасывается. */
const KEEP = new Set(['IHDR', 'PLTE', 'IDAT', 'IEND']);

const ALLOWED_SIZES = [
  [64, 64],
  [64, 32],
];

/** Верхняя граница длины чанка по спецификации PNG. */
const MAX_CHUNK = 0x7fffffff;

/* --- CRC32 (полином PNG/zlib) --- */
const CRC_TABLE = (() => {
  const t = new Int32Array(256);
  for (let n = 0; n < 256; n++) {
    let c = n;
    for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
    t[n] = c;
  }
  return t;
})();

function crc32(buf) {
  let c = -1;
  for (let i = 0; i < buf.length; i++) c = CRC_TABLE[(c ^ buf[i]) & 0xff] ^ (c >>> 8);
  return (c ^ -1) >>> 0;
}

const fail = (error) => ({ ok: false, error });

/**
 * Проверяет PNG и возвращает пересобранный файл только из критических чанков.
 *
 * @param {Buffer} buf исходные байты
 * @returns {{ok:true,width:number,height:number,sanitized:Buffer}|{ok:false,error:string}}
 */
export function validateAndSanitize(buf) {
  if (!Buffer.isBuffer(buf) || buf.length < MAGIC.length + 12) return fail('not_png');

  // 1. сигнатура — не верим ни Content-Type, ни расширению
  if (!buf.subarray(0, 8).equals(MAGIC)) return fail('not_png');

  let offset = 8;
  let ihdr = null;
  const kept = [];
  let sawIdat = false;
  let sawIend = false;

  while (offset < buf.length) {
    // хвост короче заголовка чанка — файл обрезан
    if (offset + 8 > buf.length) return fail('corrupt_png');

    const length = buf.readUInt32BE(offset);
    if (length > MAX_CHUNK) return fail('corrupt_png');

    const dataStart = offset + 8;
    const crcStart = dataStart + length;
    if (crcStart + 4 > buf.length) return fail('corrupt_png');

    const type = buf.toString('latin1', offset + 4, offset + 8);
    if (!/^[a-zA-Z]{4}$/.test(type)) return fail('corrupt_png');

    // CRC считается по типу + данным
    const expected = buf.readUInt32BE(crcStart);
    if (crc32(buf.subarray(offset + 4, crcStart)) !== expected) return fail('corrupt_png');

    const data = buf.subarray(dataStart, crcStart);

    // APNG — анимация нам не нужна и это лишний вектор
    if (type === 'acTL') return fail('apng_not_allowed');

    if (type === 'IHDR') {
      if (ihdr || kept.length) return fail('corrupt_png'); // IHDR обязан быть первым и единственным
      if (length !== 13) return fail('corrupt_png');

      const width = data.readUInt32BE(0);
      const height = data.readUInt32BE(4);
      const bitDepth = data[8];
      const colorType = data[9];
      const compression = data[10];
      const filter = data[11];

      if (!ALLOWED_SIZES.some(([w, h]) => width === w && height === h)) {
        return { ok: false, error: 'bad_dimensions', width, height };
      }
      if (bitDepth !== 8) return fail('bad_png_format');
      if (colorType !== 6 && colorType !== 2) return fail('bad_png_format');
      // единственные легальные значения по спецификации
      if (compression !== 0 || filter !== 0) return fail('corrupt_png');

      ihdr = { width, height };
    } else if (!ihdr) {
      return fail('corrupt_png'); // до IHDR не должно быть ничего
    }

    if (type === 'IDAT') sawIdat = true;

    if (KEEP.has(type)) {
      kept.push(buf.subarray(offset, crcStart + 4));
    }

    offset = crcStart + 4;

    if (type === 'IEND') {
      sawIend = true;
      break; // всё, что после IEND, отбрасываем
    }
  }

  if (!ihdr || !sawIdat || !sawIend) return fail('corrupt_png');

  return {
    ok: true,
    width: ihdr.width,
    height: ihdr.height,
    sanitized: Buffer.concat([MAGIC, ...kept]),
  };
}

/** Быстрая проверка сигнатуры — до любой другой работы. */
export function hasPngMagic(buf) {
  return Buffer.isBuffer(buf) && buf.length >= 8 && buf.subarray(0, 8).equals(MAGIC);
}

export const __testing = { crc32, MAGIC, KEEP };
