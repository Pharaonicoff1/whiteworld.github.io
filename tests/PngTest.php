<?php
/** Порт server/test/png.test.mjs — та же логика, теперь на PHP. */

test('валидный скин 64x64 проходит', function () {
    $r = Png::validateAndSanitize(make_png(64, 64));
    assert_eq(true, $r['ok']);
    assert_eq(64, $r['width']);
    assert_eq(64, $r['height']);
});

test('валидный скин 64x32 проходит', function () {
    $r = Png::validateAndSanitize(make_png(64, 32));
    assert_eq(true, $r['ok']);
    assert_eq(32, $r['height']);
});

test('color type 2 (RGB) допускается', function () {
    $r = Png::validateAndSanitize(make_png(64, 64, 2));
    assert_eq(true, $r['ok']);
});

test('JPEG с расширением .png отбивается по сигнатуре', function () {
    $r = Png::validateAndSanitize(make_jpeg());
    assert_eq(false, $r['ok']);
    assert_eq('not_png', $r['error']);
});

test('128x128 — отказ по разрешению, с указанием реального размера', function () {
    $r = Png::validateAndSanitize(make_png(128, 128));
    assert_eq(false, $r['ok']);
    assert_eq('bad_dimensions', $r['error']);
    assert_eq(128, $r['width']);
    assert_eq(128, $r['height']);
});

test('bit depth 16 — отказ', function () {
    $png = PNG_MAGIC . png_ihdr(64, 64, 16) . png_idat(64, 64) . png_iend();
    assert_eq('bad_png_format', Png::validateAndSanitize($png)['error']);
});

test('grayscale (color type 0) — отказ', function () {
    $png = PNG_MAGIC . png_ihdr(64, 64, 8, 0) . png_idat(64, 64) . png_iend();
    assert_eq('bad_png_format', Png::validateAndSanitize($png)['error']);
});

test('APNG (чанк acTL) — отказ', function () {
    $actl = png_chunk('acTL', str_repeat("\0", 8));
    $png = PNG_MAGIC . png_ihdr(64, 64) . $actl . png_idat(64, 64) . png_iend();
    assert_eq('apng_not_allowed', Png::validateAndSanitize($png)['error']);
});

test('битый CRC — отказ', function () {
    $bad = png_chunk('IDAT', "\x01\x02\x03", true);
    $png = PNG_MAGIC . png_ihdr(64, 64) . $bad . png_iend();
    assert_eq('corrupt_png', Png::validateAndSanitize($png)['error']);
});

test('обрезанный файл — отказ', function () {
    $png = substr(make_png(64, 64), 0, 40);
    assert_eq(false, Png::validateAndSanitize($png)['ok']);
});

test('без IDAT — отказ', function () {
    $png = PNG_MAGIC . png_ihdr(64, 64) . png_iend();
    assert_eq('corrupt_png', Png::validateAndSanitize($png)['error']);
});

test('данные после IEND отбрасываются', function () {
    $png = make_png(64, 64) . 'ЗЛОВРЕДНЫЙ ХВОСТ ПОСЛЕ IEND';
    $r = Png::validateAndSanitize($png);
    assert_eq(true, $r['ok']);
    assert_true(strpos($r['sanitized'], 'ХВОСТ') === false, 'хвост не должен попасть в результат');
});

test('санитизация выбрасывает tEXt и eXIf — побайтовая проверка', function () {
    $src = make_png_with_text();
    assert_true(strpos($src, 'tEXt') !== false, 'исходник должен содержать tEXt');
    assert_true(strpos($src, 'secret-payload-should-not-survive') !== false);

    $r = Png::validateAndSanitize($src);
    assert_eq(true, $r['ok']);

    assert_true(strpos($r['sanitized'], 'tEXt') === false, 'tEXt обязан исчезнуть');
    assert_true(strpos($r['sanitized'], 'eXIf') === false, 'eXIf обязан исчезнуть');
    assert_true(strpos($r['sanitized'], 'secret-payload-should-not-survive') === false,
        'полезная нагрузка не должна пережить санитизацию');
});

test('результат санитизации сам проходит валидацию повторно', function () {
    $r1 = Png::validateAndSanitize(make_png_with_text());
    $r2 = Png::validateAndSanitize($r1['sanitized']);
    assert_eq(true, $r2['ok']);
    assert_eq(64, $r2['width']);
});

test('в результате остаются только критические чанки', function () {
    $r = Png::validateAndSanitize(make_png_with_text());
    $types = [];
    $o = 8;
    $s = $r['sanitized'];
    while ($o < strlen($s)) {
        $len = unpack('N', substr($s, $o, 4))[1];
        $types[] = substr($s, $o + 4, 4);
        $o += 12 + $len;
    }
    assert_eq(['IHDR', 'IDAT', 'IEND'], $types);
});

test('пустой и мусорный ввод не роняет парсер', function () {
    foreach (['', str_repeat("\0", 8), 'nonsense', PNG_MAGIC] as $input) {
        assert_eq(false, Png::validateAndSanitize($input)['ok']);
    }
});
