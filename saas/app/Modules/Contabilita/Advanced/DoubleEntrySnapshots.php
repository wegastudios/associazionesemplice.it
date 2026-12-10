<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Contabilita\Contracts\FiscalYearClosed;
use App\Modules\Contabilita\Contracts\FiscalYearReopened;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

/**
 * Chiusura e riapertura della partita doppia legate all'anno fiscale (fase F4): alla chiusura si fotografano le
 * scritture dell'anno, i nomi dei conti e Mod. A e B così come sono, così l'anno chiuso non cambia più e l'apertura
 * dell'anno dopo parte da lì; alla riapertura la fotografia diventa superata e resta. Solo con l'add-on attivo.
 */
final readonly class DoubleEntrySnapshots
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private DoubleEntry $ledger, private FinancialStatements $statements) {}

    public function take(FiscalYearClosed $event): void
    {
        if (! $this->ledger->enabled() || $event->year < $this->ledger->startYear()) {
            return;
        }
        $payload = ['journal' => $this->ledger->journal($event->year), 'names' => $this->ledger->names(), 'statements' => $this->statements->freeze($event->year),
            'fund_account' => $this->ledger->fundAccount($this->ledger->fiscalYear($event->year))];
        $max = $this->table()->where('fiscal_year', $event->year)->max('version');
        $this->table()->insert([
            'org_id' => $this->context->require()->id,
            'fiscal_year' => $event->year,
            'version' => 1 + (is_numeric($max) ? (int) $max : 0),
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function supersede(FiscalYearReopened $event): void
    {
        $this->table()->where('fiscal_year', $event->year)->whereNull('superseded_at')->update(['superseded_at' => now()]);
    }

    private function table(): Builder
    {
        return $this->db->connection($this->context->require()->connection)->table('app.gl_year_snapshots');
    }
}
