# whiteworld-web

Сайт Minecraft-сервера WhiteWorld — статические страницы плюс небольшой сервис
генерации скинов.

| Страница | Файл |
|---|---|
| Главная | `index.html` |
| Правила | `rules.html` |
| Голосовой чат | `voice.html` |
| Ссылки | `links.html` |
| **Загрузка скина** | `skin.html` → отдаётся по `/skin` |
| 404 | `404.html` |

---

## Сервис загрузки скинов

Игрок загружает PNG на `/skin`, сервис прогоняет файл через MineSkin API
и возвращает готовую команду `/skin url "<ссылка>" <variant>` для SkinsRestorer.

```
браузер → nginx → 127.0.0.1:8787 (whiteworld-skin) → api.mineskin.org
```

Ключ MineSkin живёт только в `/etc/whiteworld/skin.env` и в браузер не попадает.
Загруженные файлы нигде не сохраняются — идут транзитом.

### Состав

```
server/
  src/index.mjs      HTTP-сервер (node:http, слушает только 127.0.0.1)
  src/pipeline.mjs   конвейер из 9 шагов
  src/png.mjs        валидация и санитизация PNG, без зависимостей
  src/mineskin.mjs   очередь MineSkin, опрос, проверка ответа
  src/limits.mjs     лимиты по IP и глобальный, файловое хранилище
  src/turnstile.mjs  проверка антибот-токена
  src/log.mjs        JSON-логи с хешированием IP
  test/              45 тестов (node --test)

assets/
  skin.css, skin.js            стили и логика страницы (внешние — из-за CSP)
  vendor/skinview3d.bundle.js  3D-превью, локально
  fonts/, fonts.css            Unbounded и Onest, самохостинг

deploy/
  nginx-whiteworld.conf        фрагмент конфига nginx
  whiteworld-skin.service      systemd-юнит
  logrotate-whiteworld-skin    ротация логов
  skin.env.example             образец файла с секретами
```

Единственная прод-зависимость — `busboy` (плюс транзитивно `streamsearch`).
Обе на чистом JS, без нативного кода и install-скриптов.

---

## Установка

### 1. Пользователь и каталоги

```bash
sudo useradd --system --no-create-home --shell /usr/sbin/nologin whiteworld-skin
sudo install -d -m 750 -o whiteworld-skin -g whiteworld-skin /var/lib/whiteworld-skin
sudo install -d -m 750 -o whiteworld-skin -g whiteworld-skin /var/log/whiteworld-skin
```

### 2. Код сервиса

```bash
sudo install -d -m 755 /opt/whiteworld-skin
sudo cp -r server/src server/package.json server/package-lock.json /opt/whiteworld-skin/
cd /opt/whiteworld-skin
sudo npm ci --omit=dev --ignore-scripts
sudo chown -R root:root /opt/whiteworld-skin   # сервису код нужен только на чтение
```

### 3. Секреты

```bash
sudo install -d -m 750 -o root -g root /etc/whiteworld
sudo cp deploy/skin.env.example /etc/whiteworld/skin.env
sudo chmod 600 /etc/whiteworld/skin.env
sudo nano /etc/whiteworld/skin.env
```

Заполнить:

- `MINESKIN_API_KEY` — с <https://account.mineskin.org/keys>
- `TURNSTILE_SECRET_KEY` — секретный ключ виджета Turnstile
- `LOG_SALT` — `openssl rand -hex 32`

### 4. Turnstile

1. Cloudflare → **Turnstile** → **Add widget**, домен `whiteworld.su`, режим **Invisible**.
2. **Secret key** → в `/etc/whiteworld/skin.env`.
3. **Site key** → в `skin.html` вместо плейсхолдера:

```bash
sed -i 's/TURNSTILE_SITE_KEY/0x4AAAAAAA.../' skin.html
```

Site key публичный, его наличие в HTML — нормально. Secret key в репозиторий не попадает.

### 5. systemd

