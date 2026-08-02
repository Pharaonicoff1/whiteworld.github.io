<?php
/** Тесты Turnstile::verify — со стаб-HTTP-клиентом. */

function ts_stub(int $status, array $body, ?string $error = null): callable
{
    return function () use ($status, $body, $error) {
        if ($error !== null) return ['status' => 0, 'body' => null, 'error' => $error];
        return ['status' => $status, 'body' => json_encode($body), 'error' => null];
    };
}

test('успешная проверка', function () {
    $fn = ts_stub(200, ['success' => true, 'hostname' => 'whiteworld.su']);
    $r = Turnstile::verify('tok', '1.2.3.4', 'secret', 'whiteworld.su', 8000, $fn);
    assert_eq(true, $r['ok']);
});

test('без секрета — отказ, сеть не дёргается', function () {
    $called = false;
    $fn = function () use (&$called) { $called = true; return ['status' => 200, 'body' => '{}', 'error' => null]; };
    $r = Turnstile::verify('tok', '1.2.3.4', '', 'whiteworld.su', 8000, $fn);
    assert_eq(false, $r['ok']);
    assert_eq('not_configured', $r['reason']);
    assert_true(!$called, 'без секрета вызывать Cloudflare не нужно');
});

test('пустой токен — отказ без сети', function () {
    $called = false;
    $fn = function () use (&$called) { $called = true; return ['status' => 200, 'body' => '{}', 'error' => null]; };
    $r = Turnstile::verify('', '1.2.3.4', 'secret', 'whiteworld.su', 8000, $fn);
    assert_eq(false, $r['ok']);
    assert_true(!$called);
});

test('success:false — отказ', function () {
    $fn = ts_stub(200, ['success' => false, 'error-codes' => ['invalid-input-response']]);
    $r = Turnstile::verify('tok', '1.2.3.4', 'secret', null, 8000, $fn);
    assert_eq(false, $r['ok']);
    assert_eq('rejected', $r['reason']);
});

test('чужой hostname в ответе — отказ', function () {
    $fn = ts_stub(200, ['success' => true, 'hostname' => 'evil.example']);
    $r = Turnstile::verify('tok', '1.2.3.4', 'secret', 'whiteworld.su', 8000, $fn);
    assert_eq(false, $r['ok']);
    assert_eq('bad_hostname', $r['reason']);
});

test('сетевая ошибка — verify_unavailable', function () {
    $fn = ts_stub(0, [], 'connection refused');
    $r = Turnstile::verify('tok', '1.2.3.4', 'secret', null, 8000, $fn);
    assert_eq(false, $r['ok']);
    assert_eq('verify_unavailable', $r['reason']);
});

test('запрос содержит secret и response', function () {
    $seen = null;
    $fn = function ($method, $url, $body, $headers, $timeout) use (&$seen) {
        $seen = json_decode($body, true);
        return ['status' => 200, 'body' => json_encode(['success' => true]), 'error' => null];
    };
    Turnstile::verify('my-token', '9.9.9.9', 'my-secret', null, 8000, $fn);
    assert_eq('my-secret', $seen['secret']);
    assert_eq('my-token', $seen['response']);
    assert_eq('9.9.9.9', $seen['remoteip']);
});
