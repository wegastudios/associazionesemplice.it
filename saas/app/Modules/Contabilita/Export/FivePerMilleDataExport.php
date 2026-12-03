<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Export;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Fiscal\FivePerMilleService;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Documenti\Contracts\Csv;

/** Il registro del 5 per mille nell'esportazione completa, solo con l'add-on attivo (un add-on tolto non si esporta). */
final readonly class FivePerMilleDataExport implements DataExport
{
    public function __construct(private FivePerMilleService $fpm) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewAccounting) || ! $this->fpm->enabled()) {
            return [];
        }
        $rows = [];
        foreach ($this->fpm->all() as $r) {
            $rows[] = [(string) $r['tax_year'], Money::plain($r['amount_cents']), (string) $r['choices'], $r['received_on'], $r['reported_on'] ?? '', $r['report_notes'] ?? '',
                $r['sent_on'] ?? '', $r['published_on'] ?? '', $r['published_url'] ?? ''];
        }
        if ($rows === []) {
            return [];
        }

        return ['fiscale/cinque-per-mille.csv' => Csv::build(['Anno di imposta', 'Importo', 'Scelte', 'Accreditato il', 'Rendiconto del', 'Utilizzo', 'Trasmesso il', 'Pubblicato il', 'Pagina'], $rows)];
    }
}
