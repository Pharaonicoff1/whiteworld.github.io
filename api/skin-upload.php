<?php
/**
 * WhiteWorld — приём PNG-скина и генерация текстуры через MineSkin API v2.
 *
 * Тонкая HTTP-обвязка: собирает контекст из суперглобальных переменных и
 * зовёт Pipeline::handle() — там же, в lib/Pipeline.php, описан порядок
 * шагов и лежит вся логика, покрытая тестами.
 *
 * Ключ MineSkin живёт только в api/config.php (вне git) и в браузер не
 * попадает.
 */

define('SKIN_APP', true);

// На shared-хостинге display_errors нередко включён по умолчанию — здесь
// это реальный риск утечки путей и деталей окружения через JSON-ответ.
// Отключаем именно для этого скрипта, независимо от общего php.ini.
ini_set('display_errors', '0');
error_reporting(E_ALL);

// Опрос MineSkin может занять до ~25 секунд. На типовом хостинге
// max_execution_time по умолчанию — 30, но панель может быть настроена
// иначе. Просим больше здесь; если платформа всё равно оборвёт раньше —
// это ограничение хостинга, см. README.
set_time_limit(30);

require __DIR__ . '/lib/Http.php';
require __DIR__ . '/lib/Png.php';
require __DIR__ . '/lib/Mineskin.php';
require __DIR__ . '/lib/Turnstile.php';
require __DIR__ . '/lib/RateLimiter.php';
require __DIR__ . '/lib/Logger.php';
require __DIR__ . '/lib/Pipeline.php';

function json_response(int $status, array $body, array $extraHeaders = []): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    foreach ($extraHeaders as $k => $v) header("$k: $v");
    echo json_encode($body);
}

/** Доверяем заголовкам прокси только если запрос реально пришёл с петли. */
function client_ip(): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    $loopback = in_array($remote, ['127.0.0.1', '::1'], true);

    if ($loopback) {
        if (!empty($_SERVER['HTTP_X_REAL_IP'])) return trim($_SERVER['HTTP_X_REAL_IP']);
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        }
    }

    return $remote;
}

// --- конфигурация ---

$configPath = __DIR__ . '/config.php';
if (!is_file($configPath)) {
    json_response(500, ['ok' => false, 'error' => 'internal']);
    exit;
}
/** @var array $config */
$config = require $configPath;

$allowedOrigin = $config['allowed_origin'] ?? 'https://whiteworld.su';
$privateDir = $config['private_dir'] ?? (__DIR__ . '/private');

$limiter = new RateLimiter(
    $privateDir . '/limits.json',
    (int) ($config['rate_per_ip'] ?? 5),
    600,
    (int) ($config['rate_per_ip_day'] ?? 20),
    (int) ($config['rate_global_hour'] ?? 60),
    3600
);
$logger = new Logger($privateDir . '/skin.log', (string) ($config['log_salt'] ?? ''));

// --- CORS ---

$origin = $_SERVER['HTTP_ORIGIN'] ?? null;
$corsHeaders = [];
if ($origin === $allowedOrigin) {
    $corsHeaders = [
        'Access-Control-Allow-Origin' => $allowedOrigin,
        'Access-Control-Allow-Methods' => 'POST, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type, X-Turnstile-Token',
        'Access-Control-Max-Age' => '600',
        'Vary' => 'Origin',
    ];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    if (!$corsHeaders) { http_response_code(403); exit; }
    http_response_code(204);
    foreach ($corsHeaders as $k => $v) header("$k: $v");
    exit;
}

foreach ($corsHeaders as $k => $v) header("$k: $v");

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(405, ['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

// --- сборка контекста и вызов конвейера ---

try {
    $result = Pipeline::handle([
        'ip' => client_ip(),
        'origin' => $origin,
        'referer' => $_SERVER['HTTP_REFERER'] ?? '',
        'turnstileToken' => $_SERVER['HTTP_X_TURNSTILE_TOKEN'] ?? '',
        'upload' => $_FILES['file'] ?? null,
        'variant' => (string) ($_POST['variant'] ?? 'auto'),
        'allowedOrigin' => $allowedOrigin,
        'expectedHostname' => $config['expected_hostname'] ?? null,
        'turnstileSecret' => $config['turnstile_secret_key'] ?? '',
        'mineskinKey' => $config['mineskin_api_key'] ?? null,
        'limiter' => $limiter,
        'logger' => $logger,
    ]);

    $headers = [];
    if (isset($result['body']['retryAfter'])) $headers['Retry-After'] = (string) $result['body']['retryAfter'];
    json_response($result['status'], $result['body'], $headers);
} catch (Throwable $e) {
    // наружу — только код, никаких стектрейсов и путей
    json_response(500, ['ok' => false, 'error' => 'internal']);
}
