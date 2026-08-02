<?php
/** Конструктор PNG-файлов для тестов: собирает файл из произвольных чанков. */

const PNG_MAGIC = "\x89\x50\x4e\x47\x0d\x0a\x1a\x0a";

function png_chunk(string $type, string $data, bool $breakCrc = false): string
{
    $len = pack('N', strlen($data));
    $typeAndData = $type . $data;
    $crcValue = crc32($typeAndData) & 0xffffffff;
    if ($breakCrc) $crcValue = ($crcValue ^ 0xffffffff) & 0xffffffff;
    return $len . $typeAndData . pack('N', $crcValue);
}

function png_ihdr(int $width, int $height, int $bitDepth = 8, int $colorType = 6, int $compression = 0, int $filter = 0, int $interlace = 0): string
{
    $d = pack('N', $width) . pack('N', $height) . chr($bitDepth) . chr($colorType) . chr($compression) . chr($filter) . chr($interlace);
    return png_chunk('IHDR', $d);
}

function png_idat(int $width, int $height, int $channels = 4): string
{
    $rowLen = 1 + $width * $channels;
    $raw = str_repeat("\0" . str_repeat("\x7a", $width * $channels), $height);
    return png_chunk('IDAT', gzcompress($raw));
}

function png_iend(): string
{
    return png_chunk('IEND', '');
}

/** Обычный валидный скин. */
function make_png(int $width = 64, int $height = 64, int $colorType = 6, int $bitDepth = 8): string
{
    $channels = $colorType === 2 ? 3 : 4;
    return PNG_MAGIC . png_ihdr($width, $height, $bitDepth, $colorType) . png_idat($width, $height, $channels) . png_iend();
}

/** Скин с текстовым чанком — санитизация обязана его выбросить. */
function make_png_with_text(int $width = 64, int $height = 64): string
{
    $text = png_chunk('tEXt', "Comment\0secret-payload-should-not-survive");
    $exif = png_chunk('eXIf', "II*\0deadbeef");
    return PNG_MAGIC . png_ihdr($width, $height) . $text . $exif . png_idat($width, $height) . png_iend();
}

/** Байты, похожие на JPEG, но с именем .png */
function make_jpeg(): string
{
    return "\xff\xd8\xff\xe0\x00\x10\x4a\x46\x49\x46\x00" . str_repeat("\x41", 300);
}
