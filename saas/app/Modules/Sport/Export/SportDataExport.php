<?php

declare(strict_types=1);

namespace App\Modules\Sport\Export;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\Sport\Rules\Expiry;
use App\Modules\Sport\Services\AffiliationService;
use App\Modules\Sport\Services\InsuranceService;

/** Affiliazioni agli enti e tessere dei soci, nell'esportazione completa («cliente che va via»). */
final readonly class SportDataExport implements DataExport
{
    public function __construct(private AffiliationService $service, private InsuranceService $insurance) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewPeople)) {
            return [];
        }
        $files = [];
        $rows = [];
        foreach ($this->service->affiliations() as $a) {
            $rows[] = [$a['body_name'], $a['code'], $a['disciplines'], $a['season'], $a['expires_on'] === null ? '' : Expiry::itDate($a['expires_on']),
                $a['cost_cents'] === null ? '' : Money::plain($a['cost_cents']), Expiry::label($a['status'])];
        }
        if ($rows !== []) {
            $files['sport/affiliazioni.csv'] = Csv::build(['Ente', 'Codice di affiliazione', 'Discipline', 'Stagione', 'Scade il', 'Costo', 'Stato'], $rows);
        }
        $rows = [];
        foreach ($this->service->cards() as $c) {
            $rows[] = [$c['person'], $c['body_name'], $c['card_number'], $c['card_type'], $c['season'], $c['issued_on'] === null ? '' : Expiry::itDate($c['issued_on']),
                $c['expires_on'] === null ? '' : Expiry::itDate($c['expires_on']), $c['cost_cents'] === null ? '' : Money::plain($c['cost_cents']), Expiry::label($c['status'])];
        }
        if ($rows !== []) {
            $files['sport/tessere.csv'] = Csv::build(['Persona', 'Ente', 'Numero tessera', 'Tipo tessera', 'Stagione', 'Data', 'Scade il', 'Costo', 'Stato'], $rows);
        }

        $rows = [];
        foreach ($this->insurance->policies() as $p) {
            $rows[] = [$p['person'], $p['company'], $p['policy_no'], Expiry::itDate($p['valid_from']), Expiry::itDate($p['valid_to']), $p['notes']];
        }
        if ($rows !== []) {
            $files['sport/assicurazioni.csv'] = Csv::build(['Persona', 'Compagnia', 'Numero polizza', 'Dal', 'Al', 'Note'], $rows);
        }

        return $files;
    }
}
