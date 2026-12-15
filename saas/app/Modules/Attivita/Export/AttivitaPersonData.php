<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Export;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\PersonDataExport;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * La parte delle attività nel fascicolo di una persona (dal Privacy::export del plugin): corsi, prenotazioni (anche quelle
 * fatte da un altro socio per lei), prenotazioni che ha fatto per altri (senza i dati degli altri), contributi a lezione e
 * presenze registrate.
 */
final readonly class AttivitaPersonData implements PersonDataExport
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    public function sections(string $personId): array
    {
        $c = $this->db();
        $s = static fn (mixed $v): ?string => is_scalar($v) ? (string) $v : null;
        $i = static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0;

        $courses = [];
        foreach ($c->table('app.enrollments as e')->join('app.activities as a', 'a.id', '=', 'e.activity_id')->where('e.person_id', $personId)->orderBy('e.start_month')
            ->get(['a.name', 'e.start_month', 'e.end_month', 'e.trial_from']) as $r) {
            $courses[] = ['corso' => $s($r->name ?? null), 'dal_mese' => $s($r->start_month ?? null), 'al_mese' => $s($r->end_month ?? null), 'prova_dal' => $s($r->trial_from ?? null)];
        }

        $bookings = [];
        foreach ($c->table('app.session_bookings as b')->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')->join('app.activities as a', 'a.id', '=', 's.activity_id')
            ->where('b.person_id', $personId)->orderBy('s.session_date')
            ->get(['a.name', 's.session_date', 'b.status', 'b.fee_due_cents', 'b.booked_by', 'b.declined_at', 'b.transferred_to']) as $r) {
            $row = ['evento' => $s($r->name ?? null), 'data' => $s($r->session_date ?? null), 'stato' => $s($r->status ?? null), 'contributo_centesimi' => $i($r->fee_due_cents ?? null)];
            if (is_string($r->booked_by ?? null) && $r->booked_by !== $personId) {
                $row += ['prenotata_da_un_altro_socio' => true, 'rifiutata' => $s($r->declined_at ?? null)];
            }
            if (is_string($r->transferred_to ?? null)) {
                $row['posto_ceduto'] = true;
            }
            $bookings[] = $row;
        }

        $forOthers = [];
        foreach ($c->table('app.session_bookings as b')->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')->join('app.activities as a', 'a.id', '=', 's.activity_id')
            ->where('b.booked_by', $personId)->where('b.person_id', '<>', $personId)->orderBy('s.session_date')
            ->get(['a.name', 's.session_date', 'b.status', 'b.fee_due_cents']) as $r) {
            $forOthers[] = ['evento' => $s($r->name ?? null), 'data' => $s($r->session_date ?? null), 'stato' => $s($r->status ?? null), 'contributo_centesimi' => $i($r->fee_due_cents ?? null)];
        }

        $lessons = [];
        foreach ($c->table('app.course_month_dues as d')->join('app.activities as a', 'a.id', '=', 'd.activity_id')->where('d.person_id', $personId)->orderBy('d.month')
            ->get(['a.name', 'd.month', 'd.lessons', 'd.due_cents']) as $r) {
            $lessons[] = ['corso' => $s($r->name ?? null), 'mese' => $s($r->month ?? null), 'lezioni' => $i($r->lessons ?? null), 'dovuto_centesimi' => $i($r->due_cents ?? null)];
        }

        $attendance = [];
        foreach ($c->table('app.attendance as t')->join('app.activities as a', 'a.id', '=', 't.activity_id')->where('t.person_id', $personId)->orderBy('t.lesson_date')
            ->get(['a.name', 't.lesson_date', 't.present']) as $r) {
            $attendance[] = ['attivita' => $s($r->name ?? null), 'giorno' => $s($r->lesson_date ?? null), 'presente' => ($r->present ?? false) === true];
        }

        return [
            'corsi' => $courses,
            'prenotazioni' => $bookings,
            'prenotazioni_fatte_per_altri' => $forOthers,
            'contributi_a_lezione' => $lessons,
            'presenze' => $attendance,
        ];
    }

    private function db(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
