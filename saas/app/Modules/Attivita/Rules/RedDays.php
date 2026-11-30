<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Rules;

use App\Modules\Attivita\Contracts\ActivityError;
use DateTimeImmutable;

/**
 * Giorni senza lezione (dal plugin, RedDays, passo C3): festività nazionali calcolate (nessun servizio esterno), festa del
 * patrono e chiusure dell'associazione. Valgono solo per i corsi che lo scelgono, dal giorno in cui lo scelgono, e solo per
 * le lezioni settimanali. Anche patrono e chiusure valgono da quando si salvano: le date passate non cambiano.
 *
 * @phpstan-type Closure array{from: string, to: string, note: string}
 * @phpstan-type HistoryRow array{since: string, patron: string, closures: string}
 */
final class RedDays
{
    public const MAX_CLOSURES = 60;

    public const MAX_DAYS = 400;

    /** Feste a data fissa (legge 27 maggio 1949, n. 260, e successive; il 4 ottobre dal 2026: legge 8 ottobre 2025, n. 151). */
    private const FIXED = [
        '01-01' => 'Capodanno', '01-06' => 'Epifania', '04-25' => 'Liberazione', '05-01' => 'Festa del lavoro', '06-02' => 'Festa della Repubblica',
        '08-15' => 'Ferragosto', '11-01' => 'Ognissanti', '12-08' => 'Immacolata', '12-25' => 'Natale', '12-26' => 'Santo Stefano',
    ];

    /** La domenica di Pasqua (calendario gregoriano). */
    public static function easter(int $year): string
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $n = $h + $l - 7 * $m + 114;

