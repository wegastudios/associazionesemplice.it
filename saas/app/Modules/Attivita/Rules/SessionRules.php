<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Rules;

use App\Modules\Attivita\Contracts\ActivityError;
use DateTimeImmutable;

/**
 * Date, lezioni e listini, senza database (da Schedule, Attendance e PriceLists del plugin).
 *
 * @phpstan-type PriceList array{key: string, label: string, cents: int, entries: int}
 */
final class SessionRules
{
    public const MAX_DATES = 120;

    /** Oltre questi giorni una data su più giorni chiede una conferma. */
    public const LONG_DAYS = 7;

    /** Una data non dura più di così. */
    public const MAX_DAYS = 31;

    /**
     * I giorni della settimana $weekday (1 = lunedì … 7 = domenica) tra due date comprese.
     *
     * @return list<string>
     */
    public static function weeklyDates(string $from, string $to, int $weekday): array
    {
        $out = [];
        if ($to < $from || $weekday < 1 || $weekday > 7) {
            return $out;
        }
        $d = new DateTimeImmutable($from);
        $d = $d->modify('+'.(($weekday - (int) $d->format('N') + 7) % 7).' days');
        for (; $d->format('Y-m-d') <= $to; $d = $d->modify('+7 days')) {
            $out[] = $d->format('Y-m-d');
        }

        return $out;
    }

    /**
     * Le lezioni di un corso tra $from e $to: i giorni della settimana del corso, dentro il periodo del corso.
     *
     * @param  list<int>  $weekdays
     * @param  list<array{date: string, action: string, new_date: string|null}>  $exceptions
     * @return list<string> in ordine
     */
    public static function lessonDates(array $weekdays, string $courseFrom, string $courseTo, string $from, string $to, array $exceptions = []): array
    {
        return CourseCalendar::dates($weekdays, $courseFrom, $courseTo, $from, $to, $exceptions);
    }

    /**
     * L'intervallo che una data occupa: dall'ora di inizio a quella di fine; senza orari (o con la sola ora di inizio)
     * occupa il giorno intero (la sola ora di inizio vale fino a fine giornata).
     *
     * @return array{0: string, 1: string} «Y-m-d H:i:s» di inizio e fine
     */
    public static function slot(string $date, ?string $start, ?string $end, ?string $endDate = null): array
    {
        $last = $endDate ?? $date;
        $to = $end === null ? date('Y-m-d', (int) strtotime($last.' +1 day')).' 00:00:00' : $last.' '.$end.':00';

        return [$date.' '.($start ?? '00:00').':00', $to];
    }

    /**
     * Il giorno di fine di una data: null se vuoto o uguale all'inizio (finisce lo stesso giorno). Prima dell'inizio o
     * oltre MAX_DAYS giorni è un errore.
     */
    public static function endDate(string $date, ?string $endDate): ?string
    {
        if ($endDate === null || trim($endDate) === '' || trim($endDate) === $date) {
            return null;
        }
        $endDate = trim($endDate);
        self::assertDate($endDate);
        if ($endDate < $date) {
            throw new ActivityError('La data di fine non può essere prima dell\'inizio.');
        }
        if (self::days($date, $endDate) > self::MAX_DAYS) {
            throw new ActivityError('Una data non può durare più di '.self::MAX_DAYS.' giorni: controlla l\'anno.');
        }

        return $endDate;
    }

    /** Un blocco di risorsa per una manifestazione dura al massimo questi giorni. */
    public const MAX_BLOCK_DAYS = 31;

    /** Quanti giorni tocca un periodo «Y-m-d H:i:s» (la fine esclusa: 00:00 non conta come giorno). */
    public static function blockDays(string $from, string $to): int
    {
        $last = date('Y-m-d', max((int) strtotime($to) - 1, (int) strtotime($from)));

        return (int) round(((int) strtotime($last) - (int) strtotime(substr($from, 0, 10))) / 86400) + 1;
    }

    /** «dal 12/06 al 14/06», con l'anno se il periodo passa da un anno all'altro. */
    public static function blockLabel(string $from, string $to): string
    {
        $first = (int) strtotime(substr($from, 0, 10));
        $last = max((int) strtotime($to) - 1, $first);
        $format = date('Y', $first) === date('Y', $last) ? 'd/m' : 'd/m/Y';

        return 'dal '.date($format, $first).' al '.date($format, $last);
    }

