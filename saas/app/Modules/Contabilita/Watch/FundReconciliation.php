<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Watch;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Rules\FundWatchRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\Documenti\Contracts\Pdf;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Quadratura per persona (dal plugin, FundReconciliation, passo E9c): per l'anno fiscale, quanto è stato rimborsato dai
 * fondi a ogni volontario o consigliere e quante spese documentate sono attribuite ai suoi fondi. Chi ha avuto rimborsi
 * deve trovarsi con le spese sostenute: a fine anno la chiusura lo controlla (impostazione `watch_close_mode`).
 *
 * @phpstan-type Recon array{person_id: string, name: string, reimbursed: int, documented: int, diff: int, status: string}
 */
final readonly class FundReconciliation
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private ExpenseFundService $expenses,
        private WatchSettings $settings,
        private Approvals $approvals,
    ) {}

    /** @return array{0: string, 1: string}|null primo e ultimo giorno dell'anno fiscale, o null se non esiste */
    public function range(int $year): ?array
    {
        $r = $this->connection()->table('app.fiscal_years')->where('year', $year)->first(['starts_on', 'ends_on']);
        if ($r === null) {
            return null;
        }
        $v = Row::of($r);

        return [substr(Row::text($v, 'starts_on'), 0, 10), substr(Row::text($v, 'ends_on'), 0, 10)];
    }

    /**
     * Le righe del prospetto di un anno fiscale.
     *
     * @return list<Recon>
     */
    public function rows(int $year): array
    {
        $range = $this->range($year);
        if ($range === null) {
            return [];
        }
        [$from, $to] = $range;
        $reimbursed = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT f.person_id, sum(e.cents) AS cents
            FROM app.fund_entries e
            JOIN app.funds f ON f.org_id = e.org_id AND f.id = e.fund_id
            JOIN app.transactions t ON t.org_id = e.org_id AND t.id = e.tx_id AND t.voided_at IS NULL
            WHERE e.kind = 'payout' AND f.person_id IS NOT NULL AND e.entry_date BETWEEN ? AND ?
            GROUP BY f.person_id
        SQL, [$from, $to]) as $r) {
            $v = Row::of($r);
            $reimbursed[Row::text($v, 'person_id')] = Row::int($v, 'cents');
        }
        $documented = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT f.person_id, sum(x.cents) AS cents
            FROM app.expense_funds x
            JOIN app.funds f ON f.org_id = x.org_id AND f.id = x.fund_id
            JOIN app.transactions t ON t.org_id = x.org_id AND t.id = x.tx_id AND t.voided_at IS NULL
            WHERE x.undone_at IS NULL AND f.person_id IS NOT NULL AND t.tx_date BETWEEN ? AND ?
            GROUP BY f.person_id
        SQL, [$from, $to]) as $r) {
            $v = Row::of($r);
            $documented[Row::text($v, 'person_id')] = Row::int($v, 'cents');
        }
        $rows = FundWatchRules::reconcile($reimbursed, $documented, $this->settings->get('watch_recon_tolerance_cents'));
        $names = [];
        foreach ($this->connection()->table('app.people')->whereIn('id', array_column($rows, 'person_id'))->get(['id', 'first_name', 'last_name']) as $p) {
            $v = Row::of($p);
            $names[Row::text($v, 'id')] = Row::person(Row::str($v, 'first_name'), Row::str($v, 'last_name'));
        }

        return array_map(static fn (array $r): array => $r + ['name' => $names[$r['person_id']] ?? 'Persona eliminata'], $rows);
    }

    /** Comportamento della chiusura con rimborsi non documentati: 0 nessun controllo, 1 avviso, 2 conferma, 3 blocco. */
    public function mode(): int
    {
        return $this->expenses->enabled() ? $this->settings->get('watch_close_mode') : FundWatchRules::MODE_OFF;
    }

    /**
     * Le persone che bloccano (o fanno chiedere conferma): rimborsato oltre il documentato, salvo le discrepanze approvate.
     *
     * @return list<string> frasi con nome e importo
     */
    public function openItems(int $year): array
    {
        $out = [];
        foreach (FundWatchRules::gaps($this->rows($year), true) as $r) {
            if ($this->approvals->isApproved('recon_uncovered', $r['person_id'], $r['diff'])) {
                continue; // approvata a mano per il nuovo anno
            }
            $out[] = $r['name'].': rimborsati '.Money::format($r['reimbursed']).', documentati '.Money::format($r['documented']).' (scoperto '.Money::format($r['diff']).')';
        }

        return $out;
    }

    /** Il blocco della chiusura (comportamento «blocca»), o null. */
    public function blocker(int $year): ?string
    {
        if ($this->mode() !== FundWatchRules::MODE_BLOCK) {
            return null;
        }
        $items = $this->openItems($year);

        return $items === [] ? null : 'Chi ha avuto rimborsi non ha le spese documentate a copertura ('.implode('; ', $items).'): allega i documenti o attribuisci le spese ai fondi dalla pagina «Spese e fondi».';
    }

    /** @return list<string> con il comportamento «chiedi conferma», le persone da confermare */
    public function confirmations(int $year): array
    {
        return $this->mode() === FundWatchRules::MODE_CONFIRM ? $this->openItems($year) : [];
    }

    /** L'avviso (comportamento «solo avviso»), o null. */
    public function warning(int $year): ?string
    {
        if ($this->mode() !== FundWatchRules::MODE_WARN) {
            return null;
        }
        $items = $this->openItems($year);

        return $items === [] ? null : 'Chi ha avuto rimborsi non ha le spese documentate a copertura ('.implode('; ', $items).'): l\'anno si chiude comunque, ma conviene allegare i documenti o attribuire le spese ai fondi dalla pagina «Spese e fondi».';
    }

    // ---------- Esportazioni ----------

    /** @return list<list<string>> */
    private function table(int $year): array
    {
        return array_map(static fn (array $r): array => [$r['name'], Money::plain($r['reimbursed']), Money::plain($r['documented']), Money::plain($r['diff']),
            FundWatchRules::statusLabel($r['status'])], $this->rows($year));
    }

    public function csv(int $year): string
    {
        return Csv::build(['Persona', 'Rimborsato dai fondi', 'Spese documentate attribuite', 'Differenza', 'Situazione'], $this->table($year));
    }

    /** Il prospetto in PDF, da allegare al rendiconto. */
    public function pdf(int $year, string $orgName): string
    {
        $range = $this->range($year) ?? ['', ''];
        $pdf = new Pdf(true);
        $w = $pdf->width;
        $cols = [[50.0, 'Persona', 'L'], [340.0, 'Rimborsato dai fondi', 'R'], [450.0, 'Spese documentate attribuite', 'R'], [540.0, 'Differenza', 'R'], [556.0, 'Situazione', 'L']];
        $y = 50.0;
        $pdf->text(50, $y, $orgName, 14, true);
        $y += 20;
        $pdf->text(50, $y, 'Rimborsi e spese documentate per persona', 12, true);
        $y += 15;
        $pdf->text(50, $y, 'Anno fiscale '.$year.($range[0] !== '' ? ' ('.self::date($range[0]).' – '.self::date($range[1]).')' : ''), 10);
        $pdf->line(50, $y + 8, $w - 50, $y + 8, 1.0);
        $y += 28;
        $head = static function (Pdf $pdf, float $y) use ($cols): float {
            foreach ($cols as [$x, $label, $align]) {
                $pdf->text($x, $y, $label, 9, true, $align);
            }

            return $y + 14;
        };
        $y = $head($pdf, $y);
        $rows = $this->table($year);
        if ($rows === []) {
            $pdf->text(50, $y, 'Nessun rimborso né spesa documentata in questo anno fiscale.', 10);
            $y += 14;
        }
        foreach ($rows as $row) {
            if ($y > $pdf->height - 70) {
                $pdf->addPage();
                $y = $head($pdf, 50.0);
            }
            $pdf->text(50, $y, Pdf::fit($row[0], 230, 10), 10);
            $pdf->text(340, $y, $row[1], 10, false, 'R');
            $pdf->text(450, $y, $row[2], 10, false, 'R');
            $pdf->text(540, $y, $row[3], 10, false, 'R');
            $pdf->text(556, $y, Pdf::fit($row[4], $w - 606, 9), 9);
            $y += 15;
        }
        $y += 10;
        foreach (Pdf::wrap('Differenza = rimborsato − documentato. Positiva: rimborsi senza documentazione, da regolarizzare. Negativa: spese documentate non ancora rimborsate.', $w - 100, 9) as $line) {
            $pdf->text(50, $y, $line, 9);
            $y += 12;
        }

        return $pdf->output();
    }

    private static function date(string $d): string
    {
        return (new DateTimeImmutable($d))->format('d/m/Y');
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
