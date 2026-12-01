<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Export;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Documenti\Contracts\Csv;
use Illuminate\Database\DatabaseManager;

/**
 * La moneta interna nell'esportazione completa (trovato nel giro sulla demo del 30/11/2026: mancava): ogni movimento dei
 * saldi, i pacchetti in vendita e i mesi dei corsi pagati in moneta. I file ci sono anche con la moneta spenta, se ha dati.
 */
final readonly class CreditiDataExport implements DataExport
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
        $c = $this->db->connection($this->context->require()->connection);
        $s = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $kinds = ['buy' => 'acquisto', 'spend' => 'spesa', 'refund' => 'restituzione', 'adjust' => 'rettifica', 'expire' => 'scadenza', 'revive' => 'riattivazione'];

        $rows = [];
        foreach ($c->table('app.credit_entries as e')->join('app.people as p', 'p.id', '=', 'e.person_id')->orderBy('e.created_at')->orderBy('e.id')
            ->get(['e.created_at', 'p.last_name', 'p.first_name', 'e.kind', 'e.delta', 'e.label']) as $e) {
            $rows[] = [substr($s($e->created_at ?? ''), 0, 19), trim($s($e->last_name ?? '').' '.$s($e->first_name ?? '')), $kinds[$s($e->kind ?? '')] ?? $s($e->kind ?? ''),
                $s($e->delta ?? ''), $s($e->label ?? '')];
        }
        $files = ['moneta-interna/movimenti.csv' => Csv::build(['Data e ora', 'Persona', 'Tipo', 'Quantità', 'Descrizione'], $rows)];

        $rows = [];
        foreach ($c->table('app.credit_packs')->orderBy('credits')->get(['credits', 'price_cents']) as $p) {
            $rows[] = [$s($p->credits ?? ''), Money::plain(is_numeric($p->price_cents ?? null) ? (int) $p->price_cents : 0)];
        }
        $files['moneta-interna/pacchetti.csv'] = Csv::build(['Quantità', 'Prezzo'], $rows);

        $rows = [];
        foreach ($c->table('app.course_coin_payments as m')->join('app.activities as a', 'a.id', '=', 'm.activity_id')->join('app.people as p', 'p.id', '=', 'm.person_id')
            ->leftJoin('app.people as q', 'q.id', '=', 'm.payer_id')->orderBy('m.month')->orderBy('a.name')
            ->get(['a.name', 'm.month', 'p.last_name', 'p.first_name', 'q.last_name as payer_last', 'q.first_name as payer_first', 'm.credits', 'm.cents', 'm.status']) as $m) {
            $rows[] = [$s($m->name ?? ''), $s($m->month ?? ''), trim($s($m->last_name ?? '').' '.$s($m->first_name ?? '')), trim($s($m->payer_last ?? '').' '.$s($m->payer_first ?? '')),
                $s($m->credits ?? ''), Money::plain(is_numeric($m->cents ?? null) ? (int) $m->cents : 0), ($m->status ?? '') === 'refunded' ? 'restituito' : 'pagato'];
        }
        $files['moneta-interna/mesi-dei-corsi.csv'] = Csv::build(['Corso', 'Mese', 'Persona', 'Pagato da', 'Unità', 'Dovuto coperto', 'Stato'], $rows);

        return $files;
    }
}
