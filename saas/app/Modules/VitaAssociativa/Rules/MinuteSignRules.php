<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Rules;

/**
 * Regole del verbale firmato (dal plugin, MinuteSignRules): stato della firma, tipi di file ammessi e lettura della
 * firma digitale PAdES dentro un PDF (nome e data come scritti nel file). La validità legale della firma (catena dei
 * certificati, revoca) NON si controlla: per quella serve un servizio di verifica.
 */
final class MinuteSignRules
{
    public const DIGITAL = 'digital';

    public const HAND = 'hand';

    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png'];

    public const MAX_NAMES = 5;

    public static function label(?string $kind): string
    {
        return match ($kind) {
            self::DIGITAL => 'Firmato digitalmente',
            self::HAND => 'Firmato a mano (scansione)',
            default => 'Da firmare',
        };
    }

    public static function extensionOk(string $ext): bool
    {
        return in_array(strtolower($ext), self::EXTENSIONS, true);
    }

    /**
     * Cerca nel PDF una firma digitale (dizionario /Type /Sig con /ByteRange) e ne legge nomi e date.
     *
     * @return array{signed: bool, names: list<string>, dates: list<string>}
     */
    public static function pades(string $pdf): array
    {
        $signed = preg_match('#/Type\s*/Sig\b#', $pdf) === 1 && preg_match('#/ByteRange\s*\[#', $pdf) === 1;
        $names = [];
        $dates = [];
        if ($signed) {
            if (preg_match_all('#/Name\s*\(((?:\\\\.|[^\\\\)])*)\)#s', $pdf, $m) > 0) {
                foreach ($m[1] as $raw) {
                    $n = self::pdfString($raw);
                    if ($n !== '' && ! in_array($n, $names, true)) {
                        $names[] = $n;
                    }
                }
            }
            if (preg_match_all('#/M\s*\(D:(\d{4})(\d{2})(\d{2})#', $pdf, $d, PREG_SET_ORDER) > 0) {
                foreach ($d as $x) {
                    $ymd = $x[1].'-'.$x[2].'-'.$x[3];
                    if (checkdate((int) $x[2], (int) $x[3], (int) $x[1]) && ! in_array($ymd, $dates, true)) {
                        $dates[] = $ymd;
                    }
                }
            }
        }

        return ['signed' => $signed, 'names' => array_slice($names, 0, self::MAX_NAMES), 'dates' => array_slice($dates, 0, self::MAX_NAMES)];
    }

    /** Digitale solo se è un PDF con una firma; altrimenti è una scansione o una foto del verbale firmato a penna. */
    public static function kindFor(string $ext, bool $pades): string
    {
        return strtolower($ext) === 'pdf' && $pades ? self::DIGITAL : self::HAND;
    }

    /** Testo di una stringa PDF tra parentesi: escape, UTF-16 con BOM, solo caratteri stampabili, al più 120. */
    public static function pdfString(string $raw): string
    {
        $s = (string) preg_replace_callback(
            '#\\\\([nrtbf()\\\\]|[0-7]{1,3})#',
            static fn (array $m): string => match ($m[1]) {
                'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0c", '(' => '(', ')' => ')', '\\' => '\\',
                default => chr((int) octdec($m[1]) & 0xFF),
            },
            $raw,
        );
        if (str_starts_with($s, "\xFE\xFF")) {
            $s = (string) mb_convert_encoding(substr($s, 2), 'UTF-8', 'UTF-16BE');
        } elseif (! mb_check_encoding($s, 'UTF-8')) {
            $s = (string) mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
        }

        return mb_substr(trim((string) preg_replace('/\p{C}+/u', ' ', $s)), 0, 120);
    }
}
