<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Services;

use App\Modules\Documenti\Contracts\Pdf;
use App\Modules\Fatturazione\Data\Invoice;
use App\Modules\Fatturazione\Data\Party;
use App\Modules\Fatturazione\Rules\InvoiceLimits;
use App\Modules\Fatturazione\Rules\InvoiceTotals;

/**
 * Copia di cortesia in PDF di una fattura emessa, ricavata dai dati con cui è stata emessa (non dall'XML). NON è il documento
 * fiscale: vale il file XML trasmesso allo SDI, e il foglio lo dice. Da far controllare ai consulenti (valore della copia, diciture).
 */
final class InvoicePdf
{
    public function render(Invoice $invoice, ?InvoiceLimits $limits = null): string
    {
        $pdf = new Pdf;
        $w = $pdf->width;
        $title = $invoice->type === 'TD04' ? 'NOTA DI CREDITO' : 'FATTURA';
        $pdf->text(50, 60, self::party($invoice->seller), 15, true);
        $y = 76.0;
        foreach (self::address($invoice->seller) as $line) {
            $pdf->text(50, $y, $line, 9);
            $y += 12;
        }
        $pdf->text($w - 50, 60, $title.' N. '.$invoice->number, 15, true, 'R');
        $pdf->text($w - 50, 78, 'del '.self::date($invoice->date), 10, false, 'R');
        if ($invoice->relatedNumber !== null) {
            $pdf->text($w - 50, 92, 'Rettifica la fattura '.$invoice->relatedNumber.($invoice->relatedDate !== null ? ' del '.self::date($invoice->relatedDate) : ''), 9, false, 'R');
        }
        $y = max($y, 100.0) + 14;
        $pdf->line(50, $y, $w - 50, $y, 1.0);
        $y += 22;
        $pdf->text(50, $y, 'Cliente', 9, true);
        $y += 14;
        $pdf->text(50, $y, self::party($invoice->buyer), 11, true);
        $y += 14;
        foreach (self::address($invoice->buyer) as $line) {
            $pdf->text(50, $y, $line, 9);
            $y += 12;
        }
        $y += 16;

        $pdf->rect(50, $y - 11, $w - 100, 16);
        $pdf->text(54, $y, 'Descrizione', 9, true);
        $pdf->text(335, $y, 'Q.tà', 9, true, 'R');
        $pdf->text(415, $y, 'Prezzo', 9, true, 'R');
        $pdf->text(460, $y, 'IVA', 9, true, 'R');
        $pdf->text($w - 54, $y, 'Importo', 9, true, 'R');
        $y += 18;
        foreach ($invoice->lines as $line) {
            $wrapped = Pdf::wrap($line->description, 250, 9);
            $pdf->text(54, $y, $wrapped[0] ?? '', 9);
            $pdf->text(335, $y, rtrim(rtrim(number_format($line->quantityMilli / 1000, 3, ',', ''), '0'), ','), 9, false, 'R');
            $pdf->text(415, $y, self::euro($line->unitPriceCents), 9, false, 'R');
            $pdf->text(460, $y, $line->vatRate === 0 ? ($line->nature ?? '0%') : $line->vatRate.'%', 9, false, 'R');
            $pdf->text($w - 54, $y, self::euro($line->totalCents()), 9, false, 'R');
            $y += 13;
            foreach (array_slice($wrapped, 1) as $more) {
                $pdf->text(54, $y, $more, 9);
                $y += 12;
            }
            if ($y > 740) {
                $pdf->addPage();
                $y = 60.0;
            }
        }
        $pdf->line(50, $y - 4, $w - 50, $y - 4);
        $y += 14;
        foreach (InvoiceTotals::summary($invoice) as $row) {
            $label = $row['rate'] > 0 ? 'Imponibile IVA '.$row['rate'].'%' : 'Operazione senza IVA ('.($row['nature'] ?? '').')';
            $pdf->text(335, $y, $label, 9, false, 'R');
            $pdf->text($w - 54, $y, self::euro($row['taxable']), 9, false, 'R');
            $y += 12;
            if ($row['rate'] > 0) {
                $pdf->text(335, $y, 'IVA '.$row['rate'].'%', 9, false, 'R');
                $pdf->text($w - 54, $y, self::euro($row['tax']), 9, false, 'R');
                $y += 12;
            } elseif ($row['reference'] !== null && $row['reference'] !== '') {
                foreach (Pdf::wrap($row['reference'], 300, 8) as $ref) {
                    $pdf->text($w - 54, $y, $ref, 8, false, 'R');
                    $y += 11;
                }
            }
        }
        if ($invoice->stampDuty) {
            $pdf->text(335, $y, 'Bollo assolto in modo virtuale', 9, false, 'R');
            $pdf->text($w - 54, $y, self::euro($limits->stampAmount ?? InvoiceTotals::STAMP_CENTS), 9, false, 'R');
            $y += 12;
        }
        $y += 6;
        $pdf->text(335, $y, 'Totale documento', 11, true, 'R');
        $pdf->text($w - 54, $y, self::euro(InvoiceTotals::total($invoice)), 11, true, 'R');
        $y += 26;
        if ($invoice->payment !== null) {
            $pdf->text(50, $y, 'Pagamento: '.self::paymentMode($invoice->payment->mode).($invoice->payment->dueDate !== null ? ' entro il '.self::date($invoice->payment->dueDate) : ''), 9);
            $y += 12;
            if ($invoice->payment->iban !== null && $invoice->payment->iban !== '') {
                $pdf->text(50, $y, 'IBAN: '.$invoice->payment->iban, 9);
                $y += 12;
            }
        }
        foreach ($invoice->notes as $note) {
            foreach (Pdf::wrap($note, $w - 100, 9) as $line) {
                $pdf->text(50, $y, $line, 9);
                $y += 12;
            }
        }
        $pdf->text($w / 2, 800, 'Copia di cortesia: il documento valido ai fini fiscali è il file XML trasmesso allo SDI.', 8, false, 'C');

        return $pdf->output();
    }

    private static function party(Party $p): string
    {
        $name = $p->name !== null && $p->name !== '' ? $p->name : trim(($p->firstName ?? '').' '.($p->lastName ?? ''));

        return $name;
    }

    /** @return list<string> */
    private static function address(Party $p): array
    {
        $lines = [trim($p->street.' '.($p->streetNumber ?? '')), trim($p->zip.' '.$p->city.($p->province !== null && $p->province !== '' ? ' ('.$p->province.')' : ''))];
        if ($p->vatId !== null && $p->vatId !== '') {
            $lines[] = 'P. IVA '.$p->country.$p->vatId;
        }
        if ($p->fiscalCode !== null && $p->fiscalCode !== '') {
            $lines[] = 'C.F. '.$p->fiscalCode;
        }

        return array_values(array_filter($lines, static fn (string $l): bool => $l !== ''));
    }

    private static function euro(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.').' €';
    }

    private static function date(string $ymd): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m) === 1 ? "{$m[3]}/{$m[2]}/{$m[1]}" : $ymd;
    }

    private static function paymentMode(string $code): string
    {
        return ['MP01' => 'contanti', 'MP05' => 'bonifico', 'MP08' => 'carta di pagamento', 'MP12' => 'RIBA', 'MP19' => 'SEPA Direct Debit'][$code] ?? $code;
    }
}
