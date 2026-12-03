<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Rules\AssetRules;
use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Lo stato patrimoniale di partenza della partita doppia (fase F4): da quale anno fiscale si parte e i saldi che il
 * gestionale non conosce (crediti, debiti, fondi, patrimonio). Cassa e banca vengono dai conti della prima nota, i beni
 * dal registro dei cespiti; la differenza va nelle riserve di avanzi. Si cambia solo finché nessun anno toccato è chiuso.
 *
 * @phpstan-import-type Line from DoubleEntry
 */
final readonly class StartBalances
{
    public const MAX_LINES = 200;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private OrgSettings $settings,
        private DoubleEntry $ledger,
    ) {}

    /** Si può ancora cambiare: nessun anno fiscale chiuso dal primo anno della partita doppia in poi. */
    public function editable(): bool
    {
        return ! $this->connection()->table('app.fiscal_years')->where('year', '>=', $this->ledger->startYear())->where('status', 'closed')->exists();
    }

    /** I conti che non si scrivono qui perché li porta già il gestionale. */
    public static function automatic(string $code): bool
    {
        $base = ChartRules::baseOf($code) ?? $code;

        return in_array($base, [ChartRules::CASH, ChartRules::BANK, AssetRules::TANGIBLE, AssetRules::INTANGIBLE, AssetRules::fundFor(AssetRules::TANGIBLE),
            AssetRules::fundFor(AssetRules::INTANGIBLE), ChartRules::OPENING, ChartRules::RESULT], true);
    }

    /**
     * @param  list<Line>  $lines
     *
     * @throws LedgerError
     */
    public function save(int $startYear, array $lines): void
    {
        $this->ledger->fiscalYear($startYear);
        $from = min($startYear, $this->ledger->startYear());
        $closed = $this->connection()->table('app.fiscal_years')->where('year', '>=', $from)->where('status', 'closed')->max('year');
        if (is_numeric($closed)) {
            throw new LedgerError('L\'anno fiscale '.$closed.' è chiuso: la partenza della partita doppia non si cambia più.');
        }
        $names = $this->ledger->names();
        $clean = [];
        foreach ($lines as $i => $l) {
            if ($l['debit'] === 0 && $l['credit'] === 0) {
                continue;
            }
            $n = $i + 1;
            if (! isset($names[$l['code']]) || ChartRules::isEconomic($l['code'])) {
                throw new LedgerError('Riga '.$n.': scegli un conto dello stato patrimoniale.');
            }
            if (self::automatic($l['code'])) {
                throw new LedgerError('Riga '.$n.': cassa, banca, beni e riserve di avanzi li porta già il gestionale.');
            }
            if ($l['debit'] < 0 || $l['credit'] < 0 || ($l['debit'] > 0 && $l['credit'] > 0)) {
                throw new LedgerError('Riga '.$n.': scrivi l\'importo o in dare o in avere.');
            }
            $clean[] = $l;
        }
        if (count($clean) > self::MAX_LINES) {
            throw new LedgerError('Al massimo '.self::MAX_LINES.' righe.');
        }
        $org = $this->context->require()->id;
        $c = $this->connection();
        $c->transaction(function () use ($c, $org, $clean, $startYear): void {
            $c->table('app.gl_start_lines')->delete();
            $rows = [];
            foreach ($clean as $i => $l) {
                $rows[] = ['org_id' => $org, 'line_no' => $i + 1, 'code' => $l['code'], 'debit_cents' => $l['debit'], 'credit_cents' => $l['credit'], 'detail' => mb_substr(trim($l['detail']), 0, 120)];
            }
            if ($rows !== []) {
                $c->table('app.gl_start_lines')->insert($rows);
            }
            $this->settings->set(DoubleEntry::START_KEY, $startYear);
        });
        $this->audit->record('double_entry.start_saved', 'app.gl_start_lines', null, ['year' => $startYear, 'lines' => count($clean)]);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
