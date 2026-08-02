<?php
/**
 * Минималистичный тест-раннер без зависимостей (Composer/PHPUnit негде
 * ставить без SSH). Запуск: php tests/run.php
 */

define('SKIN_APP', true);

require __DIR__ . '/../api/lib/Http.php';
require __DIR__ . '/../api/lib/Png.php';
require __DIR__ . '/../api/lib/Mineskin.php';
require __DIR__ . '/../api/lib/Turnstile.php';
require __DIR__ . '/../api/lib/RateLimiter.php';
require __DIR__ . '/../api/lib/Logger.php';
require __DIR__ . '/../api/lib/Pipeline.php';
require __DIR__ . '/helpers.php';

$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;

function test(string $name, callable $fn): void
{
    try {
        $fn();
        $GLOBALS['__pass']++;
        echo "  ok - $name\n";
    } catch (Throwable $e) {
        $GLOBALS['__fail']++;
        echo "  FAIL - $name  ({$e->getMessage()})\n";
    }
}

function assert_true($cond, string $msg = ''): void
{
    if (!$cond) throw new RuntimeException($msg !== '' ? $msg : 'assertion failed');
}

function assert_eq($expected, $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        $m = ($msg !== '' ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true);
        throw new RuntimeException($m);
    }
}

function assert_throws(callable $fn, ?callable $checkException = null, string $msg = ''): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($checkException !== null && !$checkException($e)) {
            throw new RuntimeException(($msg !== '' ? "$msg: " : '') . 'исключение не прошло проверку: ' . get_class($e) . ' ' . $e->getMessage());
        }
        return;
    }
    throw new RuntimeException(($msg !== '' ? "$msg: " : '') . 'ожидалось исключение, но его не было');
}

$files = glob(__DIR__ . '/*Test.php');
sort($files);
foreach ($files as $f) {
    echo "\n=== " . basename($f) . " ===\n";
    require $f;
}

printf("\n---\nПройдено: %d   Провалено: %d\n", $GLOBALS['__pass'], $GLOBALS['__fail']);
exit($GLOBALS['__fail'] ? 1 : 0);
