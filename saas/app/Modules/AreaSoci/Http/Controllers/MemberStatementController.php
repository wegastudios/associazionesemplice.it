<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\AnnualStatements;
use App\Modules\Contabilita\Contracts\LedgerError;
use Illuminate\Http\Response;

/**
 * Area soci: l'attestazione annuale dei versamenti (dal plugin), per la dichiarazione dei redditi. La persona è la scheda
 * aperta nella sessione (sé stesso o un figlio), mai un numero preso dalla richiesta.
 */
final readonly class MemberStatementController
{
    public function __construct(
        private AnnualStatements $statements,
        private CurrentMember $current,
        private AuditLog $audit,
    ) {}

    public function show(int $year): Response
    {
        $person = $this->current->active();
        try {
            $s = $this->statements->pdf($person, $year);
        } catch (LedgerError) {
            abort(404);
        }
        $this->audit->record('member.statement_downloaded', 'app.people', $person, ['year' => $year]);

        return response($s['pdf'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$s['filename'].'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
