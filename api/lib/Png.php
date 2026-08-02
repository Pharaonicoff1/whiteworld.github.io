<?php
/**
 * Разбор, валидация и санитизация PNG — без единой зависимости.
 *
 * Принципиально: пиксельные данные НЕ декодируются. Мы ходим только по
 * структуре чанков. Это снимает целый класс рисков — zip-бомбы и уязвимости
 * в декодерах изображений, — потому что распаковкой IDAT мы не занимаемся.
 *
 * Формат PNG: 8-байтовая сигнатура, далее чанки
 *   [длина: 4 BE][тип: 4][данные: длина][CRC32: 4 BE]
 * CRC считается по типу + данным. Встроенная функция PHP crc32() даёт
 * ровно тот алгоритм, что нужен PNG (проверено: crc32("IEND") === 0xae426082).
 */

if (!defined('SKIN_APP')) { http_response_code(403); exit; }

final class Png
{
    private const MAGIC = "\x89\x50\x4e\x47\x0d\x0a\x1a\x0a";

    /**
     * Чанки, которые переживают санитизацию. Всё остальное выбрасывается.
     *
     * tRNS хранит прозрачность для палитровых и одноканальных PNG — там, где
     * альфа-канала в пикселях нет вовсе. Выбросить его значило бы молча
     * залить непрозрачным цветом второй слой скина (шапку и куртку).
     */
    private const KEEP = ['IHDR' => true, 'PLTE' => true, 'tRNS' => true, 'IDAT' => true, 'IEND' => true];

    private const ALLOWED_SIZES = [[64, 64], [64, 32]];

    /**
     * Допустимые глубины цвета для каждого типа — таблица из спецификации PNG.
     *
     * Это не наше ограничение, а перечень того, что вообще бывает: 0 —
     * оттенки серого, 2 — RGB, 3 — палитра, 4 — серый с альфой, 6 — RGBA.
     * Сочетания вне таблицы означают битый или поддельный заголовок.
     */
    private const BIT_DEPTHS = [
        0 => [1, 2, 4, 8, 16],
        2 => [8, 16],
        3 => [1, 2, 4, 8],
        4 => [8, 16],
        6 => [8, 16],
    ];

    /** Верхняя граница длины чанка по спецификации PNG. */
    private const MAX_CHUNK = 0x7fffffff;

    /**
     * @return array{ok:true,width:int,height:int,sanitized:string}
     *       | array{ok:false,error:string,width?:int,height?:int}
     */
    public static function validateAndSanitize(string $buf): array
    {
        $len = strlen($buf);
        if ($len < strlen(self::MAGIC) + 12) return ['ok' => false, 'error' => 'not_png'];

        // 1. сигнатура — не верим ни Content-Type, ни расширению
        if (substr($buf, 0, 8) !== self::MAGIC) return ['ok' => false, 'error' => 'not_png'];

        $offset = 8;
        $ihdr = null;
        $kept = [];
        $sawIdat = false;
        $sawIend = false;
        $sawPlte = false;

        while ($offset < $len) {
            // хвост короче заголовка чанка — файл обрезан
            if ($offset + 8 > $len) return ['ok' => false, 'error' => 'corrupt_png'];

            $length = self::readUInt32BE($buf, $offset);
            if ($length > self::MAX_CHUNK || $length < 0) return ['ok' => false, 'error' => 'corrupt_png'];

            $dataStart = $offset + 8;
            $crcStart = $dataStart + $length;
            if ($crcStart + 4 > $len) return ['ok' => false, 'error' => 'corrupt_png'];

            $type = substr($buf, $offset + 4, 4);
            if (!preg_match('/^[a-zA-Z]{4}$/', $type)) return ['ok' => false, 'error' => 'corrupt_png'];

            // CRC считается по типу + данным
            $expected = self::readUInt32BE($buf, $crcStart);
            $typeAndData = substr($buf, $offset + 4, 4 + $length);
            if ((crc32($typeAndData) & 0xffffffff) !== $expected) {
                return ['ok' => false, 'error' => 'corrupt_png'];
            }

            $data = substr($buf, $dataStart, $length);

            // APNG — анимация нам не нужна и это лишний вектор
            if ($type === 'acTL') return ['ok' => false, 'error' => 'apng_not_allowed'];

            if ($type === 'IHDR') {
                if ($ihdr !== null || count($kept)) return ['ok' => false, 'error' => 'corrupt_png'];
                if ($length !== 13) return ['ok' => false, 'error' => 'corrupt_png'];

                $width = self::readUInt32BE($data, 0);
                $height = self::readUInt32BE($data, 4);
                $bitDepth = ord($data[8]);
                $colorType = ord($data[9]);
                $compression = ord($data[10]);
                $filter = ord($data[11]);

                $allowed = false;
                foreach (self::ALLOWED_SIZES as [$w, $h]) {
                    if ($width === $w && $height === $h) { $allowed = true; break; }
                }
                if (!$allowed) {
                    return ['ok' => false, 'error' => 'bad_dimensions', 'width' => $width, 'height' => $height];
                }
                // Принимаем любой PNG, который вообще существует по
                // спецификации: серый, палитровый, 16-битный. Сужать этот
                // список незачем — пиксели мы не разбираем, а лишний отказ
                // просто заворачивает нормальный скин.
                if (!isset(self::BIT_DEPTHS[$colorType])
                    || !in_array($bitDepth, self::BIT_DEPTHS[$colorType], true)) {
                    return ['ok' => false, 'error' => 'bad_png_format'];
                }
                // единственные легальные значения по спецификации
                if ($compression !== 0 || $filter !== 0) return ['ok' => false, 'error' => 'corrupt_png'];

                $ihdr = ['width' => $width, 'height' => $height, 'colorType' => $colorType];
            } elseif ($ihdr === null) {
                return ['ok' => false, 'error' => 'corrupt_png']; // до IHDR не должно быть ничего
            }

            if ($type === 'IDAT') $sawIdat = true;
            if ($type === 'PLTE') $sawPlte = true;

            if (isset(self::KEEP[$type])) {
                $kept[] = substr($buf, $offset, $crcStart + 4 - $offset);
            }

            $offset = $crcStart + 4;

            if ($type === 'IEND') {
                $sawIend = true;
                break; // всё, что после IEND, отбрасываем
            }
        }

        if ($ihdr === null || !$sawIdat || !$sawIend) return ['ok' => false, 'error' => 'corrupt_png'];

        // У палитрового PNG палитра обязательна: без неё файл нечем рисовать
        if ($ihdr['colorType'] === 3 && !$sawPlte) return ['ok' => false, 'error' => 'corrupt_png'];

        return [
            'ok' => true,
            'width' => $ihdr['width'],
            'height' => $ihdr['height'],
            'sanitized' => self::MAGIC . implode('', $kept),
        ];
    }

    /** Быстрая проверка сигнатуры — до любой другой работы. */
    public static function hasMagic(string $buf): bool
    {
        return strlen($buf) >= 8 && substr($buf, 0, 8) === self::MAGIC;
    }

    private static function readUInt32BE(string $buf, int $offset): int
    {
        $unpacked = unpack('N', substr($buf, $offset, 4));
        return $unpacked[1];
    }
}