```bash
sudo cp deploy/whiteworld-skin.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now whiteworld-skin
systemctl status whiteworld-skin
```

### 6. nginx

Две строки из шапки `deploy/nginx-whiteworld.conf` — в контекст `http {}`,
остальное влить в server-блок сайта. Затем:

```bash
sudo nginx -t && sudo systemctl reload nginx
```

### 7. Логи

```bash
sudo cp deploy/logrotate-whiteworld-skin /etc/logrotate.d/whiteworld-skin
```

### 8. Фаервол

Порт `8787` наружу **не открывается** — сервис слушает только `127.0.0.1`.
Ничего добавлять в UFW не нужно; наоборот, стоит убедиться, что порт закрыт.

---

## Проверка после установки

```bash
# сервис жив
systemctl status whiteworld-skin

# порт снаружи не виден (запускать с ДРУГОЙ машины)
nmap -Pn -p 8787 whiteworld.su          # ожидаем closed/filtered

# запрос без Origin
curl -s -o /dev/null -w '%{http_code}\n' -X POST https://whiteworld.su/api/skin-upload
# ожидаем 403

# запрос с Origin, но без токена Turnstile
curl -s -X POST https://whiteworld.su/api/skin-upload \
     -H 'Origin: https://whiteworld.su' -F file=@skin.png
# ожидаем {"ok":false,"error":"captcha_failed"}

# файл 50 МБ обрывается на nginx, до сервиса не доходит
head -c 50000000 /dev/urandom > /tmp/big.png
curl -s -o /dev/null -w '%{http_code}\n' -X POST https://whiteworld.su/api/skin-upload \
     -H 'Origin: https://whiteworld.su' -F file=@/tmp/big.png
# ожидаем 413

# заголовки безопасности
curl -sI https://whiteworld.su/skin | grep -i -E 'content-security-policy|x-frame|nosniff|strict-transport'

# ключей в публичной директории нет
grep -ri 'msk_' /var/www/whiteworld ; echo "код выхода: $?"   # ожидаем пусто, код 1
```

Тесты сервиса:

```bash
cd server && npm test        # 45 тестов
```

---

## Модерация: поиск автора по скину

В логи пишется SHA-256 самого PNG и хеш итоговой текстуры, а IP хранится
только в виде соленого хеша. Сырых адресов на диске нет.

Пришла жалоба на непристойный скин — берём хеш текстуры из его ссылки
(`https://textures.minecraft.net/texture/<хеш>`) и ищем:

```bash
grep '"texture":"<хеш>"' /var/log/whiteworld-skin/skin.log
```

В строке будет время генерации и поле `ip` — соленый хеш адреса. Чтобы
проверить конкретного подозреваемого, считаем хеш его IP той же солью:

```bash
node -e 'const c=require("crypto");
console.log(c.createHash("sha256").update(process.argv[1]+":"+process.argv[2]).digest("hex").slice(0,32))' \
  "$(grep LOG_SALT /etc/whiteworld/skin.env | cut -d= -f2)" "203.0.113.10"
```

Совпал с полем `ip` в логе — это он. Обратной расшифровки нет: по логам
восстановить список адресов невозможно, только подтвердить конкретную догадку.

Если тот же PNG загружали несколько раз, все случаи находятся по полю `png`.

---

## Эксплуатация

```bash
journalctl -u whiteworld-skin -f              # что происходит
tail -f /var/log/whiteworld-skin/skin.log     # события генерации

# сбросить счётчики лимитов
sudo systemctl stop whiteworld-skin
sudo rm /var/lib/whiteworld-skin/limits.json
sudo systemctl start whiteworld-skin
```

Лимиты по умолчанию: 5 генераций с IP за 10 минут, 20 за сутки, 60 на весь
сервис в час. Меняются переменными `RATE_PER_IP`, `RATE_PER_IP_DAY`,
`RATE_GLOBAL_HOUR` в env-файле.
