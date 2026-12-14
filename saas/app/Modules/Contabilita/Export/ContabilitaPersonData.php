<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Export;

use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\PersonDataExport;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

/**
 * La parte della contabilità nel fascicolo di una persona (dal Privacy::export del plugin): i pagamenti non annullati in cui
 * è la persona o chi ha pagato, e i suoi rimborsi da volontario. Niente file né codici: degli scontrini solo se c'è un file.
 */
final readonly class ContabilitaPersonData implements PersonDataExport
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

        $payments = [];
        foreach ($c->table('app.transactions as t')->join('app.categories as c', 'c.id', '=', 't.category_id')->leftJoin('app.activities as a', 'a.id', '=', 't.activity_id')
            ->whereNull('t.voided_at')->whereIn('t.type', ['income', 'expense'])
            ->where(static fn (Builder $q): Builder => $q->where('t.person_id', $personId)->orWhere('t.payer_person_id', $personId))
            ->orderBy('t.tx_date')->orderBy('t.id')
            ->get(['t.tx_date', 't.type', 't.amount_cents', 't.method', 'c.name as category', 't.description', 'a.name as activity']) as $r) {
            $method = $s($r->method ?? null);
            $payments[] = [
                'data' => substr((string) $s($r->tx_date ?? null), 0, 10),
                'tipo' => ($r->type ?? '') === 'income' ? 'entrata' : 'uscita',
                'importo_centesimi' => $i($r->amount_cents ?? null),
                'modalita' => $method === null ? null : (PaymentMethod::tryFrom($method)?->label() ?? $method),
                'voce' => $s($r->category ?? null),
                'descrizione' => $s($r->description ?? null),
                'attivita' => $s($r->activity ?? null),
            ];
        }

        $refunds = [];
        foreach ($c->table('app.volunteer_refunds')->where('person_id', $personId)->orderBy('expense_date')->orderBy('number')
            ->get(['number', 'kind', 'expense_date', 'description', 'km', 'amount_cents', 'status', 'decided_on', 'reject_reason', 'paid_on', 'file_path']) as $r) {
            $refunds[] = [
                'numero' => $i($r->number ?? null),
                'tipo' => match ($r->kind ?? null) {
                    'km' => 'chilometri', 'selfcert' => 'autocertificazione', default => 'spesa documentata'
                },
                'data_spesa' => $s($r->expense_date ?? null),
                'descrizione' => $s($r->description ?? null),
                'km' => is_numeric($r->km ?? null) ? (int) $r->km : null,
                'importo_centesimi' => $i($r->amount_cents ?? null),
                'stato' => $s($r->status ?? null),
                'deciso_il' => $s($r->decided_on ?? null),
                'motivo_rifiuto' => $s($r->reject_reason ?? null),
                'pagato_il' => $s($r->paid_on ?? null),
                'scontrino_allegato' => is_string($r->file_path ?? null),
            ];
        }

        return ['pagamenti' => $payments, 'rimborsi_volontario' => $refunds];
    }

    private function db(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
