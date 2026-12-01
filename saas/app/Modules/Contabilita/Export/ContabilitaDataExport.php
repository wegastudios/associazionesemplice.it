<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Export;

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Import\LedgerExport;
use App\Modules\Contabilita\Ledger\StatementSnapshots;
use App\Modules\Contabilita\Ledger\TransactionAttachments;
use App\Modules\Contabilita\Rules\AttachmentRules;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Documenti\Contracts\Csv;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/** Prima nota completa (anche gli stornati), conti, voci, esercizi, ricevute, dati dell'ente. */
final readonly class ContabilitaDataExport implements DataExport
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private LedgerExport $ledger,
        private StatementSnapshots $snapshots,
        private TransactionAttachments $attachments,
    ) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewAccounting)) {
            return [];
        }
        $s = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $money = static fn (mixed $v): string => is_numeric($v) ? Money::plain((int) $v) : '';
        // La prima nota completa è il file più grosso: si produce solo quando va nell'archivio.
        $files = ['contabilita/prima-nota.csv' => fn (): string => $this->ledger->csv(null, true)['csv']];

        $rows = [];
        foreach ($this->db()->table('app.accounts as a')->leftJoin('app.account_balances as b', 'b.account_id', '=', 'a.id')->orderBy('a.sort_order')->get(['a.name', 'a.type', 'a.opening_cents', 'b.balance_cents', 'a.closed_at']) as $a) {
            $rows[] = [$s($a->name ?? ''), $s($a->type ?? ''), $money($a->opening_cents ?? null), $money($a->balance_cents ?? null), ($a->closed_at ?? null) !== null ? 'sì' : ''];
        }
        $files['contabilita/conti.csv'] = Csv::build(['Conto', 'Tipo', 'Saldo di partenza', 'Saldo attuale', 'Chiuso'], $rows);

        $rows = [];
        foreach ($this->db()->table('app.categories')->orderBy('sort_order')->get(['name', 'kind', 'fiscal_group', 'deleted_at']) as $c) {
            $rows[] = [$s($c->name ?? ''), CategoryKind::tryFrom($s($c->kind ?? ''))?->label() ?? $s($c->kind ?? ''), $s($c->fiscal_group ?? ''), ($c->deleted_at ?? null) !== null ? 'sì' : ''];
        }
        $files['contabilita/voci.csv'] = Csv::build(['Voce', 'Natura', 'Rendiconto', 'Tolta'], $rows);

        $rows = [];
        foreach ($this->db()->table('app.fiscal_years')->orderBy('year')->get(['year', 'starts_on', 'ends_on', 'status']) as $y) {
            $rows[] = [$s($y->year ?? ''), $s($y->starts_on ?? ''), $s($y->ends_on ?? ''), ($y->status ?? '') === 'closed' ? 'chiuso' : 'aperto'];
        }
        $files['contabilita/anni-fiscali.csv'] = Csv::build(['Anno fiscale', 'Dal', 'Al', 'Stato'], $rows);

        $rows = [];
        foreach ($this->db()->table('app.receipts as r')->leftJoin('app.people as p', 'p.id', '=', 'r.payer_person_id')->orderBy('r.year')->orderBy('r.number')
            ->get(['r.number', 'r.year', 'r.issued_on', 'p.last_name', 'p.first_name', 'r.total_cents', 'r.voided_at', 'r.void_reason']) as $r) {
            $rows[] = [$s($r->number ?? '').'/'.$s($r->year ?? ''), $s($r->issued_on ?? ''), trim($s($r->last_name ?? '').' '.$s($r->first_name ?? '')), $money($r->total_cents ?? null),
                ($r->voided_at ?? null) !== null ? 'annullata: '.$s($r->void_reason === 'Stornato' ? 'Annullato' : ($r->void_reason ?? '')) : ''];
        }
        $files['contabilita/ricevute.csv'] = Csv::build(['Numero', 'Data', 'Ricevuto da', 'Totale', 'Annullata'], $rows);

        $rows = [];
        foreach ($this->db()->table('app.settings')->where('key', 'like', 'ente.%')->orderBy('key')->get(['key', 'value']) as $e) {
            $v = json_decode($s($e->value ?? 'null'), true);
            $rows[] = [substr($s($e->key ?? ''), 5), is_scalar($v) ? (string) $v : ''];
        }
        $files['contabilita/dati-ente.csv'] = Csv::build(['Dato', 'Valore'], $rows);

        // Fondi per i rimborsi ai volontari (passo E1) e le loro voci.
        $rows = [];
        foreach ($this->db()->table('app.funds as f')->leftJoin('app.people as p', 'p.id', '=', 'f.person_id')->leftJoin('app.activities as a', 'a.id', '=', 'f.activity_id')
            ->orderBy('f.created_at')->get(['f.name', 'a.name as activity', 'p.last_name', 'p.first_name', 'f.created_at', 'f.closed_at']) as $f) {
            $rows[] = [$s($f->name ?? ''), $s($f->activity ?? ''), trim($s($f->last_name ?? '').' '.$s($f->first_name ?? '')), substr($s($f->created_at ?? ''), 0, 10), substr($s($f->closed_at ?? ''), 0, 10)];
        }
        $files['contabilita/fondi.csv'] = Csv::build(['Fondo', 'Attività', 'Da rimborsare a', 'Creato il', 'Chiuso il'], $rows);
        $rows = [];
        $kinds = ['share' => 'Accantonato', 'release' => 'Liberato', 'payout' => 'Liquidato', 'expire' => 'Scaduti', 'revive' => 'Riattivati'];
        foreach ($this->db()->table('app.fund_entries as e')->join('app.funds as f', 'f.id', '=', 'e.fund_id')->leftJoin('app.transactions as t', 't.id', '=', 'e.tx_id')
            ->orderBy('e.entry_date')->orderBy('e.created_at')->get(['f.name', 'e.entry_date', 'e.kind', 'e.cents', 'e.coins', 'e.note', 't.voided_at']) as $e) {
            $rows[] = [$s($e->name ?? ''), $s($e->entry_date ?? ''), $kinds[$s($e->kind ?? '')] ?? '', $money($e->cents ?? null), $s($e->coins ?? ''), $s($e->note ?? ''),
                ($e->voided_at ?? null) !== null ? 'incasso annullato' : ''];
        }
        $files['contabilita/fondi-voci.csv'] = Csv::build(['Fondo', 'Data', 'Movimento', 'Importo', 'Moneta interna', 'Nota', 'Non conta'], $rows);
        // I fondi com'erano alla chiusura di ogni anno fiscale, tutte le versioni.
        $snaps = [];
        foreach ($this->db()->table('app.fund_snapshots')->orderBy('fiscal_year')->orderBy('version')->get(['fiscal_year', 'version', 'rows', 'created_at', 'superseded_at']) as $x) {
            $snaps[] = ['fiscal_year' => $x->fiscal_year ?? null, 'version' => $x->version ?? null, 'created_at' => $x->created_at ?? null, 'superseded_at' => $x->superseded_at ?? null,
                'rows' => json_decode($s($x->rows ?? '[]'), true)];
        }
        $files['contabilita/fondi-anni-fiscali-chiusi.json'] = json_encode($snaps, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';

        // Allegati dei movimenti (passo E9a), anche quelli tolti e anche con la funzione spenta: c'è il file solo se ce ne sono.
        if ($this->attachments->any()) {
            $files['contabilita/allegati-prima-nota.csv'] = function () use ($money): string {
                $rows = [];
                foreach ($this->attachments->exportRows() as $r) {
                    $a = $r['attachment'];
                    $rows[] = [$r['date'], $r['description'], $money($r['cents']), AttachmentRules::displayName($a->file_name), (string) $a->file_size, $a->file_sha256,
                        $a->created_at?->setTimezone('Europe/Rome')->format('Y-m-d H:i') ?? '', $a->removed_at?->setTimezone('Europe/Rome')->format('Y-m-d H:i') ?? ''];
                }

                return Csv::build(['Data movimento', 'Descrizione movimento', 'Importo', 'File', 'Dimensione (byte)', 'Impronta SHA-256', 'Aggiunto il', 'Tolto il'], $rows);
            };
        }

        // Il rendiconto di ogni esercizio chiuso com'era alla chiusura, tutte le versioni (anche quelle superate da una riapertura).
        $files['contabilita/rendiconti-anni-fiscali-chiusi.json'] = json_encode($this->snapshots->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';

        return $files;
    }

    private function db(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
