<?php
/** Порт server/test/pipeline.test.mjs — проверка строгого порядка шагов конвейера. */

function pl_tmp_dir(): string
{
    $dir = sys_get_temp_dir() . '/wwpipeline-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    return $dir;
}

const PL_ORIGIN = 'https://whiteworld.su';
const PL_GOOD_URL_PREFIX = 'https://textures.minecraft.net/texture/';

/** @return array{ctx: array, generateCalls: stdClass, verifyCalls: stdClass} */
function pl_ctx(array $overrides = []): array
{
    $dir = pl_tmp_dir();
    $limiter = new RateLimiter($dir . '/limits.json', $overrides['perIpMax'] ?? 5, 600, 1000, 1000, 3600);
    $logger = new Logger($dir . '/skin.log', 'test-salt');

    $verifyCalls = new stdClass(); $verifyCalls->n = 0;
    $generateCalls = new stdClass(); $generateCalls->n = 0; $generateCalls->lastPng = null; $generateCalls->lastVariant = null;

    $captchaOk = $overrides['captchaOk'] ?? true;
    $generateImpl = $overrides['generateFn'] ?? function ($png, $variant) use ($generateCalls) {
        $generateCalls->n++;
        $generateCalls->lastPng = $png;
        $generateCalls->lastVariant = $variant;
        return ['url' => PL_GOOD_URL_PREFIX . str_repeat('a', 48), 'variant' => 'classic'];
    };

    $ctx = [
        'ip' => $overrides['ip'] ?? '1.2.3.4',
        'origin' => array_key_exists('origin', $overrides) ? $overrides['origin'] : PL_ORIGIN,
        'referer' => $overrides['referer'] ?? '',
        'turnstileToken' => $overrides['token'] ?? 'tok',
        'upload' => array_key_exists('upload', $overrides) ? $overrides['upload'] : ['error' => 0, 'size' => 100, 'bytes' => make_png(64, 64)],
        'variant' => $overrides['variant'] ?? 'auto',
        'allowedOrigin' => PL_ORIGIN,
        'expectedHostname' => 'whiteworld.su',
        'turnstileSecret' => 'secret',
        'mineskinKey' => 'msk_test',
        'limiter' => $limiter,
        'logger' => $logger,
        'verifyFn' => function () use ($verifyCalls, $captchaOk) {
            $verifyCalls->n++;
            return $captchaOk ? ['ok' => true] : ['ok' => false, 'reason' => 'rejected'];
        },
        'generateFn' => $generateImpl,
    ];

    return ['ctx' => $ctx, 'verifyCalls' => $verifyCalls, 'generateCalls' => $generateCalls];
}

test('шаг 1: без Origin — 403, антибот даже не дёргается', function () {
    ['ctx' => $ctx, 'verifyCalls' => $vc, 'generateCalls' => $gc] = pl_ctx(['origin' => null]);
    $r = Pipeline::handle($ctx);
    assert_eq(403, $r['status']);
    assert_eq('bad_origin', $r['body']['error']);
    assert_eq(0, $vc->n, 'проверка токена не должна была запускаться');
    assert_eq(0, $gc->n);
});

test('шаг 1: чужой Origin — 403', function () {
    ['ctx' => $ctx, 'verifyCalls' => $vc] = pl_ctx(['origin' => 'https://evil.example']);
    $r = Pipeline::handle($ctx);
    assert_eq(403, $r['status']);
    assert_eq(0, $vc->n);
});

test('шаг 2: невалидный токен — 403, до MineSkin не доходит', function () {
    ['ctx' => $ctx, 'generateCalls' => $gc] = pl_ctx(['captchaOk' => false]);
    $r = Pipeline::handle($ctx);
    assert_eq(403, $r['status']);
    assert_eq('captcha_failed', $r['body']['error']);
    assert_eq(0, $gc->n);
});

test('шаг 3: превышение лимита — 429, MineSkin не вызывается', function () {
    ['ctx' => $ctx, 'generateCalls' => $gc] = pl_ctx(['perIpMax' => 2]);
    for ($i = 0; $i < 2; $i++) assert_eq(200, Pipeline::handle($ctx)['status']);
    $r = Pipeline::handle($ctx);
    assert_eq(429, $r['status']);
    assert_eq('rate_limited', $r['body']['error']);
    assert_eq(2, $gc->n, 'третий запрос не должен был дойти до MineSkin');
});

test('шаг 5: JPG с расширением .png — 415, MineSkin не вызывается', function () {
    ['ctx' => $ctx, 'generateCalls' => $gc] = pl_ctx(['upload' => ['error' => 0, 'size' => 100, 'bytes' => make_jpeg()]]);
    $r = Pipeline::handle($ctx);
    assert_eq(415, $r['status']);
    assert_eq('not_png', $r['body']['error']);
    assert_eq(0, $gc->n);
});

test('шаг 5: 128x128 — 422 с размерами, MineSkin не вызывается', function () {
    ['ctx' => $ctx, 'generateCalls' => $gc] = pl_ctx(['upload' => ['error' => 0, 'size' => 100, 'bytes' => make_png(128, 128)]]);
    $r = Pipeline::handle($ctx);
    assert_eq(422, $r['status']);
    assert_eq('bad_dimensions', $r['body']['error']);
    assert_eq(128, $r['body']['width']);
    assert_eq(0, $gc->n);
});

test('шаг 6: в MineSkin уходит санитизированный файл без tEXt', function () {
    ['ctx' => $ctx, 'generateCalls' => $gc] = pl_ctx(['upload' => ['error' => 0, 'size' => 100, 'bytes' => make_png_with_text()]]);
    $r = Pipeline::handle($ctx);
    assert_eq(200, $r['status']);
    assert_true($gc->lastPng !== null, 'файл должен был уйти в MineSkin');
    assert_true(strpos($gc->lastPng, 'tEXt') === false, 'tEXt не должен уехать в апстрим');
    assert_true(strpos($gc->lastPng, 'secret-payload-should-not-survive') === false);
});

test('успех: команда собрана с кавычками вокруг ссылки', function () {
    ['ctx' => $ctx] = pl_ctx();
    $r = Pipeline::handle($ctx);
    assert_eq(200, $r['status']);
    assert_eq(true, $r['body']['ok']);
    assert_true((bool) preg_match('#^https://textures\.minecraft\.net/texture/[0-9a-f]+$#', $r['body']['url']));
    assert_eq('/skin url "' . $r['body']['url'] . '" classic', $r['body']['command']);
});

test('variant передаётся в MineSkin как есть', function () {
    ['ctx' => $ctx, 'generateCalls' => $gc] = pl_ctx(['variant' => 'slim']);
    Pipeline::handle($ctx);
    assert_eq('slim', $gc->lastVariant);
});

test('нет файла — 400', function () {
    ['ctx' => $ctx] = pl_ctx(['upload' => null]);
    $r = Pipeline::handle($ctx);
    assert_eq(400, $r['status']);
    assert_eq('no_file', $r['body']['error']);
});

test('ошибка MineSkin не протекает наружу', function () {
    ['ctx' => $ctx] = pl_ctx([
        'generateFn' => function () {
            throw new MineskinError('mineskin_unavailable', 502);
        },
    ]);
    $r = Pipeline::handle($ctx);
    assert_eq(502, $r['status']);
    assert_eq('mineskin_unavailable', $r['body']['error']);
    $text = json_encode($r['body']);
    assert_true(strpos($text, 'msk_') === false);
});
