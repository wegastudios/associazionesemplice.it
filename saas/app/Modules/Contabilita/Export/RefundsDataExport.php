<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Export;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Rules\RefundRules;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Documenti\Contracts\Csv;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\JoinClause;

/**
 * I rimborsi ai volontari nell'esportazione completa (passo E8b): tutte le richieste, con le colonne del CSV del plugin
 * (Refunds::csv). Il file c'è anche con l'interruttore spento, se ci sono dati; i giustificativi restano fuori (sono cifrati
 * come i certificati medici e si scaricano dalla scheda del rimborso).
 */
final readonly class RefundsDataExport implements DataExport
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Features $features,
    ) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewAccounting)) {
            return [];
        }
        $c = $this->db->connection($this->context->require()->connection);
        if (! $this->features->enabled(Feature::VolunteerRefunds) && ! $c->table('app.volunteer_refunds')->exists()) {
            return [];
        }
        $s = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $kinds = RefundRules::kinds();
        $labels = RefundRules::statuses();
        $rows = [];
        foreach ($c->table('app.volunteer_refunds as r')->leftJoin('app.people as p', static fn (JoinClause $j) => $j->on('p.org_id', '=', 'r.org_id')->on('p.id', '=', 'r.person_id'))
            ->orderBy('r.number')->get(['r.number', 'r.expense_date', 'r.kind', 'r.description', 'r.km', 'r.amount_cents', 'r.status', 'r.paid_on', 'r.tx_id', 'p.first_name', 'p.last_name', 'p.anonymized_at']) as $r) {
            $person = ($r->anonymized_at ?? null) !== null ? 'Persona anonimizzata' : trim($s($r->first_name ?? '').' '.$s($r->last_name ?? ''));
            $rows[] = [$s($r->number ?? ''), $person, substr($s($r->expense_date ?? ''), 0, 10), $kinds[$s($r->kind ?? '')] ?? '', $s($r->description ?? ''), $s($r->km ?? ''),
                Money::plain(is_numeric($r->amount_cents ?? null) ? (int) $r->amount_cents : 0), $labels[$s($r->status ?? '')] ?? '', substr($s($r->paid_on ?? ''), 0, 10), $s($r->tx_id ?? '')];
        }

        return ['rimborsi-volontari/rimborsi.csv' => Csv::build(['N.', 'Volontario', 'Data spesa', 'Tipo', 'Descrizione', 'Km', 'Importo', 'Stato', 'Pagato il', 'Movimento di prima nota'], $rows)];
    }
}
