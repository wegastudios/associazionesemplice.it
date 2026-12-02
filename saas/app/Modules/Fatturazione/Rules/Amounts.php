<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Rules;

/** Aritmetica sugli interi: niente float, arrotondamento al centesimo «per eccesso da 0,5». */
final class Amounts
{
    /** Divide arrotondando al più vicino (metà lontano da zero). */
    public static function roundDiv(int $numerator, int $denominator): int
    {
        $sign = $numerator < 0 ? -1 : 1;

        return $sign * intdiv(2 * abs($numerator) + $denominator, 2 * $denominator);
    }

    /** «12.50» da 1250; con punto, due decimali, come vuole lo schema. */
    public static function format(int $cents): string
    {
        $abs = abs($cents);

        return sprintf('%s%d.%02d', $cents < 0 ? '-' : '', intdiv($abs, 100), $abs % 100);
    }

    /** «1.000» da 1000 millesimi. */
    public static function formatMilli(int $milli): string
    {
        $abs = abs($milli);

        return sprintf('%s%d.%03d', $milli < 0 ? '-' : '', intdiv($abs, 1000), $abs % 1000);
    }
}
