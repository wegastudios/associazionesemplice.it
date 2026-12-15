<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Export;

use App\Modules\Attivita\Models\Activity;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Documenti\Contracts\Csv;
use Illuminate\Database\DatabaseManager;

/** Attività e iscrizioni. */
final readonly class AttivitaDataExport implements DataExport
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewPeople)) {
            return [];
        }
        $rows = [];
        foreach (Activity::query()->orderBy('social_year')->orderBy('name')->get() as $a) {
            $rows[] = [$a->name, $a->kind->label(), $a->social_year, $a->billing->label(), Money::plain($a->fee_cents), $a->guest_fee_cents === null ? '' : Money::plain($a->guest_fee_cents),
                $a->starts_on?->format('d/m/Y') ?? '', $a->ends_on?->format('d/m/Y') ?? '', (string) $a->location, $a->archived_at !== null ? 'sì' : '', (string) $a->sport, (string) $a->discipline];
        }
        $files = ['attivita/attivita.csv' => Csv::build(['Attività', 'Tipo', 'Anno delle attività', 'Contributo', 'Importo', 'Importo ospiti', 'Inizio', 'Fine', 'Luogo', 'Archiviata', 'Sport', 'Disciplina'], $rows)];

        $rows = [];
        $q = $this->db->connection($this->context->require()->connection)->table('app.enrollments as e')
            ->join('app.activities as a', 'a.id', '=', 'e.activity_id')->join('app.people as p', 'p.id', '=', 'e.person_id')
            ->orderBy('a.name')->orderBy('p.last_name')->get(['a.name', 'a.social_year', 'p.last_name', 'p.first_name', 'e.start_month', 'e.end_month', 'e.cancelled_at']);
        $s = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        foreach ($q as $e) {
            $cancelled = substr($s($e->cancelled_at ?? ''), 0, 10);
            $rows[] = [$s($e->name ?? ''), $s($e->social_year ?? ''), trim($s($e->last_name ?? '').' '.$s($e->first_name ?? '')), $s($e->start_month ?? ''), $s($e->end_month ?? ''),
                $cancelled === '' ? '' : date('d/m/Y', (int) strtotime($cancelled))];
        }
        $files['attivita/iscrizioni.csv'] = Csv::build(['Attività', 'Anno delle attività', 'Persona', 'Dal mese', 'Fino al mese', 'Cancellata il'], $rows);

        $c = $this->db->connection($this->context->require()->connection);
        $rows = [];
        foreach ($c->table('app.session_bookings as b')->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')->join('app.activities as a', 'a.id', '=', 's.activity_id')
            ->join('app.people as p', 'p.id', '=', 'b.person_id')->orderBy('s.session_date')->orderBy('a.name')->orderBy('p.last_name')
            ->get(['a.name', 's.session_date', 's.end_date', 's.start_time', 's.end_time', 's.cancelled_at', 'p.last_name', 'p.first_name', 'b.fee_due_cents', 'b.price_list', 'b.status', 'b.transferred_to']) as $b) {
            $rows[] = [$s($b->name ?? ''), substr($s($b->session_date ?? ''), 0, 10), $s($b->start_time ?? ''), trim($s($b->last_name ?? '').' '.$s($b->first_name ?? '')),
                Money::plain(is_numeric($b->fee_due_cents ?? null) ? (int) $b->fee_due_cents : 0), $s($b->price_list ?? ''),
                $b->status === 'cancelled' ? (($b->transferred_to ?? null) !== null ? 'posto ceduto' : 'annullata') : (($b->cancelled_at ?? null) !== null ? 'data annullata' : 'attiva'),
                substr($s($b->end_date ?? ''), 0, 10), $s($b->end_time ?? '')];
        }
        $files['attivita/prenotazioni.csv'] = Csv::build(['Attività', 'Data', 'Ora', 'Persona', 'Dovuto', 'Listino', 'Stato', 'Data fine', 'Ora fine'], $rows);

        $rows = [];
        foreach ($c->table('app.attendance as t')->join('app.activities as a', 'a.id', '=', 't.activity_id')->join('app.people as p', 'p.id', '=', 't.person_id')
            ->orderBy('t.lesson_date')->orderBy('a.name')->orderBy('p.last_name')->get(['a.name', 't.lesson_date', 'p.last_name', 'p.first_name', 't.present']) as $t) {
            $rows[] = [$s($t->name ?? ''), substr($s($t->lesson_date ?? ''), 0, 10), trim($s($t->last_name ?? '').' '.$s($t->first_name ?? '')), ($t->present ?? false) === true ? 'presente' : 'assente'];
        }
        $files['attivita/presenze.csv'] = Csv::build(['Attività', 'Data', 'Persona', 'Presenza'], $rows);

        // Prove gratuite, con la presa visione dell'avviso sull'assicurazione per chi non era socio.
        $rows = [];
        foreach ($c->table('app.trials as t')->join('app.activities as a', 'a.id', '=', 't.activity_id')->join('app.people as p', 'p.id', '=', 't.person_id')
            ->orderBy('t.trial_date')->orderBy('a.name')->orderBy('p.last_name')->get(['a.name', 't.trial_date', 'p.last_name', 'p.first_name', 't.insurance_ack_at']) as $t) {
            $ack = $s($t->insurance_ack_at ?? '');
            $rows[] = [$s($t->name ?? ''), substr($s($t->trial_date ?? ''), 0, 10), trim($s($t->last_name ?? '').' '.$s($t->first_name ?? '')),
                $ack === '' ? '' : 'presa visione il '.date('d/m/Y H:i', (int) strtotime($ack))];
        }
        $files['attivita/prove.csv'] = Csv::build(['Attività', 'Giorno della prova', 'Persona', 'Avviso assicurazione (non soci)'], $rows);

        // Lezioni dei corsi annullate o spostate.
        $rows = [];
        $actions = ['cancel' => 'annullata', 'move' => 'spostata', 'keep' => 'tenuta nonostante il giorno festivo'];
        foreach ($c->table('app.lesson_exceptions as e')->join('app.activities as a', 'a.id', '=', 'e.activity_id')->orderBy('e.lesson_date')->orderBy('a.name')
            ->get(['a.name', 'e.lesson_date', 'e.action', 'e.new_date', 'e.new_start', 'e.new_end', 'e.note']) as $e) {
            $rows[] = [$s($e->name ?? ''), substr($s($e->lesson_date ?? ''), 0, 10), $actions[$s($e->action ?? '')] ?? '', substr($s($e->new_date ?? ''), 0, 10),
                substr($s($e->new_start ?? ''), 0, 5), substr($s($e->new_end ?? ''), 0, 5), $s($e->note ?? '')];
        }
        $files['attivita/lezioni-cambiate.csv'] = Csv::build(['Corso', 'Lezione', 'Cambio', 'Nuova data', 'Dalle', 'Alle', 'Motivo'], $rows);

        // Corsi a lezioni: lezioni fissate per mese e importi a favore delle lezioni annullate (C4-C6).
        $rows = [];
        foreach ($c->table('app.course_months as m')->join('app.activities as a', 'a.id', '=', 'm.activity_id')->orderBy('a.name')->orderBy('m.month')
            ->get(['a.name', 'm.month', 'm.dates', 'm.source']) as $m) {
            $dates = array_map(static fn (string $d): string => date('d/m/Y', (int) strtotime($d)), array_filter(explode(',', trim($s($m->dates ?? ''), '{}'))));
            $rows[] = [$s($m->name ?? ''), $s($m->month ?? ''), (string) count($dates), implode(' ', $dates), $s($m->source ?? '')];
        }
        $files['attivita/mesi-fissati.csv'] = Csv::build(['Corso', 'Mese', 'Lezioni', 'Date', 'Fissato da'], $rows);
        $rows = [];
        foreach ($c->table('app.lesson_credits as k')->join('app.activities as a', 'a.id', '=', 'k.activity_id')->join('app.people as p', 'p.id', '=', 'k.person_id')
            ->orderBy('k.lesson_date')->orderBy('a.name')->orderBy('p.last_name')
            ->get(['a.name', 'k.lesson_date', 'p.last_name', 'p.first_name', 'k.cents', 'k.status', 'k.makeup_date', 'k.refunded_cents', 'k.expired_cents', 'k.expires_on', 'k.closed_at', 'k.note']) as $k) {
            $cents = static fn (mixed $v): string => Money::plain(is_numeric($v) ? (int) $v : 0);
            $rows[] = [$s($k->name ?? ''), substr($s($k->lesson_date ?? ''), 0, 10), trim($s($k->last_name ?? '').' '.$s($k->first_name ?? '')), $cents($k->cents ?? 0),
                ($k->status ?? '') === 'makeup' ? 'recupero il '.substr($s($k->makeup_date ?? ''), 0, 10) : '', $cents($k->refunded_cents ?? 0), $cents($k->expired_cents ?? 0),
                substr($s($k->expires_on ?? ''), 0, 10), substr($s($k->closed_at ?? ''), 0, 10), $s($k->note ?? '')];
        }
        $files['attivita/importi-a-favore.csv'] = Csv::build(['Corso', 'Lezione annullata', 'Persona', 'Quota della lezione', 'Recupero', 'Restituito', 'Scaduto', 'Scadenza', 'Chiuso il', 'Nota'], $rows);

        // Richieste di iscrizione ai corsi dall'area soci, con chi le ha fatte per altre persone.
        $rows = [];
        $states = ['waiting' => 'in attesa', 'approved' => 'approvata', 'rejected' => 'rifiutata'];
        foreach ($c->table('app.enrollment_requests as r')->join('app.activities as a', 'a.id', '=', 'r.activity_id')->join('app.people as p', 'p.id', '=', 'r.person_id')
            ->leftJoin('app.people as b', 'b.id', '=', 'r.booked_by')->orderBy('r.created_at')
            ->get(['a.name', 'r.created_at', 'p.last_name', 'p.first_name', 'b.last_name as by_last', 'b.first_name as by_first', 'r.status', 'r.decided_at']) as $r) {
            $decided = $s($r->decided_at ?? '');
            $rows[] = [$s($r->name ?? ''), date('d/m/Y H:i', (int) strtotime($s($r->created_at ?? ''))), trim($s($r->last_name ?? '').' '.$s($r->first_name ?? '')),
                trim($s($r->by_last ?? '').' '.$s($r->by_first ?? '')), $states[$s($r->status ?? '')] ?? '', $decided === '' ? '' : date('d/m/Y H:i', (int) strtotime($decided))];
        }
        $files['attivita/richieste-iscrizione.csv'] = Csv::build(['Corso', 'Arrivata il', 'Persona', 'Chiesta da', 'Stato', 'Decisa il'], $rows);

        return $files;
    }
}
