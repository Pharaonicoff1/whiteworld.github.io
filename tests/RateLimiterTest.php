<?php
/** Порт server/test/limits.test.mjs — те же сценарии для файлового RateLimiter. */

function rl_tmp_path(): string
{
    $dir = sys_get_temp_dir() . '/wwlimits-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    return $dir . '/limits.json';
}

test('шестой запрос с одного IP за 10 минут отклоняется (через record)', function () {
    $path = rl_tmp_path();
    $l = new RateLimiter($path, 5, 600, 1000, 1000, 3600);
    for ($i = 0; $i < 5; $i++) {
        $r = $l->record('ip1');
        assert_eq(true, $r['allowed'], "запрос " . ($i + 1) . " должен пройти");
    }
    $v = $l->record('ip1');
    assert_eq(false, $v['allowed']);
    assert_eq('rate_limited', $v['reason']);
    assert_true($v['retryAfter'] > 0);
    @unlink($path);
});

test('check() не мутирует состояние', function () {
    $path = rl_tmp_path();
    $l = new RateLimiter($path, 5, 600, 1000, 1000, 3600);
    for ($i = 0; $i < 10; $i++) $l->check('ip1'); // много "пиков", не должны считаться
    $r = $l->record('ip1');
    assert_eq(true, $r['allowed'], 'check() не должен расходовать лимит');
    @unlink($path);
});

test('другой IP не задет', function () {
    $path = rl_tmp_path();
    $l = new RateLimiter($path, 5, 600, 1000, 1000, 3600);
    for ($i = 0; $i < 5; $i++) $l->record('ip1');
    $v = $l->check('ip2');
    assert_eq(true, $v['allowed']);
    @unlink($path);
});

test('суточный потолок', function () {
    $path = rl_tmp_path();
    $l = new RateLimiter($path, 1000, 600, 20, 1000, 3600);
    for ($i = 0; $i < 20; $i++) {
        $r = $l->record('ip1');
        assert_eq(true, $r['allowed'], "запрос " . ($i + 1));
    }
    $v = $l->record('ip1');
    assert_eq(false, $v['allowed']);
    assert_eq('rate_limited', $v['reason']);
    @unlink($path);
});

test('глобальный предохранитель отдаёт service_busy', function () {
    $path = rl_tmp_path();
    $l = new RateLimiter($path, 1000, 600, 1000, 3, 3600);
    for ($i = 0; $i < 3; $i++) $l->record("ip$i");
    $v = $l->record('ip-new');
    assert_eq(false, $v['allowed']);
    assert_eq('service_busy', $v['reason']);
    @unlink($path);
});

test('счётчики переживают "рестарт" (новый экземпляр, тот же файл)', function () {
    $path = rl_tmp_path();
    $first = new RateLimiter($path, 5, 600, 1000, 1000, 3600);
    for ($i = 0; $i < 5; $i++) $first->record('ip1');
    assert_true(file_exists($path), 'файл состояния должен быть создан');

    $second = new RateLimiter($path, 5, 600, 1000, 1000, 3600);
    $v = $second->record('ip1');
    assert_eq(false, $v['allowed'], 'лимит должен сохраниться после "рестарта"');
    assert_eq('rate_limited', $v['reason']);
    @unlink($path);
});

test('повреждённый файл состояния не роняет сервис', function () {
    $path = rl_tmp_path();
    file_put_contents($path, '{ это не json');
    $l = new RateLimiter($path, 5, 600, 1000, 1000, 3600);
    $r = $l->record('ip1');
    assert_eq(true, $r['allowed']);
    @unlink($path);
});

test('record() повторно проверяет лимит внутри блокировки (не только check())', function () {
    // Даже если бы кто-то вызывал record() напрямую много раз подряд без
    // предварительного check(), лимит всё равно не будет превышен —
    // именно это и защищает от гонки между параллельными PHP-FPM воркерами.
    $path = rl_tmp_path();
    $l = new RateLimiter($path, 3, 600, 1000, 1000, 3600);
    $allowed = 0;
    for ($i = 0; $i < 10; $i++) {
        if ($l->record('ip1')['allowed']) $allowed++;
    }
    assert_eq(3, $allowed, 'ровно perIpMax запросов должно пройти, независимо от порядка вызовов');
    @unlink($path);
});
