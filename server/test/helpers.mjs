/** Конструктор PNG-файлов для тестов: позволяет собрать файл из любых чанков. */

import zlib from 'node:zlib';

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

export const MAGIC = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);

export function chunk(type, data, { breakCrc = false } = {}) {
  const len = Buffer.alloc(4);
  len.writeUInt32BE(data.length);
  const td = Buffer.concat([Buffer.from(type, 'latin1'), data]);
  const crc = Buffer.alloc(4);
  crc.writeUInt32BE(breakCrc ? (crc32(td) ^ 0xffffffff) >>> 0 : crc32(td));
  return Buffer.concat([len, td, crc]);
}

export function ihdr(width, height, { bitDepth = 8, colorType = 6, compression = 0, filter = 0, interlace = 0 } = {}) {
  const d = Buffer.alloc(13);
  d.writeUInt32BE(width, 0);
  d.writeUInt32BE(height, 4);
  d[8] = bitDepth; d[9] = colorType; d[10] = compression; d[11] = filter; d[12] = interlace;
  return chunk('IHDR', d);
}

export function idat(width, height, channels = 4) {
  const raw = Buffer.alloc(height * (1 + width * channels), 0x7a);
  for (let y = 0; y < height; y++) raw[y * (1 + width * channels)] = 0; // фильтр none
  return chunk('IDAT', zlib.deflateSync(raw));
}

export const iend = () => chunk('IEND', Buffer.alloc(0));

/** Обычный валидный скин. */
export function makePng(width = 64, height = 64, opts = {}) {
  return Buffer.concat([MAGIC, ihdr(width, height, opts), idat(width, height, opts.colorType === 2 ? 3 : 4), iend()]);
}

/** Скин с текстовым чанком — его санитизация обязана выбросить. */
export function makePngWithText(width = 64, height = 64) {
  const text = chunk('tEXt', Buffer.from('Comment\0secret-payload-should-not-survive', 'latin1'));
  const exif = chunk('eXIf', Buffer.from('II*\0deadbeef', 'latin1'));
  return Buffer.concat([MAGIC, ihdr(width, height), text, exif, idat(width, height), iend()]);
}

/** Байты, похожие на JPEG, но с именем .png */
export function makeJpeg() {
  return Buffer.concat([
    Buffer.from([0xff, 0xd8, 0xff, 0xe0, 0x00, 0x10, 0x4a, 0x46, 0x49, 0x46, 0x00]),
    Buffer.alloc(300, 0x41),
  ]);
}
