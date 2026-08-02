<?php
/** Порт server/test/mineskin.test.mjs — со стаб-HTTP-клиентом вместо реальной сети. */

$GOOD_URL = 'https://textures.minecraft.net/texture/' . str_repeat('b', 48);

function ms_done(string $variant = 'classic', ?string $url = null): array
{
    global $GOOD_URL;
    return [
        'job' => ['id' => 'j1', 'status' => 'completed'],
        'skin' => ['variant' => $variant, 'texture' => ['url' => ['skin' => $url ?? $GOOD_URL], 'data' => ['value' => 'v', 'signature' => 's']]],
    ];
}

/**
 * Возвращает [httpFn, $recorder]. $recorder — объект (не массив!), потому
 * что объекты в PHP имеют семантику ссылки на своё состояние: мутации
 * calls[] внутри замыкания видны в вызывающем коде и после return. Массив
 * пришлось бы возвращать по значению, и тест видел бы пустой снимок.
 */
function ms_stub(array $plan): array
{
    $recorder = new stdClass();
    $recorder->calls = [];
    $i = 0;
    $fn = function (string $method, string $url, ?string $body, array $headers, int $timeoutMs) use ($plan, $recorder, &$i) {
        $recorder->calls[] = ['method' => $method, 'url' => $url, 'body' => $body, 'headers' => $headers];
        $step = $plan[min($i, count($plan) - 1)];
        $i++;
        if (isset($step['error'])) return ['status' => 0, 'body' => null, 'error' => $step['error']];
        return ['status' => $step['status'], 'body' => json_encode($step['body']), 'error' => null];
    };
    return [$fn, $recorder];
}

test('200 сразу — результат без опроса', function () use ($GOOD_URL) {
    [$fn, $rec] = ms_stub([['status' => 200, 'body' => ms_done()]]);
    $r = Mineskin::generate('x', 'auto', 'msk_x', 25000, $fn);
    assert_eq($GOOD_URL, $r['url']);
    assert_eq('classic', $r['variant']);
    assert_eq(1, count($rec->calls));
    assert_true(str_ends_with($rec->calls[0]['url'], '/v2/queue'));
    assert_eq('POST', $rec->calls[0]['method']);
});

test('обязательные заголовки и поля формы', function () {
    [$fn, $rec] = ms_stub([['status' => 200, 'body' => ms_done()]]);
    Mineskin::generate('x', 'slim', 'msk_secret', 25000, $fn);
    assert_eq('WhiteWorld/1.0 (whiteworld.su)', $rec->calls[0]['headers']['User-Agent']);
    assert_eq('Bearer msk_secret', $rec->calls[0]['headers']['Authorization']);
    $body = $rec->calls[0]['body'];
    assert_true(strpos($body, 'name="variant"') !== false && strpos($body, "\r\n\r\nslim\r\n") !== false, 'variant=slim должен уйти в форму');
    assert_true(strpos($body, 'name="visibility"') !== false && strpos($body, 'unlisted') !== false, 'visibility=unlisted обязателен');
    assert_true(strpos($body, 'name="file"') !== false, 'файл должен присутствовать в multipart');
});

test('variant auto — поле не отправляется (сработает автодетект)', function () {
    [$fn, $rec] = ms_stub([['status' => 200, 'body' => ms_done()]]);
    Mineskin::generate('x', 'auto', null, 25000, $fn);
    assert_true(strpos($rec->calls[0]['body'], 'name="variant"') === false, 'поле variant не должно отправляться при auto');
});

test('без ключа заголовок Authorization отсутствует', function () {
    [$fn, $rec] = ms_stub([['status' => 200, 'body' => ms_done()]]);
    Mineskin::generate('x', 'auto', null, 25000, $fn);
    assert_true(!isset($rec->calls[0]['headers']['Authorization']));
});

test('202 — опрос до completed', function () {
    [$fn, $rec] = ms_stub([
        ['status' => 202, 'body' => ['job' => ['id' => 'job-9', 'status' => 'waiting']]],
        ['status' => 200, 'body' => ['job' => ['id' => 'job-9', 'status' => 'active']]],
        ['status' => 200, 'body' => ms_done('slim')],
    ]);
    $r = Mineskin::generate('x', 'auto', null, 25000, $fn);
    assert_eq('slim', $r['variant']);
    assert_true(str_ends_with($rec->calls[1]['url'], '/v2/queue/job-9'));
    assert_eq('GET', $rec->calls[1]['method']);
});

test('job failed — generation_failed', function () {
    [$fn] = ms_stub([
        ['status' => 202, 'body' => ['job' => ['id' => 'j', 'status' => 'waiting']]],
        ['status' => 200, 'body' => ['job' => ['id' => 'j', 'status' => 'failed'], 'errors' => [['code' => 'bad', 'message' => 'nope']]]],
    ]);
    assert_throws(fn() => Mineskin::generate('x', 'auto', null, 25000, $fn),
        fn($e) => $e instanceof MineskinError && $e->errorCode === 'generation_failed');
});

test('429 — отдельный код mineskin_rate_limited', function () {
    [$fn] = ms_stub([['status' => 429, 'body' => ['errors' => [['code' => 'rate_limit']]]]]);
    assert_throws(fn() => Mineskin::generate('x', 'auto', null, 25000, $fn),
        fn($e) => $e instanceof MineskinError && $e->errorCode === 'mineskin_rate_limited' && $e->status === 429);
});

test('5xx — mineskin_unavailable', function () {
    [$fn] = ms_stub([['status' => 503, 'body' => []]]);
    assert_throws(fn() => Mineskin::generate('x', 'auto', null, 25000, $fn),
        fn($e) => $e instanceof MineskinError && $e->errorCode === 'mineskin_unavailable');
});

test('сеть недоступна — mineskin_unavailable', function () {
    [$fn] = ms_stub([['error' => 'connection refused']]);
    assert_throws(fn() => Mineskin::generate('x', 'auto', null, 25000, $fn),
        fn($e) => $e instanceof MineskinError && $e->errorCode === 'mineskin_unavailable');
});

test('чужой домен в ответе наружу не уходит', function () {
    $evil = [
        'https://evil.example/texture/aaaa',
        'http://textures.minecraft.net/texture/' . str_repeat('a', 48),
        'https://textures.minecraft.net.evil.com/texture/' . str_repeat('a', 48),
        'https://textures.minecraft.net/texture/../../etc/passwd',
    ];
    foreach ($evil as $url) {
        [$fn] = ms_stub([['status' => 200, 'body' => ms_done('classic', $url)]]);
        assert_throws(fn() => Mineskin::generate('x', 'auto', null, 25000, $fn),
            fn($e) => $e instanceof MineskinError && $e->errorCode === 'internal',
            "должен быть отклонён: $url");
    }
});

test('регулярка URL текстуры', function () {
    assert_true((bool) preg_match(Mineskin::TEXTURE_URL_RE, 'https://textures.minecraft.net/texture/' . str_repeat('a', 32)));
    assert_true((bool) preg_match(Mineskin::TEXTURE_URL_RE, 'https://textures.minecraft.net/texture/' . str_repeat('f', 64)));
    assert_true(!preg_match(Mineskin::TEXTURE_URL_RE, 'https://textures.minecraft.net/texture/' . str_repeat('a', 31)));
    assert_true(!preg_match(Mineskin::TEXTURE_URL_RE, 'https://textures.minecraft.net/texture/ZZZZ' . str_repeat('a', 32)));
});
