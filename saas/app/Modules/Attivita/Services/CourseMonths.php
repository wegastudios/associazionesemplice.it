<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\Billing;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\LessonException;
use App\Modules\Attivita\Rules\CourseCalendar;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Crediti\Contracts\CoinCoverage;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;

/**
 * Le lezioni di un mese di un corso a lezioni effettive (dal plugin, CourseMonths, passo C4). Prima di essere fissato il
 * mese segue il calendario di adesso («previsto, può cambiare»); si fissa alla prima lettura dal giorno 1, al primo incasso
 * o con «Ricalcola», e da lì tutti gli iscritti hanno le stesse lezioni. Contano le lezioni nate nel mese (una lezione
 * spostata resta nel mese di origine: si paga una volta sola), meno i giorni rossi e le annullate; una lezione con le
 * presenze segnate conta sempre. Non si fissa fuori dall'anno del corso né in un anno fiscale chiuso.
 */
final readonly class CourseMonths
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private ActivityService $activities,
        private Ledger $ledger,
        private CoinCoverage $coins,
        private AuditLog $audit,
    ) {}

    public static function applies(Activity $a): bool
    {
        return $a->billing === Billing::Lessons;
    }

    /** @return list<string> le lezioni del mese secondo il calendario di adesso */
    public function live(Activity $a, string $month): array
    {
        $year = $this->activities->year($a);
        $first = $month.'-01';
        $last = date('Y-m-t', (int) strtotime($first));
        // Gli spostamenti non contano qui: la lezione spostata resta nel mese in cui è nata.
        $exceptions = array_values(array_filter(LessonException::forActivity($a->id), static fn (array $e): bool => $e['action'] !== 'move'));

        return CourseCalendar::dates($a->weekdays, $a->starts_on?->format('Y-m-d') ?? $year['start'], $a->ends_on?->format('Y-m-d') ?? $year['end'], $first, $last,
            $exceptions, LessonCalendar::red($a, $first, $last), $this->attended($a, $first, $last));
    }

    /** @return list<string>|null le lezioni fissate del mese, o null se il mese non è ancora fissato */
    public function fixed(Activity $a, string $month): ?array
    {
        $row = $this->connection()->table('app.course_months')->where('activity_id', $a->id)->where('month', $month)->value('dates');

        return is_string($row) ? self::parseDates($row) : null;
    }

    /**
     * Le lezioni del mese: quelle fissate, oppure dal giorno 1 si fissano adesso (sorgente «read»), altrimenti il previsto.
     *
     * @return list<string>
     */
    public function dates(Activity $a, string $month, string $source = 'read'): array
    {
        $fixed = $this->fixed($a, $month);
        if ($fixed !== null) {
            return $fixed;
        }
        if (now('Europe/Rome')->format('Y-m') < $month && $source === 'read') {
            return $this->live($a, $month);
        }

        return $this->fix($a, $month, $source);
    }

    /**
     * Fissa il mese (una volta sola, anche con due richieste insieme) e restituisce le lezioni fissate.
     *
     * @return list<string>
     */
    public function fix(Activity $a, string $month, string $source): array
    {
        if (! $this->writable($a, $month)) {
            return $this->live($a, $month);
        }
        $live = $this->live($a, $month);
        $this->connection()->statement('INSERT INTO app.course_months (org_id, id, activity_id, month, dates, source) VALUES (?, ?, ?, ?, ?::date[], ?) ON CONFLICT (org_id, activity_id, month) DO NOTHING',
            [$this->context->require()->id, Str::uuid7()->toString(), $a->id, $month, '{'.implode(',', $live).'}', $source]);
        // Dentro una transazione la lettura normale può vedere un'istantanea vecchia: si rilegge con il blocco.
        $row = $this->connection()->table('app.course_months')->where('activity_id', $a->id)->where('month', $month)->lockForUpdate()->value('dates');
        if (! is_string($row)) {
            throw new ActivityError('In questo momento un\'altra operazione sta fissando le lezioni dello stesso mese: riprova tra qualche secondo.');
        }

        return self::parseDates($row);
    }

    /** Si può fissare: il mese è nell'anno del corso e non in un anno fiscale chiuso. */
    public function writable(Activity $a, string $month): bool
    {
        if (! in_array($month, $this->activities->year($a)['months'], true)) {
            return false;
        }

        return ! $this->connection()->table('app.fiscal_years')->where('status', 'closed')->where('starts_on', '<=', $month.'-01')->where('ends_on', '>=', $month.'-01')->exists();
    }

    /**
     * Il dovuto di un iscritto per un mese: prezzo di una lezione × lezioni fissate; nel primo mese pagato in proporzione
     * (prova o iscrizione a mese iniziato) solo le lezioni dal giorno da cui paga. Una volta fissato il mese, il dovuto si
     * fotografa per la persona e non cambia più.
     *
     * @return array{due: int, lessons: int, fixed: bool}
     */
    public function due(Activity $a, Enrollment $e, string $month, int $price): array
    {
        $row = $this->connection()->table('app.course_month_dues')->where('activity_id', $a->id)->where('person_id', $e->person_id)->where('month', $month)->first(['lessons', 'due_cents']);
        if ($row !== null) {
            $v = get_object_vars($row);

            return ['due' => is_numeric($v['due_cents'] ?? null) ? (int) $v['due_cents'] : 0, 'lessons' => is_numeric($v['lessons'] ?? null) ? (int) $v['lessons'] : 0, 'fixed' => true];
        }
        $isFixed = $this->fixed($a, $month) !== null || (now('Europe/Rome')->format('Y-m') >= $month && $this->writable($a, $month));
        $dates = $this->dates($a, $month);
        $from = $e->trial_from !== null && substr($e->trial_from, 0, 7) === $month ? substr($e->trial_from, 0, 10) : null;
        $count = count($from === null ? $dates : array_filter($dates, static fn (string $d): bool => $d >= $from));
        $due = $price * $count;
        if ($isFixed && $this->fixed($a, $month) !== null) {
            $new = $this->connection()->affectingStatement('INSERT INTO app.course_month_dues (org_id, id, activity_id, person_id, month, price_cents, lessons, due_cents) VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT (org_id, activity_id, person_id, month) DO NOTHING',
                [$this->context->require()->id, Str::uuid7()->toString(), $a->id, $e->person_id, $month, $price, $count, $due]);
            if ($new === 1 && $price > 0) {
                // Le lezioni del mese fissato già annullate prima di questa fotografia escono dal dovuto come per gli altri
                // iscritti (giro sulla demo, 1/12/2026: chi non aveva ancora il dovuto fotografato pagava anche l'annullata).
                $cancelled = array_column(array_filter(LessonException::forActivity($a->id), static fn (array $x): bool => $x['action'] === 'cancel'), 'date');
                app(LessonCreditService::class)->lateCancelled($a, $e->person_id, $month, $price,
                    array_values(array_filter(array_intersect($dates, $cancelled), static fn (string $d): bool => $from === null || $d >= $from)));
            }

            return ['due' => $due, 'lessons' => $count, 'fixed' => true];
        }

        return ['due' => $due, 'lessons' => $count, 'fixed' => false];
    }

    /** La prima lezione del mese (fissata o prevista), o null se il mese non ne ha. */
    public function firstLesson(Activity $a, string $month): ?string
    {
        return $this->fixed($a, $month)[0] ?? $this->live($a, $month)[0] ?? null;
    }

    /** «Ricalcola»: rifà le lezioni del mese con il calendario di adesso, finché nessuno ha versato per quel mese. */
    public function recalc(Activity $a, string $month): int
    {
        if (! in_array($month, $this->activities->year($a)['months'], true)) {
            throw new ActivityError('Mese del corso non trovato.');
        }
        $before = $this->fixed($a, $month);
        if ($before === null) {
            throw new ActivityError('Le lezioni di questo mese non sono ancora fissate.');
        }
        if ($this->paid($a, $month)) {
            throw new ActivityError('Qualcuno ha già versato per questo mese: le lezioni restano quelle fissate.');
        }
        // Il dovuto di prima di chi l'aveva già fissato: dopo il ricalcolo, una email a chi cambia (Q4 esteso, Audit 30/11).
        $old = [];
        foreach ($this->connection()->table('app.course_month_dues')->where('activity_id', $a->id)->where('month', $month)->get(['person_id', 'price_cents', 'lessons', 'due_cents']) as $r) {
            $v = get_object_vars($r);
            if (is_string($v['person_id'] ?? null)) {
                $old[$v['person_id']] = ['price' => is_numeric($v['price_cents'] ?? null) ? (int) $v['price_cents'] : 0,
                    'due' => (is_numeric($v['due_cents'] ?? null) ? (int) $v['due_cents'] : 0) - app(LessonCreditService::class)->reduction($a->id, $v['person_id'], $month)];
            }
        }
        $after = $this->connection()->transaction(function () use ($a, $month): array {
            Activity::query()->whereKey($a->id)->lockForUpdate()->value('id');
            $this->connection()->table('app.course_month_dues')->where('activity_id', $a->id)->where('month', $month)->delete();
            $this->connection()->table('app.course_months')->where('activity_id', $a->id)->where('month', $month)->delete();
            $dates = $this->fix($a, $month, 'recalc');
            // Le lezioni annullate che non sono più nel mese ricalcolato non tolgono più nulla dal dovuto (nessuno ha versato:
            // le righe non sono mai state scalate né restituite).
            $this->connection()->table('app.lesson_credits')->where('activity_id', $a->id)->where('month', $month)->whereNotIn('lesson_date', $dates)
                ->where('refunded_cents', 0)->whereNull('closed_at')->whereNotExists(static fn (QueryBuilder $q) => $q->from('app.lesson_credit_uses as u')->whereColumn('u.credit_id', 'app.lesson_credits.id'))->delete();

            return $dates;
        });
        $this->audit->record('course.month_recalculated', 'app.activities', $a->id, ['month' => $month, 'before' => count($before), 'after' => count($after)]);
        foreach (Enrollment::query()->where('activity_id', $a->id)->whereIn('person_id', array_keys($old))->get() as $e) {
            $was = $old[$e->person_id];
            // Il dovuto effettivo, tolte le lezioni annullate: chi aveva già avuto l'email dell'annullo non ne riceve un'altra.
            $now = $this->due($a, $e, $month, $was['price'])['due'] - app(LessonCreditService::class)->reduction($a->id, $e->person_id, $month);
            if ($now !== $was['due']) {
                app(LessonCreditService::class)->mailMonthChanged($a, $e->person_id, $month, $now - $was['due'], $was['price'] > 0 ? intdiv($now - $was['due'], $was['price']) : 0);
            }
        }

        return count($after);
    }

    /** Qualcuno ha versato per il mese (in euro o nella moneta interna)? */
    public function paid(Activity $a, string $month): bool
    {
        foreach ($this->ledger->activityPayments($a->id) as $months) {
            if (($months[$month] ?? 0) > 0) {
                return true;
            }
        }
        foreach ($this->coins->coveredCents($a->id) as $months) {
            if (($months[$month] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function parseDates(string $pg): array
    {
        $inner = trim($pg, '{}');

        return $inner === '' ? [] : array_values(array_map(static fn (string $d): string => trim($d, '"'), explode(',', $inner)));
    }

    /** @return list<string> */
    private function attended(Activity $a, string $from, string $to): array
    {
        return array_values(array_unique(array_map(static fn (mixed $d): string => substr(is_string($d) ? $d : '', 0, 10),
            $this->connection()->table('app.attendance')->where('activity_id', $a->id)->whereBetween('lesson_date', [$from, $to])->pluck('lesson_date')->all())));
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
