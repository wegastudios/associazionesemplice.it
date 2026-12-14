<?php

declare(strict_types=1);

namespace App\Modules\Sito\Generator;

/** Numero per i collegamenti wa.me dal telefono della segreteria (come il plugin: senza prefisso si assume l'Italia). */
final class WhatsappNumber
{
    public static function from(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        $digits = (string) preg_replace('/\D+/', '', $raw);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (! str_starts_with($raw, '+') && ! (str_starts_with($digits, '39') && strlen($digits) >= 11)) {
            $digits = $digits === '' ? '' : '39'.$digits;
        }

        return preg_match('/^\d{8,15}$/', $digits) === 1 ? $digits : null;
    }
}
