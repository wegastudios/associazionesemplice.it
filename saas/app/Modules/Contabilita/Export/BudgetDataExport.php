<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Export;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Rules\BudgetRules;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Documenti\Contracts\Csv;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\JoinClause;

/**
 * I preventivi nell'esportazione completa: una riga per voce. Solo con la Tesoreria attiva: un add-on tolto non si esporta
 * più (decisione del titolare del 2/12/2026); il consuntivo si ricava dalla prima nota, che si esporta a parte.
 */
final readonly class BudgetDataExport implements DataExport
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AddOns $features,
    ) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewAccounting) || ! $this->features->enabled(Feature::Budget)) {
            return [];
        }
        $c = $this->db->connection($this->context->require()->connection);
        if (! $c->table('app.budgets')->exists()) {
            return [];
        }
        $s = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $statuses = BudgetRules::statuses();
        $rows = [];
        foreach ($c->table('app.budgets as b')
            ->leftJoin('app.budget_lines as l', static fn (JoinClause $j) => $j->on('l.org_id', '=', 'b.org_id')->on('l.budget_id', '=', 'b.id'))
            ->leftJoin('app.categories as k', static fn (JoinClause $j) => $j->on('k.org_id', '=', 'l.org_id')->on('k.id', '=', 'l.category_id'))
            ->orderBy('b.year')->orderBy('l.type')->orderBy('k.name')
            ->get(['b.year', 'b.title', 'b.status', 'b.approved_on', 'b.approved_by', 'k.name', 'l.type', 'l.planned_cents', 'l.notes']) as $r) {
            $type = ['income' => 'Entrata', 'expense' => 'Uscita'][$s($r->type ?? '')] ?? '';
            $rows[] = [$s($r->year ?? ''), $s($r->title ?? ''), $statuses[$s($r->status ?? '')] ?? '', substr($s($r->approved_on ?? ''), 0, 10), $s($r->approved_by ?? ''),
                $s($r->name ?? ''), $type,
                is_numeric($r->planned_cents ?? null) ? Money::plain((int) $r->planned_cents) : '', $s($r->notes ?? '')];
        }

        return ['tesoreria/preventivi.csv' => Csv::build(['Anno fiscale', 'Titolo', 'Stato', 'Approvato il', 'Approvato da', 'Voce', 'Tipo', 'Previsto', 'Note'], $rows)];
    }
}
