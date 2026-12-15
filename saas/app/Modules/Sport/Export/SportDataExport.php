<?php

declare(strict_types=1);

namespace App\Modules\Sport\Export;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\Sport\Rules\Expiry;
use App\Modules\Sport\Rules\SportWorkRules;
use App\Modules\Sport\Services\AffiliationService;
use App\Modules\Sport\Services\InsuranceService;
use App\Modules\Sport\Services\ReimbursementService;
use App\Modules\Sport\Services\WorkService;

/** Affiliazioni agli enti e tessere dei soci, nell'esportazione completa («cliente che va via»). */
final readonly class SportDataExport implements DataExport
{
    public function __construct(private AffiliationService $service, private InsuranceService $insurance, private WorkService $work, private ReimbursementService $reimbursements) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewPeople)) {
            return [];
        }
        // Compensi, rapporti di lavoro e rimborsi ai volontari: solo a chi può «Emettere rimborsi», come nel plugin.
        $refunds = $operator->can(Ability::IssueRefunds);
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

        $rows = [];
        $roleLabels = $this->work->roleLabels();
        foreach ($refunds ? $this->work->contracts(AffiliationService::today()) : [] as $c) {
            $rows[] = [$c['person'], SportWorkRules::kinds()[$c['kind']] ?? $c['kind'], $roleLabels[$c['role']] ?? $c['role'], $c['role_detail'], Expiry::itDate($c['starts_on']),
                $c['ends_on'] === null ? '' : Expiry::itDate($c['ends_on']), $c['communicated_on'] === null ? '' : Expiry::itDate($c['communicated_on']), $c['fee_note']];
        }
        if ($rows !== []) {
            $files['sport/lavoro-rapporti.csv'] = Csv::build(['Persona', 'Tipo di rapporto', 'Figura', 'Dettaglio', 'Inizio', 'Fine', 'Comunicato il', 'Note sul compenso'], $rows);
        }
        $rows = [];
        foreach ($refunds ? $this->work->allPayments() : [] as $p) {
            $rows[] = [$p['person'], Expiry::itDate($p['paid_on']), Money::plain($p['gross_cents']), Money::plain($p['exempt_cents']), Money::plain($p['taxable_cents']),
                Money::plain($p['contribution_base_cents']), Money::plain($p['withholding_cents']), Money::plain($p['net_cents']), $p['notes']];
        }
        if ($rows !== []) {
            $files['sport/lavoro-compensi.csv'] = Csv::build(['Persona', 'Pagato il', 'Lordo', 'Parte esente', 'Parte imponibile', 'Base contributiva', 'Ritenuta', 'Netto', 'Note'], $rows);
        }

        $rows = [];
        foreach ($refunds ? $this->reimbursements->rows() : [] as $r) {
            $rows[] = [$r['person'], Expiry::itDate($r['paid_on']), $r['event_name'], $r['resolution'], Money::plain($r['amount_cents']), $r['notes']];
        }
        if ($rows !== []) {
            $files['sport/rimborsi-volontari.csv'] = Csv::build(['Persona', 'Data', 'Evento', 'Delibera', 'Importo', 'Note'], $rows);
        }

        return $files;
    }
}
