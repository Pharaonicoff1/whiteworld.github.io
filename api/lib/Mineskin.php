<?php
/**
 * Клиент MineSkin API v2.
 *
 * Схемы сверены с OpenAPI-операциями из исходников docs.mineskin.org
 * (github.com/MineSkin/docs, docs/mineskin-api/*.api.mdx):
 *
 *   POST /v2/queue           multipart, поле файла `file` (required),
 *                            variant: classic|slim|unknown (default unknown),
 *                            visibility: public|unlisted|private
 *                            → 200 Job Completed | 202 Job Processing | 400 | 429 | 500
 *   GET  /v2/queue/{jobId}   → job.status: unknown|waiting|active|failed|completed
 *
 *   готовый скин: skin.texture.url.skin, skin.variant
 *   ошибки: errors[] = [{ code, message }]
 *
 * Заголовок User-Agent помечен в спецификации как required.
 *
 * Файл в MineSkin отправляется вручную собранным multipart-телом (без
 * CURLFile, который требует путь на диске) — так санитизированный PNG
 * весь путь остаётся только в памяти PHP-процесса.
 */

if (!defined('SKIN_APP')) { http_response_code(403); exit; }

final class MineskinError extends RuntimeException
{
    public string $errorCode;
    public int $status;

    public function __construct(string $code, int $status = 502)
    {
        parent::__construct($code);
        $this->errorCode = $code;
        $this->status = $status;
    }
}

final class Mineskin
{
    private const BASE = 'https://api.mineskin.org';
    private const USER_AGENT = 'WhiteWorld/1.0 (whiteworld.su)';
    private const POLL_INTERVAL_US = 1_500_000; // 1.5 с

    /** Итоговый URL обязан быть ссылкой на текстуру Minecraft и ничем иным. */
    public const TEXTURE_URL_RE = '/^https:\/\/textures\.minecraft\.net\/texture\/[0-9a-f]{32,64}$/';

    /**
     * @param callable|null $httpFn (method,url,body,headers,timeoutMs) -> ['status'=>int,'body'=>?string,'error'=>?string]
     * @return array{url:string,variant:string}
     */
    public static function generate(string $png, string $variant, ?string $apiKey, int $budgetMs = 25000, ?callable $httpFn = null): array
    {
        $http = $httpFn ?? [Http::class, 'request'];
        $deadline = microtime(true) + $budgetMs / 1000;

        $boundary = '----WhiteWorldSkin' . bin2hex(random_bytes(16));
        $body = self::buildMultipart($boundary, $png, $variant);

        $headers = self::headers($apiKey);
        $headers['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;

        $res = self::call($http, 'POST', self::BASE . '/v2/queue', $body, $headers, $deadline);

        if ($res['status'] >= 500) throw new MineskinError('mineskin_unavailable', 502);
        if ($res['status'] !== 200 && $res['status'] !== 202) throw new MineskinError('generation_failed', 502);

        $decoded = json_decode($res['body'] ?? '', true);

        // 200 — результат пришёл сразу (например, такой скин уже генерировали)
        $skin = $decoded['skin'] ?? null;
        if ($skin === null) {
            $jobId = $decoded['job']['id'] ?? null;
            if (!is_string($jobId) || $jobId === '') throw new MineskinError('mineskin_unavailable', 502);
            $skin = self::poll($http, $jobId, $apiKey, $deadline);
        }

        $url = $skin['texture']['url']['skin'] ?? null;
        if (!is_string($url) || !preg_match(self::TEXTURE_URL_RE, $url)) {
            // формат не тот, что мы ожидаем — наружу не отдаём ничего
            throw new MineskinError('internal', 502);
        }

        return ['url' => $url, 'variant' => (($skin['variant'] ?? null) === 'slim') ? 'slim' : 'classic'];
    }

    private static function poll(callable $http, string $jobId, ?string $apiKey, float $deadline): array
    {
        for (;;) {
            $left = $deadline - microtime(true);
            if ($left <= 0) throw new MineskinError('timeout', 504);

            usleep((int) min(self::POLL_INTERVAL_US, max(0, $left * 1_000_000)));
            if (microtime(true) >= $deadline) throw new MineskinError('timeout', 504);

            $res = self::call(
                $http, 'GET',
                self::BASE . '/v2/queue/' . rawurlencode($jobId),
                null, self::headers($apiKey), $deadline
            );

            if ($res['status'] >= 500) continue; // временная беда апстрима — пробуем ещё в пределах бюджета
            if ($res['status'] < 200 || $res['status'] >= 300) throw new MineskinError('generation_failed', 502);

            $decoded = json_decode($res['body'] ?? '', true);
            $status = $decoded['job']['status'] ?? null;

            if ($status === 'completed' && isset($decoded['skin'])) return $decoded['skin'];
            if ($status === 'failed') throw new MineskinError('generation_failed', 502);
            // unknown | waiting | active — ждём дальше
        }
    }

    private static function call(callable $http, string $method, string $url, ?string $body, array $headers, float $deadline): array
    {
        $left = $deadline - microtime(true);
        if ($left <= 0) throw new MineskinError('timeout', 504);

        $res = $http($method, $url, $body, $headers, (int) ($left * 1000));

        if ($res['error'] !== null) {
            // curl различает таймаут и прочие сетевые сбои строкой ошибки,
            // но для нас важно лишь то, что ответа не будет
            throw new MineskinError('mineskin_unavailable', 502);
        }
        if ($res['status'] === 429) throw new MineskinError('mineskin_rate_limited', 429);

        return $res;
    }

    private static function headers(?string $apiKey): array
    {
        $h = ['User-Agent' => self::USER_AGENT, 'Accept' => 'application/json'];
        if ($apiKey) $h['Authorization'] = 'Bearer ' . $apiKey;
        return $h;
    }

    private static function buildMultipart(string $boundary, string $png, string $variant): string
    {
        $parts = [];

        $parts[] = "--$boundary\r\n"
            . "Content-Disposition: form-data; name=\"file\"; filename=\"skin.png\"\r\n"
            . "Content-Type: image/png\r\n\r\n"
            . $png . "\r\n";

        // для «авто» поле не отправляем — сработает значение по умолчанию
        // unknown, и модель определит сам MineSkin
        if ($variant === 'classic' || $variant === 'slim') {
            $parts[] = "--$boundary\r\n"
                . "Content-Disposition: form-data; name=\"variant\"\r\n\r\n"
                . $variant . "\r\n";
        }

        // скины игроков не должны попадать в публичную галерею
        $parts[] = "--$boundary\r\n"
            . "Content-Disposition: form-data; name=\"visibility\"\r\n\r\n"
            . "unlisted\r\n";

        $parts[] = "--$boundary--\r\n";

        return implode('', $parts);
    }
}
