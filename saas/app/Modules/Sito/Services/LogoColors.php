<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

/**
 * I colori principali di un logo, da proporre come colore del sito: si riduce il logo a pochi pixel, si raggruppano i colori
 * simili e si tengono i più frequenti, lasciando fuori trasparenze, bianchi, neri e grigi (sfondi e contorni, non marchio).
 */
final class LogoColors
{
    private const SIDE = 48;

    /**
     * @return list<string> fino a cinque colori «#rrggbb», dal più presente
     */
    public static function from(string $bytes, int $max = 5): array
    {
        if (! function_exists('imagecreatefromstring')) {
            return [];
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return [];
        }
        $small = imagescale($src, self::SIDE, self::SIDE);
        if ($small === false) {
            return [];
        }
        $buckets = [];
        for ($x = 0; $x < self::SIDE; $x++) {
            for ($y = 0; $y < self::SIDE; $y++) {
                $c = imagecolorat($small, $x, $y);
                if ((($c >> 24) & 0x7F) > 60) {
                    continue;
                }
                $r = ($c >> 16) & 0xFF;
                $g = ($c >> 8) & 0xFF;
                $b = $c & 0xFF;
                if (max($r, $g, $b) - min($r, $g, $b) < 40 || max($r, $g, $b) < 40 || min($r, $g, $b) > 225) {
                    continue;
                }
                $key = (($r >> 5) << 6) | (($g >> 5) << 3) | ($b >> 5);
                $buckets[$key] ??= ['n' => 0, 'r' => 0, 'g' => 0, 'b' => 0];
                $buckets[$key]['n']++;
                $buckets[$key]['r'] += $r;
                $buckets[$key]['g'] += $g;
                $buckets[$key]['b'] += $b;
            }
        }
        uasort($buckets, static fn (array $a, array $b): int => $b['n'] <=> $a['n']);
        $out = [];
        foreach ($buckets as $bucket) {
            $hex = sprintf('#%02x%02x%02x', intdiv($bucket['r'], $bucket['n']), intdiv($bucket['g'], $bucket['n']), intdiv($bucket['b'], $bucket['n']));
            if (self::far($hex, $out)) {
                $out[] = $hex;
            }
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    /** @param  list<string>  $taken */
    private static function far(string $hex, array $taken): bool
    {
        foreach ($taken as $other) {
            $d = 0;
            foreach ([1, 3, 5] as $i) {
                $d += abs((int) hexdec(substr($hex, $i, 2)) - (int) hexdec(substr($other, $i, 2)));
            }
            if ($d < 90) {
                return false;
            }
        }

        return true;
    }
}
