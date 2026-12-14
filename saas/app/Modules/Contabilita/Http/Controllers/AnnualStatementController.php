<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\AnnualStatements;
use App\Modules\Contabilita\Contracts\LedgerError;
use Illuminate\Http\Response;

/** Attestazione annuale dei versamenti di una persona, in PDF (dal plugin). Ogni scarico va nel registro delle azioni. */
final class AnnualStatementController
{
    public function __construct(private AnnualStatements $statements, private AuditLog $audit) {}

    public function pdf(string $person, int $year): Response
    {
        try {
            $s = $this->statements->pdf($person, $year);
        } catch (LedgerError $e) {
            abort(404, $e->getMessage());
        }
        $this->audit->record('receipt.annual_statement', 'app.people', $person, ['year' => $year]);

        return new Response($s['pdf'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$s['filename'].'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
