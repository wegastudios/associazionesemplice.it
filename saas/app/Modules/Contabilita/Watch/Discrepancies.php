<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Watch;

use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Rules\FundWatchRules;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Discrepanze da verificare a fine anno fiscale (dal plugin, Discrepancies, passo E9c), una per una: fondi non
 * documentati, spese documentate non rimborsate, volontari in credito, quadratura per persona, spese con beneficiario
 * senza fondo. Ognuna si può approvare a mano per portarla al nuovo anno (Approvals). Le voci del plugin sul preventivo e
 * sull'andamento del rendiconto non ci sono: nel gestionale quelle funzioni non esistono ancora.
 *
 * @phpstan-import-type Approval from Approvals
 *
 * @phpstan-type Item array{kind: string, ref: string, cents: int, desc: string, url: string, approved: bool, approval: Approval|null}
 */
final readonly class Discrepancies
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private ExpenseFundService $expenses,
        private FundReconciliation $reconciliation,
        private Approvals $approvals,
    ) {}

    /**
     * Tutte le discrepanze dell'anno fiscale, con lo stato di approvazione.
     *
     * @return list<Item>
     */
    public function all(int $year): array
    {
        $page = '/gestionale/fondi/spese';
        $recon = $page.'?anno='.$year.'#quadratura';
        $items = [];
        foreach ($this->expenses->undocumentedFunds() as $f) {
            $items[] = self::item('fund', $f['id'], $f['missing'], $f['name'], $page.'#fondi');
        }
        foreach ($this->expenses->uncoveredExpenses() as $r) {
            $items[] = self::item('expense', $r['id'], $r['remaining'], trim(self::date($r['tx_date']).' '.$r['description']), $page.'#spese');
        }
        foreach ($this->expenses->credits() as $c) {
            $items[] = self::item('credit', $c['person_id'], $c['credit'], $c['name'], $page.'#crediti');
        }
        foreach ($this->reconciliation->rows($year) as $r) {
            if ($r['status'] === FundWatchRules::RECON_UNCOVERED) {
                $items[] = self::item('recon_uncovered', $r['person_id'], $r['diff'], $r['name'], $recon);
            } elseif ($r['status'] === FundWatchRules::RECON_UNPAID) {
                $items[] = self::item('recon_unpaid', $r['person_id'], -$r['diff'], $r['name'], $recon);
            }
        }
        $range = $this->reconciliation->range($year);
        if ($range !== null) {
            foreach ($this->connection()->select(<<<'SQL'
                SELECT t.id, t.tx_date, t.description, t.amount_cents
                FROM app.transactions t
                WHERE t.voided_at IS NULL AND t.type = 'expense' AND NOT t.reversal AND t.person_id IS NOT NULL AND t.tx_date BETWEEN ? AND ?
                  AND NOT EXISTS (SELECT 1 FROM app.fund_entries e WHERE e.org_id = t.org_id AND e.tx_id = t.id AND e.kind = 'payout')
                  AND NOT EXISTS (SELECT 1 FROM app.expense_funds n WHERE n.org_id = t.org_id AND n.tx_id = t.id)
                ORDER BY t.tx_date, t.id
                LIMIT 200
            SQL, $range) as $r) {
                $v = Row::of($r);
                $items[] = self::item('unattached', Row::text($v, 'id'), Row::int($v, 'amount_cents'), trim(self::date(substr(Row::text($v, 'tx_date'), 0, 10)).' '.Row::text($v, 'description')),
                    '/gestionale/prima-nota?anno='.$year);
            }
        }
        $approved = $this->approvals->all();

        return array_map(static function (array $i) use ($approved): array {
            $a = $approved[$i['kind'].':'.$i['ref']] ?? null;
            $ok = $a !== null && $a['cents'] === $i['cents'];

            return $i + ['approved' => $ok, 'approval' => $ok ? $a : null];
        }, $items);
    }

    /**
     * Solo le discrepanze ancora da verificare.
     *
     * @return list<Item>
     */
    public function open(int $year): array
    {
        return array_values(array_filter($this->all($year), static fn (array $i): bool => ! $i['approved']));
    }

    /** Approva una discrepanza per portarla al nuovo anno: solo se c'è ancora, con quell'importo. */
    public function approve(string $kind, string $ref, int $cents, string $note, int $year): void
    {
        if (! isset(Approvals::LABELS[$kind]) || $ref === '') {
            throw new LedgerError('Discrepanza non riconosciuta.');
        }
        $found = false;
        foreach ($this->all($year) as $i) {
            $found = $found || ($i['kind'] === $kind && $i['ref'] === $ref && $i['cents'] === $cents);
        }
        if (! $found) {
            throw new LedgerError('La discrepanza è cambiata: ricarica la pagina e controllala di nuovo.');
        }
        $this->approvals->store($kind, $ref, $cents, $note, $year);
    }

    /**
     * Le discrepanze ancora da verificare raggruppate per tipo, per gli avvisi.
     *
     * @return list<array{label: string, count: int, url: string}>
     */
    public function grouped(int $year): array
    {
        $by = [];
        foreach ($this->open($year) as $i) {
            $g = $by[$i['kind']] ?? ['label' => Approvals::LABELS[$i['kind']] ?? $i['kind'], 'count' => 0, 'url' => $i['url']];
            $g['count']++;
            $by[$i['kind']] = $g;
        }

        return array_values($by);
    }

    /** @return array{kind: string, ref: string, cents: int, desc: string, url: string} */
    private static function item(string $kind, string $ref, int $cents, string $desc, string $url): array
    {
        return ['kind' => $kind, 'ref' => $ref, 'cents' => $cents, 'desc' => $desc, 'url' => $url];
    }

    private static function date(string $d): string
    {
        return strlen($d) === 10 ? substr($d, 8, 2).'/'.substr($d, 5, 2).'/'.substr($d, 0, 4) : $d;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