    /** «set–dic 2025» o, se passa da un anno all'altro, «nov 2025–feb 2026». */
    public static function monthsLabel(string $from, string $to): string
    {
        $mesi = ['gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic'];
        $a = (int) strtotime(substr($from, 0, 10));
        $b = (int) strtotime(substr($to, 0, 10));
        $left = $mesi[(int) date('n', $a) - 1];
        $right = $mesi[(int) date('n', $b) - 1];

        return date('Y', $a) === date('Y', $b) ? $left.'–'.$right.' '.date('Y', $b) : $left.' '.date('Y', $a).'–'.$right.' '.date('Y', $b);
    }

    /** Quanti giorni dura una data (1 se finisce lo stesso giorno). */
    public static function days(string $date, ?string $endDate): int
    {
        return $endDate === null ? 1 : (int) round(((int) strtotime($endDate) - (int) strtotime($date)) / 86400) + 1;
    }

    /** Il giorno di fine di $date se la durata è $days giorni (null se un giorno solo). */
    public static function shifted(string $date, int $days): ?string
    {
        return $days <= 1 ? null : date('Y-m-d', (int) strtotime($date.' +'.($days - 1).' days'));
    }

    /** Due date (con giorno di fine facoltativo) si toccano in almeno un giorno? */
    public static function overlap(string $aFrom, ?string $aTo, string $bFrom, ?string $bTo): bool
    {
        return $aFrom <= ($bTo ?? $bFrom) && $bFrom <= ($aTo ?? $aFrom);
    }

    /**
     * I giorni in cui un corso senza orari occupa la sua risorsa (giorno intero): quelli delle sue lezioni tra l'inizio e la
     * fine del corso, da $from per al massimo $horizonDays giorni. Un corso senza data di inizio non occupa niente.
     *
     * @param  list<int>  $weekdays  1 = lunedì … 7 = domenica
     * @param  list<array{date: string, action: string, new_date: string|null}>  $exceptions
     * @return list<string>
     */
    public static function courseDays(array $weekdays, ?string $startsOn, ?string $endsOn, string $from, int $horizonDays = 370, array $exceptions = []): array
    {
        if ($weekdays === [] || $startsOn === null) {
            return [];
        }

        return CourseCalendar::dates($weekdays, $startsOn, $endsOn, $from, date('Y-m-d', (int) strtotime($from.' +'.$horizonDays.' days')), $exceptions);
    }

    /**
     * Le date da creare: una sola, oppure ogni settimana da $from a $to (al massimo MAX_DATES).
     *
     * @return list<string>
     */
    public static function newDates(string $from, ?string $to, bool $weekly): array
    {
        self::assertDate($from);
        if (! $weekly || $to === null || $to === '') {
            return [$from];
        }
        self::assertDate($to);
        if ($to < $from) {
            throw new ActivityError('L\'ultima data viene prima della prima.');
        }
        $out = self::weeklyDates($from, $to, (int) (new DateTimeImmutable($from))->format('N'));
        if (count($out) > self::MAX_DATES) {
            throw new ActivityError('Troppe date in una volta (massimo '.self::MAX_DATES.'): accorcia il periodo.');
        }

        return $out;
    }

