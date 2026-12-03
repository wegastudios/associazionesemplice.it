<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Rules;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Regole degli attestati di partecipazione: impostazioni di un'attività, durata degli incontri, soglia, periodo e testo con i
 * segnaposto. Portate da AttestatoRules del plugin (Pro 1.3.29): stesse regole. Logica pura, senza database.
 */
final class AttestatoRules
{
    public const SIGNERS_PRESIDENT = 'president';

    public const SIGNERS_STAFF = 'staff';

    public const SIGNERS_BOTH = 'both';

    /** Soglia di partenza: percentuale minima di presenze sugli incontri registrati. */
    public const DEFAULT_MIN_PCT = 75;

    /** Lunghezza massima del testo di un'attività o del modello generale. */
    public const MAX_TEXT = 1500;

    /** Lunghezza massima della riga in fondo all'attestato. */
    public const MAX_FOOTER = 300;

    /** Modello generale di partenza (vuoto nelle impostazioni = questo). */
    public const DEFAULT_TEXT = 'Si attesta che {nome} {cognome} ha partecipato a «{attivita}» dal {dal} al {al}, con {presenze} presenze su {totale} incontri, per un totale di {ore} ore.';

    /** Lo stesso testo quando gli incontri non hanno gli orari: le ore non si scrivono. */
    public const DEFAULT_TEXT_NO_HOURS = 'Si attesta che {nome} {cognome} ha partecipato a «{attivita}» dal {dal} al {al}, con {presenze} presenze su {totale} incontri.';

    /** Riga in fondo all'attestato di partenza (accesa di partenza e modificabile). */
    public const DEFAULT_FOOTER = 'Attestato di partecipazione rilasciato dall\'associazione. Non costituisce titolo formativo riconosciuto.';

    /**
     * Impostazioni di un'attività senza riga salvata: attestato spento, firma del presidente, soglia 75%, testo del modello generale.
     *
     * @return array{enabled: int, signers: string, signer_person_id: string, min_pct: int, custom_text: string}
     */
    public static function defaults(): array
    {
        return ['enabled' => 0, 'signers' => self::SIGNERS_PRESIDENT, 'signer_person_id' => '', 'min_pct' => self::DEFAULT_MIN_PCT, 'custom_text' => ''];
    }

    /** @return list<string> */
    public static function signerChoices(): array
    {
        return [self::SIGNERS_PRESIDENT, self::SIGNERS_STAFF, self::SIGNERS_BOTH];
    }

    /**
     * Ripulisce le impostazioni di un'attività (dal modulo o dal database): valori sempre validi.
     *
     * @param  array<string, mixed>  $in
     * @return array{enabled: int, signers: string, signer_person_id: string, min_pct: int, custom_text: string}
     */
    public static function clean(array $in): array
    {
        $d = self::defaults();
        $signers = is_string($in['signers'] ?? null) ? $in['signers'] : $d['signers'];
        $pct = $in['min_pct'] ?? $d['min_pct'];
        $person = $in['signer_person_id'] ?? '';

        return [
            'enabled' => empty($in['enabled']) ? 0 : 1,
            'signers' => in_array($signers, self::signerChoices(), true) ? $signers : $d['signers'],
            'signer_person_id' => is_string($person) ? trim($person) : '',
            'min_pct' => is_numeric($pct) ? max(0, min(100, (int) $pct)) : $d['min_pct'],
            'custom_text' => self::cleanText(is_string($in['custom_text'] ?? null) ? $in['custom_text'] : '', self::MAX_TEXT),
        ];
    }

    /** Testo su una riga sola, senza marcatori HTML, accorciato. */
    public static function cleanText(string $t, int $max): string
    {
        $t = (string) preg_replace('/<[^>]*>/', '', $t);
        $t = trim((string) preg_replace('/\s+/u', ' ', $t));

        return mb_substr($t, 0, $max, 'UTF-8');
    }

    /**
     * Le firme richieste: presidente, responsabile o entrambi.
     *
     * @return list<string> ruoli 'president' e/o 'staff'
     */
    public static function signerRoles(string $signers): array
    {
        return match ($signers) {
            self::SIGNERS_STAFF => ['staff'],
            self::SIGNERS_BOTH => ['president', 'staff'],
            default => ['president'],
        };
    }

    // ---------- Durata degli incontri ----------

    /** Minuti tra due orari «HH:MM» dello stesso giorno; null se manca uno dei due o la fine non viene dopo l'inizio. */
    public static function minutesBetween(?string $start, ?string $end): ?int
    {
        $s = self::minuteOfDay((string) $start);
        $e = self::minuteOfDay((string) $end);
        if ($s === null || $e === null || $e <= $s) {
            return null;
        }

        return $e - $s;
    }

