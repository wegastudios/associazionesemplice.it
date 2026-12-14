<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Export;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\PersonDataExport;
use App\Modules\VitaAssociativa\Services\BoardService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * La parte della vita associativa nel fascicolo di una persona (dal Privacy::export del plugin): prestiti di beni,
 * votazioni a cui ha partecipato e scelte nel voto palese. Nel voto segreto la scelta non è registrata e non esce.
 */
final readonly class VitaAssociativaPersonData implements PersonDataExport
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    public function sections(string $personId): array
    {
        $c = $this->db();
        $s = static fn (mixed $v): ?string => is_scalar($v) ? (string) $v : null;

        $loans = [];
        foreach ($c->table('app.inventory_loans as l')->join('app.inventory_items as i', 'i.id', '=', 'l.item_id')->where('l.person_id', $personId)->orderBy('l.lent_on')
            ->get(['i.name', 'l.quantity', 'l.lent_on', 'l.due_on', 'l.returned_on', 'l.notes_out', 'l.notes_in']) as $r) {
            $loans[] = [
                'bene' => $s($r->name ?? null), 'pezzi' => is_numeric($r->quantity ?? null) ? (int) $r->quantity : 0, 'uscita' => $s($r->lent_on ?? null),
                'rientro_previsto' => $s($r->due_on ?? null), 'rientrato_il' => $s($r->returned_on ?? null), 'note_uscita' => $s($r->notes_out ?? null), 'note_rientro' => $s($r->notes_in ?? null),
            ];
        }

        $polls = [];
        foreach ($c->table('app.poll_voters as v')->join('app.polls as p', 'p.id', '=', 'v.poll_id')->where('v.person_id', $personId)->orderBy('v.voted_at')
            ->get(['p.title', 'p.secret', 'v.voted_at']) as $r) {
            $at = $s($r->voted_at ?? null);
            $polls[] = [
                'votazione' => $s($r->title ?? null),
                'segreta' => ($r->secret ?? false) === true ? 'sì (la scelta non è registrata)' : 'no',
                'votato_il' => $at === null ? null : (new DateTimeImmutable($at))->setTimezone(new DateTimeZone('Europe/Rome'))->format('Y-m-d H:i'),
            ];
        }

        $choices = [];
        foreach ($c->table('app.poll_votes as pv')->join('app.polls as p', 'p.id', '=', 'pv.poll_id')->join('app.poll_options as o', 'o.id', '=', 'pv.option_id')
            ->where('pv.person_id', $personId)->where('p.secret', false)->orderBy('p.opens_at')->orderBy('o.sort_order')
            ->get(['p.title', 'o.label']) as $r) {
            $choices[] = ['votazione' => $s($r->title ?? null), 'scelta' => $s($r->label ?? null)];
        }

        $role = $c->table('app.board_roles')->where('person_id', $personId)->value('role');

        return [
            'carica_nel_direttivo' => is_string($role) ? (BoardService::ROLES[$role] ?? $role) : null,
            'prestiti_di_beni' => $loans,
            'votazioni_a_cui_ha_partecipato' => $polls,
            'scelte_nelle_votazioni_palesi' => $choices,
        ];
    }

    private function db(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