    /** Orario «H:i» o null; un orario scritto male è un errore. */
    public static function time(?string $v): ?string
    {
        if ($v === null || trim($v) === '') {
            return null;
        }
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim($v)) !== 1) {
            throw new ActivityError('Orario non valido: scrivi ad esempio 18:30.');
        }

        return trim($v);
    }

    /**
     * Listini dal testo del modulo, uno per riga: nome, prezzo e, per un pacchetto, gli ingressi con «x»:
     * «Ingresso singolo 10,00», «Pacchetto 5 ingressi 40 x5».
     *
     * @return list<PriceList>
     */
    public static function parsePriceLists(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(.{1,60}?)\s+(\d+(?:[.,]\d{1,2})?)\s*€?(?:\s+x\s*(\d{1,2}))?$/iu', $line, $m) !== 1) {
                throw new ActivityError('Listini, riga '.($n + 1).': scrivi il nome e il prezzo, e per un pacchetto gli ingressi (es. «Pacchetto 5 ingressi 40 x5»).');
            }
            $entries = isset($m[3]) ? (int) $m[3] : 1;
            if ($entries < 1 || $entries > 50) {
                throw new ActivityError('Listini, riga '.($n + 1).': un pacchetto va da 1 a 50 ingressi.');
            }
            $label = trim($m[1]);
            $key = substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower(self::ascii($label))), '_'), 0, 30);
            $key = $key === '' ? 'l'.(count($out) + 1) : $key;
            $base = $key;
            for ($i = 2; isset($out[$key]); $i++) {
                $key = substr($base, 0, 30).'_'.$i;
            }
            $out[$key] = ['key' => $key, 'label' => $label, 'cents' => (int) round((float) str_replace(',', '.', $m[2]) * 100), 'entries' => $entries];
        }

        return array_values($out);
    }

    /** @param  list<PriceList>  $lists */
    public static function priceListsText(array $lists): string
    {
        return implode("\n", array_map(static fn (array $l): string => $l['label'].' '.intdiv($l['cents'], 100).','.sprintf('%02d', $l['cents'] % 100)
            .($l['entries'] > 1 ? ' x'.$l['entries'] : ''), $lists));
    }

    /**
     * @param  list<PriceList>  $lists
     * @return PriceList|null
     */
    public static function findList(array $lists, string $key): ?array
    {
        foreach ($lists as $l) {
            if ($l['key'] === $key) {
                return $l;
            }
        }

        return null;
    }

    /** Posti liberi (null = senza limite). */
    /** Posti liberi; con i turni «uno alla volta» il turno è pieno appena qualcuno (una persona o un gruppo) l'ha prenotato. */
    public static function free(?int $capacity, int $taken, bool $single = false): ?int
    {
        if ($single && $taken > 0) {
            return 0;
        }

        return $capacity === null ? null : max(0, $capacity - $taken);
    }

    /** Turni in una volta al massimo: un giovedì 10-18 a mezz'ora sono 16 turni, un anno di giovedì circa 830. */
    public const MAX_SLOTS = 2000;

    /**
     * Divide ogni data in turni di $minutes minuti (eventi a turni, come Schedule::split del plugin): «giovedì 10-18» a
     * mezz'ora diventa 16 turni, da 10:00-10:30 a 17:30-18:00. L'ultimo pezzo più corto di un turno non si crea.
     *
     * @param  list<string>  $dates
     * @return list<array{date: string, start: string, end: string}>
     *
     * @throws ActivityError
     */
    public static function split(array $dates, ?string $start, ?string $end, ?string $endDate, int $minutes): array
    {
        if ($start === null || $end === null || $endDate !== null) {
            throw new ActivityError('Per dividere in turni ogni data ha bisogno dell\'ora di inizio e di fine, nello stesso giorno.');
        }
        $from = (int) substr($start, 0, 2) * 60 + (int) substr($start, 3, 2);
        $to = (int) substr($end, 0, 2) * 60 + (int) substr($end, 3, 2);
        if ($from + $minutes > $to) {
            throw new ActivityError('L\'orario è più corto di un turno ('.$minutes.' minuti).');
        }
        $out = [];
        foreach ($dates as $d) {
            for ($t = $from; $t + $minutes <= $to; $t += $minutes) {
                $out[] = ['date' => $d, 'start' => sprintf('%02d:%02d', intdiv($t, 60), $t % 60), 'end' => sprintf('%02d:%02d', intdiv($t + $minutes, 60), ($t + $minutes) % 60)];
                if (count($out) > self::MAX_SLOTS) {
                    throw new ActivityError('Troppi turni in una volta (massimo '.self::MAX_SLOTS.'): accorcia il periodo.');
                }
            }
        }

        return $out;
    }

    private static function assertDate(string $date): void
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new ActivityError('Data non valida.');
        }
    }

    private static function ascii(string $s): string
    {
        return strtr($s, ['à' => 'a', 'è' => 'e', 'é' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u']);
    }
}
