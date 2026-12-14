<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Receipts;

use App\Modules\Attivita\Contracts\Activities;
use App\Modules\Contabilita\Contracts\AnnualStatements;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Documenti\Contracts\Pdf;
use App\Modules\Soci\Contracts\People;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Attestazione annuale dei versamenti, come il Receipts::statement del plugin: incassi non annullati dell'anno solare con
 * pagatore la persona (o, senza pagatore, a suo nome), una riga per incasso, i totali per gruppo e il totale.
 */
final readonly class AnnualStatementService implements AnnualStatements
{
    private const GROUPS = ['membership' => 'Quote associative', 'activity_fee' => 'Contributi per attività ed eventi', 'donation' => 'Erogazioni liberali'];

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private People $people,
        private Activities $activities,
        private ReceiptPdf $receipts,
    ) {}

    public function years(string $personId): array
    {
        if (! Str::isUuid($personId)) {
            return [];
        }
        $years = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT DISTINCT extract(year FROM tx_date)::int AS y FROM app.transactions
            WHERE type = 'income' AND voided_at IS NULL AND COALESCE(payer_person_id, person_id) = ?::uuid ORDER BY y DESC
        SQL, [$personId]) as $r) {
            if (is_object($r) && is_numeric($r->y ?? null)) {
                $years[] = (int) $r->y;
            }
        }

        return $years;
    }

    public function pdf(string $personId, int $year): array
    {
        $person = Str::isUuid($personId) ? $this->people->card($personId) : null;
        if ($person === null) {
            throw new LedgerError('Persona non trovata.');
        }
        $rows = $this->connection()->table('app.transactions as t')->join('app.categories as c', 'c.id', '=', 't.category_id')
            ->where('t.type', 'income')->whereNull('t.voided_at')->whereRaw('COALESCE(t.payer_person_id, t.person_id) = ?::uuid', [$personId])
            ->whereBetween('t.tx_date', [$year.'-01-01', $year.'-12-31'])->orderBy('t.tx_date')->orderBy('t.created_at')->orderBy('t.id')
            ->get(['t.tx_date', 't.amount_cents', 't.description', 't.person_id', 't.activity_id', 'c.name as category', 'c.kind']);
        if ($rows->isEmpty()) {
            throw new LedgerError('Nessun versamento nel '.$year.'.');
        }
        $activities = $this->activities->names(array_values(array_unique(array_filter(array_map(static fn (object $r): ?string => is_string($r->activity_id ?? null) ? $r->activity_id : null, $rows->all())))));
        $beneficiaries = [];

        $pdf = new Pdf;
        $w = $pdf->width;
        $y = $this->receipts->header($pdf, $this->receipts->org());
        $pdf->text(50, $y, 'ATTESTAZIONE DEI VERSAMENTI · ANNO '.$year, 14, true);
        $y += 24;
        $name = trim($person['first_name'].' '.$person['last_name']);
        foreach (Pdf::wrap('Si attesta che '.$name.(($person['tax_code'] ?? '') !== '' ? ' (C.F. '.$person['tax_code'].')' : '').' ha versato nel '.$year.':', $w - 100, 11) as $l) {
            $pdf->text(50, $y, $l, 11);
            $y += 15;
        }
        $y += 13;
        $head = static function (Pdf $pdf, float $y) use ($w): float {
            $pdf->rect(50, $y - 12, $w - 100, 20);
            $pdf->text(56, $y + 2, 'Data', 10, true);
            $pdf->text(120, $y + 2, 'Descrizione', 10, true);
            $pdf->text($w - 56, $y + 2, 'Importo', 10, true, 'R');

            return $y + 24;
        };
        $y = $head($pdf, $y);
        $sums = [];
        $total = 0;
        foreach ($rows as $r) {
            if ($y > 740) {
                $pdf->addPage();
                $y = $head($pdf, 70);
            }
            $cents = is_numeric($r->amount_cents ?? null) ? (int) $r->amount_cents : 0;
            $total += $cents;
            $group = self::GROUPS[is_string($r->kind ?? null) ? $r->kind : ''] ?? 'Altri versamenti';
            $sums[$group] = ($sums[$group] ?? 0) + $cents;
            $what = trim(is_string($r->description ?? null) ? $r->description : '');
            $what = $what !== '' ? $what : (is_string($r->category ?? null) ? $r->category : '');
            $activity = is_string($r->activity_id ?? null) ? ($activities[$r->activity_id] ?? null) : null;
            if ($activity !== null && ! str_contains($what, $activity)) {
                $what .= ', '.$activity;
            }
            $for = is_string($r->person_id ?? null) ? $r->person_id : null;
            if ($for !== null && $for !== $personId) {
                $beneficiaries[$for] ??= ($c = $this->people->card($for)) === null ? '' : trim($c['first_name'].' '.$c['last_name']);
                $what .= $beneficiaries[$for] !== '' ? ', per '.$beneficiaries[$for] : '';
            }
            $date = is_string($r->tx_date ?? null) ? substr($r->tx_date, 0, 10) : '';
            foreach (Pdf::wrap($what, $w - 230, 10) as $i => $l) {
                if ($i === 0) {
                    $pdf->text(56, $y, date('d/m/Y', (int) strtotime($date)), 10);
                    $pdf->text($w - 56, $y, Money::format($cents), 10, false, 'R');
                }
                $pdf->text(120, $y, $l, 10);
                $y += 13;
            }
            $y += 2;
        }
        if ($y > 640) {
            $pdf->addPage();
            $y = 80;
        }
        $pdf->line(50, $y - 4, $w - 50, $y - 4);
        $y += 14;
        foreach ($sums as $group => $cents) {
            $pdf->text(56, $y, $group, 11);
            $pdf->text($w - 56, $y, Money::format($cents), 11, false, 'R');
            $y += 16;
        }
        $pdf->text(56, $y + 4, 'Totale versato nel '.$year, 12, true);
        $pdf->text($w - 56, $y + 4, Money::format($total), 12, true, 'R');
        $y += 50;
        $pdf->text(50, $y, 'Emessa il '.now('Europe/Rome')->format('d/m/Y'), 10);
        $pdf->text($w - 60, $y, 'Per l\'associazione', 10, false, 'R');
        $pdf->line($w - 230, $y + 34, $w - 60, $y + 34);

        $who = (string) preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($person['last_name'])));

        return ['pdf' => $pdf->output(), 'filename' => 'attestazione-'.$year.'-'.($who !== '' ? $who : 'persona').'.pdf', 'total' => $total];
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
