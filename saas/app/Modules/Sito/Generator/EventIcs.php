<?php

declare(strict_types=1);

namespace App\Modules\Sito\Generator;

use App\Modules\Sito\Contracts\PublicEvent;

/** Il file .ics di un evento, da aggiungere al proprio calendario. Orari «locali» come quelli scritti sul sito. */
final class EventIcs
{
    public static function from(PublicEvent $e, string $organizer): string
    {
        $lines = [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Associazione Semplice//Sito//IT', 'BEGIN:VEVENT',
            'UID:'.$e->id.'@associazionesemplice', 'DTSTAMP:'.self::stamp($e->updatedAt).'Z', 'DTSTART:'.self::stamp($e->startsAt),
        ];
        if ($e->endsAt !== null) {
            $lines[] = 'DTEND:'.self::stamp($e->endsAt);
        }
        $lines[] = 'SUMMARY:'.self::text($e->name);
        if ($e->place !== null && $e->place !== '') {
            $lines[] = 'LOCATION:'.self::text($e->place);
        }
        $lines[] = 'DESCRIPTION:'.self::text(trim($e->description."\n".$organizer));
        array_push($lines, 'END:VEVENT', 'END:VCALENDAR');

        return implode("\r\n", array_map(self::fold(...), $lines))."\r\n";
    }

    /** «Y-m-d H:i[:s]» → «YYYYMMDDTHHMMSS». */
    private static function stamp(string $value): string
    {
        $digits = str_pad(substr((string) preg_replace('/\D+/', '', $value), 0, 14), 14, '0');

        return substr($digits, 0, 8).'T'.substr($digits, 8, 6);
    }

    private static function text(string $value): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\;', '\\,', '\\n', '\\n', ''], $value);
    }

    /** Righe di al massimo 75 byte, senza spezzare un carattere. */
    private static function fold(string $line): string
    {
        $out = [];
        while (strlen($line) > 73) {
            $head = mb_strcut($line, 0, 73, 'UTF-8');
            $out[] = $head;
            $line = substr($line, strlen($head));
        }
        $out[] = $line;

        return implode("\r\n ", $out);
    }
}