        return sprintf('%04d-%02d-%02d', $year, intdiv($n, 31), $n % 31 + 1);
    }

    /**
     * Le festività nazionali di un anno.
     *
     * @return array<string, string> data => nome
     */
    public static function national(int $year): array
    {
        $out = [];
        foreach (self::FIXED as $md => $label) {
            $out[$year.'-'.$md] = $label;
        }
        if ($year >= 2026) {
            $out[$year.'-10-04'] = 'San Francesco d\'Assisi';
        }
        $easter = new DateTimeImmutable(self::easter($year));
        $out[$easter->format('Y-m-d')] = 'Pasqua';
        $out[$easter->modify('+1 day')->format('Y-m-d')] = 'Lunedì dell\'Angelo';
        ksort($out);

        return $out;
    }

    /** «29/6» → «06-29»; vuoto se non c'è. @throws ActivityError */
    public static function cleanPatron(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        if (preg_match('/^(\d{2})-(\d{2})$/', $text, $m) === 1 && checkdate((int) $m[1], (int) $m[2], 2024)) {
            return $text;
        }
        if (preg_match('#^(\d{1,2})[/.](\d{1,2})$#', $text, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[1], 2024)) {
            throw new ActivityError('Festa del patrono: scrivi giorno e mese, ad esempio 29/06.');
        }

        return sprintf('%02d-%02d', (int) $m[2], (int) $m[1]);
    }

    /** «06-29» → «29/06» per il modulo. */
    public static function patronText(string $patron): string
    {
        return preg_match('/^(\d{2})-(\d{2})$/', $patron, $m) === 1 ? $m[2].'/'.$m[1] : '';
    }

    /**
     * Chiusure dal testo, una per riga: «24/12/2026 - 06/01/2027 Vacanze di Natale» oppure «14/08/2026 Ponte».
     *
     * @return list<Closure>
     *
     * @throws ActivityError
     */
    public static function parseClosures(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = 'Chiusure, riga '.($n + 1).': ';
            if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})(?:\s*[-–]\s*(\d{1,2})/(\d{1,2})/(\d{4}))?(?:\s+(.*))?$#u', $line, $m) !== 1) {
                throw new ActivityError($row.'scrivi ad esempio «24/12/2026 - 06/01/2027 Vacanze di Natale».');
            }
            $ok = checkdate((int) $m[2], (int) $m[1], (int) $m[3]);
            $f = sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
            $t = $f;
            if (($m[6] ?? '') !== '') {
                $ok = $ok && checkdate((int) $m[5], (int) $m[4], (int) $m[6]);
                $t = sprintf('%04d-%02d-%02d', (int) $m[6], (int) $m[5], (int) $m[4]);
            }
            if (! $ok || $t < $f) {
                throw new ActivityError($row.'le date non sono valide.');
            }
            if ((int) (new DateTimeImmutable($f))->diff(new DateTimeImmutable($t))->days > self::MAX_DAYS) {
                throw new ActivityError($row.'il periodo è troppo lungo.');
            }
            $out[] = ['from' => $f, 'to' => $t, 'note' => mb_substr(trim(str_replace(['<', '>'], '', $m[7] ?? '')), 0, 80)];
        }
        if (count($out) > self::MAX_CLOSURES) {
            throw new ActivityError('Al massimo '.self::MAX_CLOSURES.' chiusure: togli quelle passate.');
        }

        return $out;
    }

    /**
     * I giorni senza lezione tra due date.
     *
     * @param  string  $patron  «MM-GG» o vuoto
     * @param  list<Closure>  $closures
     * @return array<string, string> data => motivo
     */
    public static function between(string $from, string $to, string $patron, array $closures): array
    {
        $out = [];
        if ($from > $to) {
            return $out;
        }
        foreach ($closures as $c) {
            $d = new DateTimeImmutable(max($from, $c['from']));
            $end = min($to, $c['to']);
            while ($d->format('Y-m-d') <= $end) {
                $out[$d->format('Y-m-d')] = $c['note'] !== '' ? $c['note'] : 'Chiusura';
                $d = $d->modify('+1 day');
            }
        }
        for ($y = (int) substr($from, 0, 4); $y <= (int) substr($to, 0, 4); $y++) {
            if ($patron !== '' && checkdate((int) substr($patron, 0, 2), (int) substr($patron, 3, 2), $y)) {
                $out[$y.'-'.$patron] = 'Festa del patrono';
            }
            $out = self::national($y) + $out;
        }
        foreach (array_keys($out) as $d) {
            if ($d < $from || $d > $to) {
                unset($out[$d]);
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Come between(), ma ogni giorno segue patrono e chiusure in vigore quel giorno: cambiarli oggi non tocca le date passate.
     *
     * @param  list<HistoryRow>  $history  dalla più vecchia; prima della prima: nessun patrono e nessuna chiusura
     * @return array<string, string> data => motivo
     */
    public static function betweenHistory(string $from, string $to, array $history): array
    {
        $out = [];
        $rows = [['since' => '0000-01-01', 'patron' => '', 'closures' => ''], ...$history];
        foreach ($rows as $i => $r) {
            $end = isset($rows[$i + 1]) ? (new DateTimeImmutable($rows[$i + 1]['since']))->modify('-1 day')->format('Y-m-d') : $to;
            $lo = max($from, $r['since']);
            $hi = min($to, $end);
            if ($lo > $hi) {
                continue;
            }
            try {
                $c = self::parseClosures($r['closures']);
            } catch (ActivityError) {
                $c = [];
            }
            $out += self::between($lo, $hi, $r['patron'], $c);
        }
        ksort($out);

        return $out;
    }

    /**
     * La storia dopo aver salvato patrono e chiusure oggi.
     *
     * @param  list<HistoryRow>  $history
     * @return list<HistoryRow>
     */
    public static function historyAfter(array $history, string $patron, string $closures, string $today): array
    {
        $history = array_values(array_filter($history, static fn (array $r): bool => $r['since'] < $today));
        $last = $history !== [] ? $history[count($history) - 1] : ['since' => '', 'patron' => '', 'closures' => ''];
        if ($last['patron'] !== $patron || $last['closures'] !== $closures) {
            $history[] = ['since' => $today, 'patron' => $patron, 'closures' => $closures];
        }

        return $history;
    }

    /** @return list<HistoryRow> */
    public static function decodeHistory(mixed $json): array
    {
        $list = is_string($json) ? json_decode($json, true) : $json;
        $out = [];
        foreach (is_array($list) ? $list : [] as $r) {
            if (is_array($r) && is_string($r['since'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $r['since']) === 1) {
                $out[] = ['since' => $r['since'], 'patron' => is_string($r['patron'] ?? null) ? $r['patron'] : '', 'closures' => is_string($r['closures'] ?? null) ? $r['closures'] : ''];
            }
        }

        return $out;
    }

    /** I periodi in cui un corso salta i giorni festivi («dal:al,dal:», al escluso) dopo aver acceso o spento la scelta oggi. */
    public static function periodsAfter(string $periods, bool $on, string $today): string
    {
        $list = [];
        $open = false;
        foreach (array_filter(explode(',', $periods)) as $p) {
            [$f, $t] = array_pad(explode(':', $p, 2), 2, '');
            if ($t === '') {
                if ($on) {
                    $open = true;
                } elseif ($f < $today) {
                    $t = $today;
                } else {
                    continue; // acceso oggi e spento oggi
                }
            } elseif ($on && ! $open && $t === $today) { // spento oggi e riacceso oggi
                $t = '';
                $open = true;
            }
            $list[] = $f.':'.$t;
        }
        if ($on && ! $open) {
            $list[] = $today.':';
        }

        return implode(',', $list);
    }

    /** Quel giorno il corso salta i festivi? */
    public static function inPeriods(string $periods, string $date): bool
    {
        foreach (array_filter(explode(',', $periods)) as $p) {
            [$f, $t] = array_pad(explode(':', $p, 2), 2, '');
            if ($date >= $f && ($t === '' || $date < $t)) {
                return true;
            }
        }

        return false;
    }
}
