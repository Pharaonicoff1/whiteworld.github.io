<?php
/**
 * Лимиты запросов. Хранилище — JSON-файл вне веб-корня (см. api/private/),
 * защищённый .htaccess. Переживает перезапуск PHP-FPM, потому что это
 * обычный файл, а не память процесса.
 *
 * Три уровня:
 *   - на IP за 10 минут (защита от одного назойливого игрока)
 *   - на IP за сутки
 *   - глобальный предохранитель на весь сервис за час, чтобы одна бот-волна
 *     не выжгла всю квоту MineSkin
 *
 * PHP-FPM обрабатывает запросы ПАРАЛЛЕЛЬНЫМИ процессами (в отличие от
 * однопоточного Node), поэтому в отличие от исходной реализации здесь
 * обязательна блокировка файла (flock) на время чтения-изменения-записи.
 *
 * check() — быстрая проверка на общих основаниях (шаг 3 конвейера, до
 * чтения тела запроса): читает состояние под разделяемой блокировкой,
 * ничего не меняет.
 *
 * record() — вызывается непосредственно перед платным обращением к
 * MineSkin (шаг 7). Работает под ИСКЛЮЧИТЕЛЬНОЙ блокировкой и повторно
 * проверяет лимит уже внутри неё: это закрывает окно гонки между check()
 * и record(), которое на нескольких параллельных PHP-FPM воркерах вполне
 * реально (в отличие от однопоточного Node, где такой гонки просто не было).
 * Если лимит исчерпан именно в этот момент — состояние не меняется.
 */

if (!defined('SKIN_APP')) { http_response_code(403); exit; }

final class RateLimiter
{
    private const DAY = 86400;

    private string $path;
    private int $perIpMax;
    private int $perIpWindow;
    private int $perDayMax;
    private int $globalMax;
    private int $globalWindow;

    public function __construct(
        string $path,
        int $perIpMax = 5,
        int $perIpWindow = 600,
        int $perDayMax = 20,
        int $globalMax = 60,
        int $globalWindow = 3600
    ) {
        $this->path = $path;
        $this->perIpMax = $perIpMax;
        $this->perIpWindow = $perIpWindow;
        $this->perDayMax = $perDayMax;
        $this->globalMax = $globalMax;
        $this->globalWindow = $globalWindow;
    }

    /** Быстрая проверка без блокировки на запись, до чтения тела запроса. */
    public function check(string $ipKey): array
    {
        $fh = @fopen($this->path, 'c+');
        if ($fh === false) return ['allowed' => true]; // нет файла — не блокируем игру из-за диска

        try {
            flock($fh, LOCK_SH);
            $state = $this->readState($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }

        return $this->evaluate($state, $ipKey, time());
    }

    /**
     * Списание с повторной проверкой лимита внутри эксклюзивной блокировки.
     * @return array{allowed:bool,reason?:string,retryAfter?:int}
     */
    public function record(string $ipKey): array
    {
        $fh = fopen($this->path, 'c+');
        if ($fh === false) return ['allowed' => true]; // см. комментарий выше

        try {
            flock($fh, LOCK_EX);
            $state = $this->readState($fh);
            $now = time();

            $verdict = $this->evaluate($state, $ipKey, $now);
            if (!$verdict['allowed']) return $verdict; // состояние не трогаем

            $state = $this->prune($state, $now);
            $state['global'][] = $now;
            $state['ips'][$ipKey] = array_merge($state['ips'][$ipKey] ?? [], [$now]);

            $this->writeState($fh, $state);

            return ['allowed' => true];
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private function evaluate(array $state, string $ipKey, int $now): array
    {
        $state = $this->prune($state, $now);

        if (count($state['global']) >= $this->globalMax) {
            return ['allowed' => false, 'reason' => 'service_busy', 'retryAfter' => $this->retryFor($state['global'], $this->globalWindow, $now)];
        }

        $hits = $state['ips'][$ipKey] ?? [];
        $recent = array_values(array_filter($hits, fn($ts) => $ts > $now - $this->perIpWindow));
        if (count($recent) >= $this->perIpMax) {
            return ['allowed' => false, 'reason' => 'rate_limited', 'retryAfter' => $this->retryFor($recent, $this->perIpWindow, $now)];
        }
        if (count($hits) >= $this->perDayMax) {
            return ['allowed' => false, 'reason' => 'rate_limited', 'retryAfter' => $this->retryFor($hits, self::DAY, $now)];
        }
        return ['allowed' => true];
    }

    private function prune(array $state, int $now): array
    {
        $state['global'] = array_values(array_filter($state['global'] ?? [], fn($ts) => $ts > $now - $this->globalWindow));
        $ips = [];
        foreach (($state['ips'] ?? []) as $key => $hits) {
            $fresh = array_values(array_filter($hits, fn($ts) => $ts > $now - self::DAY));
            if ($fresh) $ips[$key] = $fresh;
        }
        $state['ips'] = $ips;
        return $state;
    }

    /** @param resource $fh */
    private function readState($fh): array
    {
        rewind($fh);
        $raw = stream_get_contents($fh);
        if ($raw === false || $raw === '') return ['ips' => [], 'global' => []];

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return ['ips' => [], 'global' => []]; // повреждённый файл не роняет сервис

        return [
            'ips' => is_array($decoded['ips'] ?? null) ? $decoded['ips'] : [],
            'global' => is_array($decoded['global'] ?? null) ? $decoded['global'] : [],
        ];
    }

    /** @param resource $fh */
    private function writeState($fh, array $state): void
    {
        $json = json_encode($state);
        rewind($fh);
        ftruncate($fh, 0);
        fwrite($fh, $json);
        fflush($fh);
    }

    private function retryFor(array $list, int $window, int $now): int
    {
        if (!$list) return 1;
        $oldest = min($list);
        return max(1, $oldest + $window - $now);
    }
}
