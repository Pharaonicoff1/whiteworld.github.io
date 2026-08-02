<?php
/**
 * Конвейер обработки загрузки, вынесенный из skin-upload.php в отдельный
 * класс с инъекцией зависимостей (verifyFn/generateFn) — специально для
 * того, чтобы порядок шагов можно было проверить тестами так же строго,
 * как в исходной Node-версии (pipeline.mjs), не дёргая настоящие MineSkin
 * и Turnstile.
 *
 * Шаги идут строго по порядку, и каждый следующий выполняется только если
 * предыдущий прошёл:
 *   1. Origin/Referer
 *   2. антибот-токен (заголовок, тело запроса ещё не тронуто)
 *   3. лимиты (быстрая проверка, до чтения файла)
 *   4. чтение файла с жёстким кап-лимитом
 *   5. валидация PNG
 *   6. санитизация PNG
 *   7. запрос в MineSkin (лимит списывается непосредственно перед этим шагом)
 *   8. валидация ответа MineSkin (внутри Mineskin::generate)
 *   9. отдача результата
 */

if (!defined('SKIN_APP')) { http_response_code(403); exit; }

final class Pipeline
{
    public const MAX_FILE_BYTES = 2 * 1024 * 1024;

    /**
     * @param array $ctx {
     *   ip: string, origin: ?string, referer: ?string, turnstileToken: string,
     *   upload: ?array{error:int,size:int,tmp_name:string}|array{error:int,size:int,bytes:string},
     *   variant: string,
     *   allowedOrigin: string, expectedHostname: ?string,
     *   turnstileSecret: ?string, mineskinKey: ?string,
     *   limiter: RateLimiter, logger: Logger,
     *   verifyFn?: callable, generateFn?: callable,
     *   readUploadFn?: callable
     * }
     * @return array{status:int,body:array}
     */
    public static function handle(array $ctx): array
    {
        $verifyFn = $ctx['verifyFn'] ?? [Turnstile::class, 'verify'];
        $generateFn = $ctx['generateFn'] ?? [Mineskin::class, 'generate'];
        /** @var RateLimiter $limiter */
        $limiter = $ctx['limiter'];
        /** @var Logger $logger */
        $logger = $ctx['logger'];

        $ipKey = $logger->hashIp($ctx['ip']);
        $log = fn(string $result, array $extra = []) => $logger->write(['ip' => $ipKey, 'result' => $result] + $extra);

        // --- 1. Origin ---
        $origin = $ctx['origin'];
        if (!$origin || $origin !== $ctx['allowedOrigin']) {
            $log('bad_origin');
            return self::err(403, 'bad_origin');
        }
        $referer = $ctx['referer'] ?? '';
        if ($referer !== '' && strpos($referer, $ctx['allowedOrigin'] . '/') !== 0) {
            $log('bad_origin');
            return self::err(403, 'bad_origin');
        }

        // --- 2. антибот (токен в заголовке, тело ещё не тронуто) ---
        $captcha = $verifyFn($ctx['turnstileToken'] ?? '', $ctx['ip'], $ctx['turnstileSecret'] ?? '', $ctx['expectedHostname'] ?? null);
        if (!$captcha['ok']) {
            $log('captcha_failed', ['reason' => $captcha['reason'] ?? '']);
            return self::err(403, 'captcha_failed');
        }

        // --- 3. лимиты: быстрая проверка до чтения файла ---
        $verdict = $limiter->check($ipKey);
        if (!$verdict['allowed']) {
            $log($verdict['reason']);
            return self::err($verdict['reason'] === 'service_busy' ? 503 : 429, $verdict['reason'], ['retryAfter' => $verdict['retryAfter']]);
        }

        // --- 4. чтение файла с жёстким кап-лимитом ---
        $readUploadFn = $ctx['readUploadFn'] ?? [self::class, 'defaultReadUpload'];
        $read = $readUploadFn($ctx['upload'] ?? null);
        if (!$read['ok']) {
            $log($read['error']);
            return self::err($read['error'] === 'file_too_large' ? 413 : 400, $read['error']);
        }

        $bytes = $read['bytes'];
        $pngHash = Logger::hashPng($bytes);

        // --- 5 и 6. валидация и санитизация (пиксели не декодируем) ---
        $checked = Png::validateAndSanitize($bytes);
        unset($bytes);

        if (!$checked['ok']) {
            $log($checked['error'], ['png' => $pngHash]);
            $status = $checked['error'] === 'bad_dimensions' ? 422 : 415;
            $extra = $checked['error'] === 'bad_dimensions'
                ? ['width' => $checked['width'], 'height' => $checked['height']]
                : [];
            return self::err($status, $checked['error'], $extra);
        }

        $variant = in_array($ctx['variant'] ?? 'auto', ['classic', 'slim'], true) ? $ctx['variant'] : 'auto';

        // --- 7. MineSkin: расход списываем непосредственно перед вызовом ---
        $reserve = $limiter->record($ipKey);
        if (!$reserve['allowed']) {
            $log($reserve['reason']);
            return self::err($reserve['reason'] === 'service_busy' ? 503 : 429, $reserve['reason'], ['retryAfter' => $reserve['retryAfter'] ?? 60]);
        }

        try {
            $result = $generateFn($checked['sanitized'], $variant, $ctx['mineskinKey'] ?? null);

            // --- 8 и 9. ответ уже проверен внутри generateFn ---
            $url = $result['url'];
            $resVariant = $result['variant'];
            $texture = substr($url, strrpos($url, '/') + 1);

            $log('ok', ['png' => $pngHash, 'texture' => $texture, 'variant' => $resVariant]);

            return [
                'status' => 200,
                'body' => [
                    'ok' => true,
                    'url' => $url,
                    'variant' => $resVariant,
                    'command' => sprintf('/skin url "%s" %s', $url, $resVariant),
                ],
            ];
        } catch (MineskinError $e) {
            $log($e->errorCode, ['png' => $pngHash]);
            return self::err($e->status, $e->errorCode); // текст ошибки апстрима наружу не уходит
        }
    }

