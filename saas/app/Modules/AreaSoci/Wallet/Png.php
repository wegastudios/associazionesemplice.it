<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Wallet;

/** PNG a tinta unita per le icone del pass (nessuna libreria di immagini). */
final class Png
{
    /** @return array{int, int, int} */
    public static function rgb(string $hex): array
    {
        if (preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $hex, $m) !== 1) {
            return [31, 78, 121];
        }

        return [(int) hexdec($m[1]), (int) hexdec($m[2]), (int) hexdec($m[3])];
    }

    /** @param  array{int, int, int}  $rgb */
    public static function isLight(array $rgb): bool
    {
        return (0.299 * $rgb[0] + 0.587 * $rgb[1] + 0.114 * $rgb[2]) > 160;
    }

    public static function solid(int $w, int $h, int $r, int $g, int $b): string
    {
        $row = "\0".str_repeat(chr($r).chr($g).chr($b), $w);
        $raw = gzcompress(str_repeat($row, $h)) ?: '';

        return "\x89PNG\r\n\x1a\n".self::chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0)).self::chunk('IDAT', $raw).self::chunk('IEND', '');
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }
}
