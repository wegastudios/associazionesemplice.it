<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Rules;

use App\Modules\Fatturazione\Data\Invoice;

/**
 * Riepilogo IVA e totale di una fattura, in centesimi. Una riga di riepilogo per ogni coppia aliquota e natura;
 * l'imposta si calcola sull'imponibile del gruppo (non riga per riga), come chiede lo schema.
 */
final class InvoiceTotals
{
    /** Nature senza IVA a cui si applica il bollo (esenti, escluse, non soggette, non imponibili). Da far controllare ai consulenti. */
    private const STAMP_NATURES = ['N1', 'N2.1', 'N2.2', 'N3.1', 'N3.2', 'N3.3', 'N3.4', 'N3.5', 'N3.6', 'N4'];

    /** Soglia oltre la quale il bollo è dovuto: 77,47 € (DPR 642/1972, tabella art. 13). */
    public const STAMP_THRESHOLD_CENTS = 7747;

    /** Importo del bollo: 2 €. */
    public const STAMP_CENTS = 200;

    /**
     * @return list<array{rate: int, nature: ?string, taxable: int, tax: int, reference: ?string}>
     */
    public static function summary(Invoice $invoice): array
    {
        $groups = [];
        foreach ($invoice->lines as $line) {
            $key = $line->vatRate.'|'.($line->nature ?? '');
            $groups[$key] ??= ['rate' => $line->vatRate, 'nature' => $line->nature, 'taxable' => 0, 'tax' => 0, 'reference' => null];
            $groups[$key]['taxable'] += $line->totalCents();
            $groups[$key]['reference'] ??= $line->legalReference;
        }
        ksort($groups);
        $rows = [];
        foreach ($groups as $g) {
            $g['tax'] = Amounts::roundDiv($g['taxable'] * $g['rate'], 100);
            $rows[] = $g;
        }

        return $rows;
    }

    /** Totale del documento: imponibili più imposte. */
    public static function total(Invoice $invoice): int
    {
        $total = 0;
        foreach (self::summary($invoice) as $row) {
            $total += $row['taxable'] + $row['tax'];
        }

        return $total;
    }

    /** Somma delle righe senza IVA a cui si applica il bollo. */
    public static function stampBase(Invoice $invoice): int
    {
        $sum = 0;
        foreach (self::summary($invoice) as $row) {
            if ($row['nature'] !== null && in_array($row['nature'], self::STAMP_NATURES, true)) {
                $sum += $row['taxable'];
            }
        }

        return $sum;
    }

    /** Il bollo è dovuto quando le righe senza IVA superano 77,47 €. */
    public static function stampRequired(Invoice $invoice, ?InvoiceLimits $limits = null): bool
    {
        return self::stampBase($invoice) > ($limits->stampThreshold ?? self::STAMP_THRESHOLD_CENTS);
    }
}