    /** Реальное чтение $_FILES-подобного элемента с жёстким кап-лимитом. */
    public static function defaultReadUpload(?array $upload): array
    {
        if ($upload === null || !isset($upload['error'])) return ['ok' => false, 'error' => 'no_file'];

        if (in_array($upload['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return ['ok' => false, 'error' => 'file_too_large'];
        }
        if ($upload['error'] !== UPLOAD_ERR_OK) return ['ok' => false, 'error' => 'bad_request'];

        if (($upload['size'] ?? 0) > self::MAX_FILE_BYTES) {
            if (!empty($upload['tmp_name'])) @unlink($upload['tmp_name']);
            return ['ok' => false, 'error' => 'file_too_large'];
        }

        if (isset($upload['bytes'])) {
            // тестовый путь: байты уже в памяти, файла на диске нет
            $bytes = $upload['bytes'];
        } else {
            if (!is_uploaded_file($upload['tmp_name'])) return ['ok' => false, 'error' => 'bad_request'];
            $bytes = file_get_contents($upload['tmp_name']);
            // PHP сам положил файл во временную папку до вызова нашего кода —
            // неизбежное свойство стандартной обработки загрузок в PHP.
            // Удаляем сразу, до какой-либо другой обработки.
            @unlink($upload['tmp_name']);
        }

        if ($bytes === false || strlen($bytes) > self::MAX_FILE_BYTES) {
            return ['ok' => false, 'error' => 'file_too_large'];
        }

        return ['ok' => true, 'bytes' => $bytes];
    }

    private static function err(int $status, string $error, array $extra = []): array
    {
        return ['status' => $status, 'body' => ['ok' => false, 'error' => $error] + $extra];
    }
}
