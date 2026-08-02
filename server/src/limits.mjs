/**
 * Лимиты запросов. Хранилище — обычный JSON-файл вне веб-рута с атомарной
 * записью (пишем во временный файл и переименовываем), поэтому счётчики
 * переживают рестарт сервиса. Ноль зависимостей.
 *
 * Три уровня:
 *   - на IP за 10 минут (защита от одного назойливого игрока)
 *   - на IP за сутки
 *   - глобальный предохранитель на весь сервис за час, чтобы одна бот-волна
 *     не выжгла всю квоту MineSkin
 *
 * Ключ IP хранится уже в виде соленого хеша — сырых адресов на диске нет.
 *
 * Расход записывается ПЕРЕД обращением к MineSkin: именно вызов апстрима
 * стоит денег и квоты, поэтому неудачная генерация тоже должна считаться.
 */

import { readFileSync, writeFileSync, renameSync, mkdirSync } from 'node:fs';
import { dirname } from 'node:path';

const MINUTE = 60_000;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;

export function createLimiter({
  path,
  perIpMax = 5,
  perIpWindow = 10 * MINUTE,
  perDayMax = 20,
  globalMax = 60,
  globalWindow = HOUR,
  now = () => Date.now(),
} = {}) {
  let state = { ips: {}, global: [] };
  let writing = false;
  let dirty = false;

  if (path) {
    try {
      mkdirSync(dirname(path), { recursive: true });
      const raw = readFileSync(path, 'utf8');
      const parsed = JSON.parse(raw);
      if (parsed && typeof parsed === 'object') {
        state.ips = parsed.ips && typeof parsed.ips === 'object' ? parsed.ips : {};
        state.global = Array.isArray(parsed.global) ? parsed.global : [];
      }
    } catch {
      // файла нет или он повреждён — начинаем с чистого состояния
      state = { ips: {}, global: [] };
    }
  }

  function prune(t) {
    state.global = state.global.filter((ts) => ts > t - globalWindow);
    for (const [key, list] of Object.entries(state.ips)) {
      const fresh = list.filter((ts) => ts > t - DAY);
      if (fresh.length) state.ips[key] = fresh;
      else delete state.ips[key];
    }
  }

  function persist() {
    if (!path) return;
    if (writing) { dirty = true; return; }
    writing = true;
    try {
      const tmp = `${path}.tmp`;
      writeFileSync(tmp, JSON.stringify(state), { mode: 0o600 });
      renameSync(tmp, path); // атомарная подмена
    } catch {
      // не смогли записать — счётчики останутся в памяти, сервис не роняем
    } finally {
      writing = false;
      if (dirty) { dirty = false; persist(); }
    }
  }

  return {
    /** Проверка без списания. Возвращает код причины отказа либо null. */
    check(ipKey) {
      const t = now();
      prune(t);

      if (state.global.length >= globalMax) {
        return { allowed: false, reason: 'service_busy', retryAfter: retryFor(state.global, globalWindow, t) };
      }

      const hits = state.ips[ipKey] || [];
      const recent = hits.filter((ts) => ts > t - perIpWindow);
      if (recent.length >= perIpMax) {
        return { allowed: false, reason: 'rate_limited', retryAfter: retryFor(recent, perIpWindow, t) };
      }
      if (hits.length >= perDayMax) {
        return { allowed: false, reason: 'rate_limited', retryAfter: retryFor(hits, DAY, t) };
      }
      return { allowed: true };
    },

    /** Списание. Вызывается непосредственно перед обращением к MineSkin. */
    record(ipKey) {
      const t = now();
      prune(t);
      state.global.push(t);
      state.ips[ipKey] = (state.ips[ipKey] || []).concat(t);
      persist();
    },

    /** Только для тестов. */
    _state: () => state,
  };

  function retryFor(list, window, t) {
    const oldest = Math.min(...list);
    return Math.max(1, Math.ceil((oldest + window - t) / 1000));
  }
}
