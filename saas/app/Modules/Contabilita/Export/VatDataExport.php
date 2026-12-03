<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Export;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Fiscal\VatRegisters;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Documenti\Contracts\Csv;

/** Le liquidazioni IVA chiuse nell'esportazione completa, solo con l'add-on attivo (un add-on tolto non si esporta). */
final readonly class VatDataExport implements DataExport
{
    public function __construct(private VatRegisters $vat) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewAccounting) || ! $this->vat->enabled()) {
            return [];
        }
        $m = static fn (mixed $v): string => Money::plain(is_numeric($v) ? (int) $v : 0);
        $rows = [];
        foreach ($this->vat->allClosed() as $r) {
            $rows[] = [(string) $r['year'], (string) $r['period'], $r['regime'] === 'quarterly' ? 'trimestrale' : 'mensile', (string) $r['period_from'], (string) $r['period_to'],
                $m($r['sales_vat']), $m($r['fees_vat']), $m($r['purchases_vat']), $m($r['carried_in']), $m($r['interest']), $m($r['payable']), $m($r['carried_out']),
                (string) $r['due_on'], (string) ($r['paid_on'] ?? '')];
        }
        if ($rows === []) {
            return [];
        }

        return ['fiscale/liquidazioni-iva.csv' => Csv::build(['Anno', 'Periodo', 'Periodicità', 'Dal', 'Al', 'IVA vendite', 'IVA corrispettivi', 'IVA acquisti',
            'Dal periodo prima', 'Interessi (solo liquidazioni chiuse prima del 3/12/2026)', 'Saldo a debito (indicativo)', 'Al periodo dopo', 'Scadenza', 'Versata il'], $rows)];
    }
}
