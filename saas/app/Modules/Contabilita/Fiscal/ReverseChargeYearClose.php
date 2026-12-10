<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Contabilita\Contracts\YearCloseNote;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;

/**
 * Reverse charge alla chiusura dell'anno (decisione del titolare D3, 9/12/2026): la prima nota non ha l'IVA delle spese
 * in reverse charge, che restano nell'elenco a parte dei registri IVA. Prima di chiudere il bilancio l'associazione la
 * registra a mano in prima nota: qui solo il promemoria, mai un blocco. DA FAR CONTROLLARE AI CONSULENTI.
 */
final readonly class ReverseChargeYearClose implements YearCloseNote
{
    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    public function notes(int $year, string $startsOn, string $endsOn): array
    {
        if (! app(AddOns::class)->enabled(Feature::VatRegisters)) {
            return [];
        }
        $n = $this->db->connection($this->context->require()->connection)->table('app.transactions')
            ->where('vat_reverse_charge', true)->whereNull('voided_at')->whereBetween('tx_date', [$startsOn, $endsOn])->count();

        return $n === 0 ? [] : ['Reverse charge: '.($n === 1 ? 'c\'è 1 spesa' : 'ci sono '.$n.' spese').' in reverse charge nell\'anno '.$year
            .'. Prima di chiudere il bilancio registra a mano in prima nota la loro IVA (la trovi nell\'elenco «Reverse charge» dei registri IVA).'];
    }

    public function blockers(int $year): array
    {
        return [];
    }
}
