/**
 * Логи в формате JSON-строк.
 *
 * Пишем: время, соленый хеш IP, SHA-256 загруженного PNG, итоговый хеш
 * текстуры, результат. Не пишем: содержимое файла, ключи, заголовки целиком.
 *
 * Хеш скина нужен для модерации: по жалобе на непристойный скин можно найти,
 * когда и с какого (хешированного) адреса он был сгенерирован — см. README.
 */

import { createHash } from 'node:crypto';
import { appendFileSync, mkdirSync } from 'node:fs';
import { dirname } from 'node:path';

export const sha256 = (data) => createHash('sha256').update(data).digest('hex');

/** Соленый хеш IP — сырых адресов не храним нигде. */
export function hashIp(ip, salt) {
  return sha256(`${salt}:${ip}`).slice(0, 32);
}

export function createLogger({ path, salt, stream = process.stdout } = {}) {
  if (path) {
    try { mkdirSync(dirname(path), { recursive: true }); } catch { /* каталог создаст systemd */ }
  }

  return {
    hashIp: (ip) => hashIp(ip, salt),

    write(event) {
      const line = JSON.stringify({ ts: new Date().toISOString(), ...event });
      try {
        if (path) appendFileSync(path, line + '\n');
        else stream.write(line + '\n');
      } catch {
        // логи не должны ронять сервис
      }
    },
  };
}
