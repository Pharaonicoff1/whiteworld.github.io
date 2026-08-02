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

test('16 бит на канал допускается', function () {
    $png = PNG_MAGIC . png_ihdr(64, 64, 16) . png_idat(64, 64) . png_iend();
    assert_eq(true, Png::validateAndSanitize($png)['ok']);
});

test('grayscale (color type 0) допускается, в том числе 1-битный', function () {
    foreach ([1, 2, 4, 8, 16] as $depth) {
        $png = PNG_MAGIC . png_ihdr(64, 64, $depth, 0) . png_idat(64, 64) . png_iend();
        assert_eq(true, Png::validateAndSanitize($png)['ok'], "глубина $depth");
    }
});

test('grayscale с альфой (color type 4) допускается', function () {
    $png = PNG_MAGIC . png_ihdr(64, 64, 8, 4) . png_idat(64, 64) . png_iend();
    assert_eq(true, Png::validateAndSanitize($png)['ok']);
});

test('палитровый PNG (color type 3) допускается вместе с палитрой', function () {
    $png = PNG_MAGIC . png_ihdr(64, 64, 8, 3) . png_chunk('PLTE', str_repeat("\x10\x20\x30", 4))
        . png_idat(64, 64) . png_iend();
    assert_eq(true, Png::validateAndSanitize($png)['ok']);
});

test('палитровый PNG без PLTE — отказ, рисовать его нечем', function () {
    $png = PNG_MAGIC . png_ihdr(64, 64, 8, 3) . png_idat(64, 64) . png_iend();
    assert_eq('corrupt_png', Png::validateAndSanitize($png)['error']);
});

test('tRNS переживает санитизацию — иначе пропадёт прозрачность', function () {
    $trns = png_chunk('tRNS', "\x00\xff\x80\x40");
    $png = PNG_MAGIC . png_ihdr(64, 64, 8, 3) . png_chunk('PLTE', str_repeat("\x10\x20\x30", 4))
        . $trns . png_idat(64, 64) . png_iend();
    $r = Png::validateAndSanitize($png);
    assert_eq(true, $r['ok']);
    assert_true(strpos($r['sanitized'], 'tRNS') !== false, 'tRNS обязан остаться');
});

test('несуществующее сочетание глубины и типа — отказ', function () {
    // 16 бит с палитрой и color type 5 спецификацией не предусмотрены
    foreach ([[16, 3], [8, 5], [3, 6], [0, 6]] as [$depth, $type]) {
        $png = PNG_MAGIC . png_ihdr(64, 64, $depth, $type) . png_idat(64, 64) . png_iend();
        assert_eq('bad_png_format', Png::validateAndSanitize($png)['error'], "$depth/$type");
    }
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