    private static function minuteOfDay(string $t): ?int
    {
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::\d\d)?$/', trim($t), $m) !== 1) {
            return null;
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }

    /**
     * Minuti di una lezione di un corso in una data: l'orario della lezione spostata (se ha il suo orario), altrimenti la somma
     * delle lezioni di quel giorno (settimanali del giorno della settimana, o date uniche). Null se l'orario non si conosce.
     *
     * @param  list<array<string, mixed>>  $lessons  type weekly: day, start, end, from, until; type single: date, start, end
     * @param  list<array<string, mixed>>  $exceptions  action, lesson_date, new_date, new_start, new_end
     */
    public static function courseMinutes(array $lessons, array $exceptions, string $date): ?int
    {
        foreach ($exceptions as $e) {
            if (($e['action'] ?? '') === 'move' && self::text($e['new_date'] ?? null) === $date) {
                $moved = self::minutesBetween(self::str($e['new_start'] ?? null), self::str($e['new_end'] ?? null));
                if ($moved !== null) {
                    return $moved;
                }

                return self::scheduledMinutes($lessons, self::text($e['lesson_date'] ?? null)); // spostata senza orario nuovo: vale quello della lezione di partenza
            }
        }

        return self::scheduledMinutes($lessons, $date);
    }

    /**
     * Minuti delle lezioni in calendario per quella data (prima delle eccezioni).
     *
     * @param  list<array<string, mixed>>  $lessons
     */
    private static function scheduledMinutes(array $lessons, string $date): ?int
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($dt === false) {
            return null;
        }
        $dow = (int) $dt->format('N');
        $total = null;
        foreach ($lessons as $s) {
            if (($s['type'] ?? '') === 'single') {
                $on = self::text($s['date'] ?? null) === $date;
            } else {
                $from = self::str($s['from'] ?? null);
                $until = self::str($s['until'] ?? null);
                $on = self::num($s['day'] ?? null) === $dow && ($from === null || $from === '' || $from <= $date) && ($until === null || $until === '' || $until >= $date);
            }
            if (! $on) {
                continue;
            }
            $m = self::minutesBetween(self::str($s['start'] ?? null), self::str($s['end'] ?? null));
            if ($m !== null) {
                $total = (int) $total + $m;
            }
        }

        return $total;
    }

    /** Testo di un valore qualunque (testo o numero), vuoto altrimenti. */
    private static function text(mixed $v): string
    {
        return is_string($v) || is_int($v) || is_float($v) ? (string) $v : '';
    }

    /** Numero intero di un valore qualunque, 0 se non è un numero. */
    private static function num(mixed $v): int
    {
        return is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? (int) $v : 0;
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) ? $v : null;
    }

    /**
     * Minuti in cui la persona era presente: la somma delle durate delle date in cui c'era. Null se anche una sola di quelle date
     * non ha l'orario (le ore sarebbero meno di quelle vere: meglio non scriverle).
     *
     * @param  array<string, int|bool>  $byDate  data => presente (1/0)
     * @param  array<string, int|null>  $dateMinutes  data => minuti dell'incontro (null = orario sconosciuto)
     */
    public static function sumMinutes(array $byDate, array $dateMinutes): ?int
    {
        $sum = 0;
        $any = false;
        foreach ($byDate as $d => $present) {
            if (! $present) {
                continue;
            }
            $m = $dateMinutes[(string) $d] ?? null;
            if ($m === null) {
                return null;
            }
            $sum += $m;
            $any = true;
        }

        return $any ? $sum : null;
    }

    /** Le ore scritte all'italiana: 90 minuti = «1,5», 600 = «10», 100 = «1,67». */
    public static function hoursLabel(int $minutes): string
    {
        $h = round($minutes / 60, 2);
        $s = number_format($h, 2, ',', '.');

        return rtrim(rtrim($s, '0'), ',');
    }

    // ---------- Soglia ----------

    /** Percentuale delle presenze sugli incontri registrati, arrotondata per difetto. */
    public static function pct(int $presenze, int $totale): int
    {
        return $totale > 0 ? (int) floor($presenze * 100 / $totale) : 0;
    }

    /** Presenze che servono per raggiungere la soglia su quel numero di incontri. */
    public static function needed(int $totale, int $minPct): int
    {
        return (int) ceil($totale * max(0, min(100, $minPct)) / 100);
    }

    /** Raggiunge la soglia? (confronto esatto, senza arrotondamenti: 3 su 4 è il 75%). */
    public static function reaches(int $presenze, int $totale, int $minPct): bool
    {
        return $totale > 0 && $presenze > 0 && $presenze * 100 >= max(0, min(100, $minPct)) * $totale;
    }

    /**
     * Esito per una persona. $last = ultima data del periodo (dopo quella l'attestato si può rilasciare), $today = oggi (Y-m-d).
     *
     * @return array{presenze: int, totale: int, pct: int, needed: int, reaches: bool, available_from: string, eligible: bool}
     */
    public static function outcome(int $presenze, int $totale, int $minPct, string $last, string $today): array
    {
        $from = $last !== '' ? self::dayAfter($last) : '';
        $reaches = self::reaches($presenze, $totale, $minPct);

        return [
            'presenze' => $presenze, 'totale' => $totale, 'pct' => self::pct($presenze, $totale), 'needed' => self::needed($totale, $minPct),
            'reaches' => $reaches, 'available_from' => $from, 'eligible' => $reaches && $from !== '' && $today >= $from,
        ];
    }

    public static function dayAfter(string $ymd): string
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);

        return $dt !== false ? $dt->modify('+1 day')->format('Y-m-d') : '';
    }

    public static function isDate(string $ymd): bool
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);

        return $dt !== false && $dt->format('Y-m-d') === $ymd;
    }

    // ---------- Periodo ----------

    /**
     * Periodo di un corso: l'anno delle attività, stretto alle date di inizio e fine del corso se ci sono.
     *
     * @return array{0: string, 1: string}
     */
    public static function coursePeriod(string $yearFrom, string $yearTo, string $startsOn = '', string $endsOn = ''): array
    {
        $from = self::isDate($startsOn) && $startsOn > $yearFrom ? $startsOn : $yearFrom;
        $to = self::isDate($endsOn) && $endsOn < $yearTo ? $endsOn : $yearTo;

        return [$from, $to < $from ? $from : $to];
    }

    /**
     * Periodo scelto dalla segreteria: due date valide, la prima non dopo la seconda.
     *
     * @return array{0: string, 1: string}
     *
     * @throws InvalidArgumentException
     */
    public static function customPeriod(string $from, string $to): array
    {
        if (! self::isDate($from) || ! self::isDate($to)) {
            throw new InvalidArgumentException('Indica le due date del periodo.');
        }
        if ($to < $from) {
            throw new InvalidArgumentException('Il periodo finisce prima di iniziare: controlla le date.');
        }

        return [$from, $to];
    }

    // ---------- Numero ----------

    /** Il prossimo numero dell'anno, dato il più alto già assegnato. */
    public static function nextNumber(?int $max): int
    {
        return max(0, (int) $max) + 1;
    }

    /** Chiave che identifica un attestato: stessa attività, persona e periodo = stesso attestato (e stesso numero). */
    public static function key(string $activityId, string $personId, string $from, string $to): string
    {
        return $activityId.'|'.$personId.'|'.$from.'|'.$to;
    }

    /**
     * Il numero da usare: quello di un attestato già rilasciato con la stessa chiave, altrimenti il prossimo dell'anno.
     *
     * @param  list<array{activity_id: string, person_id: string, period_from: string, period_to: string, year: int, numero: int}>  $issued
     * @return array{year: int, numero: int, reused: bool}
     */
    public static function pickNumber(array $issued, string $activityId, string $personId, string $from, string $to, int $year): array
    {
        $key = self::key($activityId, $personId, $from, $to);
        $max = 0;
        foreach ($issued as $r) {
            if (self::key($r['activity_id'], $r['person_id'], $r['period_from'], $r['period_to']) === $key) {
                return ['year' => $r['year'], 'numero' => $r['numero'], 'reused' => true];
            }
            if ($r['year'] === $year) {
                $max = max($max, $r['numero']);
            }
        }

        return ['year' => $year, 'numero' => self::nextNumber($max), 'reused' => false];
    }

    // ---------- Testo ----------

    /** Data all'italiana (gg/mm/aaaa). */
    public static function itDate(string $ymd): string
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);

        return $dt !== false ? $dt->format('d/m/Y') : $ymd;
    }

    /**
     * Toglie dal testo la parte con le ore (dalla virgola o dal punto e virgola prima di {ore} alla fine di quella parte): serve
     * quando gli incontri non hanno gli orari. Il modello di partenza diventa così DEFAULT_TEXT_NO_HOURS.
     */
    public static function withoutHours(string $template): string
    {
        if (! str_contains($template, '{ore}')) {
            return $template;
        }
        $out = preg_replace('/\s*[,;]?[^,;.:!?«»]*\{ore\}[^,;.:!?«»]*/u', '', $template);

        return trim((string) $out);
    }

    /**
     * Il testo dell'attestato: i segnaposto si sostituiscono in un solo passaggio (un nome che contiene «{ore}» resta com'è).
     *
     * @param  array<string, mixed>  $v  nome, cognome, attivita, dal, al (Y-m-d), presenze, totale, minuti (null = senza orari), associazione
     */
    public static function render(string $template, array $v): string
    {
        $template = trim($template) !== '' ? $template : self::DEFAULT_TEXT;
        $minutes = $v['minuti'] ?? null;
        if ($minutes === null) {
            $template = self::withoutHours($template);
        }
        $s = static fn (string $k): string => self::text($v[$k] ?? null);
        $n = static fn (string $k): string => (string) self::num($v[$k] ?? null);

        return strtr($template, [
            '{nome}' => $s('nome'), '{cognome}' => $s('cognome'), '{attivita}' => $s('attivita'),
            '{dal}' => self::itDate($s('dal')), '{al}' => self::itDate($s('al')),
            '{presenze}' => $n('presenze'), '{totale}' => $n('totale'),
            '{ore}' => is_numeric($minutes) ? self::hoursLabel((int) $minutes) : '',
            '{associazione}' => $s('associazione'),
        ]);
    }
}
