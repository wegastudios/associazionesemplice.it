<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Rules;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Calendari iCalendar (RFC 5545), leggibili da Google Calendar, Apple Calendar, Outlook. Stesse regole di Ics del plugin:
 * testo con escape, righe di al massimo 75 byte (senza spezzare i caratteri UTF-8), orari in UTC, 120 minuti se manca la fine.
 */
final class Ics
{
    public const DEFAULT_MINUTES = 120;

    public static function escape(string $s): string
    {
        $s = str_replace(['\\', ';', ','], ['\\\\', '\;', '\,'], $s);

        return str_replace(["\r\n", "\n", "\r"], '\n', $s);
    }

    public static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = '';
        $chunk = '';
        $limit = 75;
        foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            if (strlen($chunk) + strlen($ch) > $limit) {
                $out .= $chunk."\r\n ";
                $chunk = '';
                $limit = 74;
            }
            $chunk .= $ch;
        }

        return $out.$chunk;
    }

    /**
     * @param  array{uid: string, summary: string, date: string, end_date?: string|null, start?: string|null, end?: string|null, location?: string|null, description?: string|null}  $e
     * @param  string  $now  data e ora UTC di generazione (Ymd\THis\Z)
     */
    public static function event(array $e, string $tz, string $now): string
    {
        $zone = new DateTimeZone($tz);
        $lines = ['BEGIN:VEVENT', 'UID:'.$e['uid'], 'DTSTAMP:'.$now];
        $endDate = $e['end_date'] ?? null;
        if (($e['start'] ?? null) !== null && $e['start'] !== '') {
            $start = new DateTimeImmutable($e['date'].' '.$e['start'], $zone);
            $last = $endDate !== null && $endDate !== '' ? $endDate : $e['date'];
            $end = match (true) {
                ($e['end'] ?? null) !== null && $e['end'] !== '' => new DateTimeImmutable($last.' '.$e['end'], $zone),
                $endDate !== null && $endDate !== '' => new DateTimeImmutable($last.' 23:59', $zone),
                default => $start->modify('+'.self::DEFAULT_MINUTES.' minutes'),
            };
            if ($end <= $start) {
                $end = $start->modify('+'.self::DEFAULT_MINUTES.' minutes');
            }
            $utc = new DateTimeZone('UTC');
            $lines[] = 'DTSTART:'.$start->setTimezone($utc)->format('Ymd\THis\Z');
            $lines[] = 'DTEND:'.$end->setTimezone($utc)->format('Ymd\THis\Z');
        } else {
            $lines[] = 'DTSTART;VALUE=DATE:'.(new DateTimeImmutable($e['date']))->format('Ymd');
            $lines[] = 'DTEND;VALUE=DATE:'.(new DateTimeImmutable($endDate !== null && $endDate !== '' ? $endDate : $e['date']))->modify('+1 day')->format('Ymd');
        }
        $lines[] = 'SUMMARY:'.self::escape($e['summary']);
        if (($e['location'] ?? null) !== null && $e['location'] !== '') {
            $lines[] = 'LOCATION:'.self::escape($e['location']);
        }
        if (($e['description'] ?? null) !== null && $e['description'] !== '') {
            $lines[] = 'DESCRIPTION:'.self::escape($e['description']);
        }
        $lines[] = 'END:VEVENT';

        return implode("\r\n", array_map(self::fold(...), $lines))."\r\n";
    }

    /** @param  list<array{uid: string, summary: string, date: string, end_date?: string|null, start?: string|null, end?: string|null, location?: string|null, description?: string|null}>  $events */
    public static function calendar(string $name, array $events, string $tz, string $now): string
    {
        $out = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Associazione Semplice//Calendario//IT\r\nCALSCALE:GREGORIAN\r\nMETHOD:PUBLISH\r\n"
            .self::fold('X-WR-CALNAME:'.self::escape($name))."\r\nX-WR-TIMEZONE:".$tz."\r\n";
        foreach ($events as $e) {
            $out .= self::event($e, $tz, $now);
        }

        return $out."END:VCALENDAR\r\n";
    }
}
