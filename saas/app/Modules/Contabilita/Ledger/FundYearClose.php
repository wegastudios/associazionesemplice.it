<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Ledger;

use App\Modules\Contabilita\Contracts\FiscalYearClosed;
use App\Modules\Contabilita\Contracts\FiscalYearReopened;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\YearCloseNote;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Crediti\Contracts\Credits;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Fondi e anno fiscale (dal plugin, FiscalYears::blockers e ReportService, passo E4). Nel rendiconto la quota conta
 * come uscita nell'anno in cui si accantona (accantonato meno liberato) e il rimborso pagato non si conta una seconda
 * volta. Un anno non si chiude finché ci sono fondi accantonati fino a quell'anno non rimborsati né liberati (la moneta
 * interna non conta). Alla chiusura i fondi si fotografano.
 */
final readonly class FundYearClose implements YearCloseNote
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private FundService $funds,
    ) {}

    /**
     * Accantonato e liberato nel periodo, in euro, senza le quote degli incassi stornati.
     *
     * @return array{accrued: int, released: int}
     */
    public function inPeriod(string $from, string $to): array
    {
        $r = $this->connection()->table('app.fund_entries as e')->leftJoin('app.transactions as t', 't.id', '=', 'e.tx_id')->whereNull('t.voided_at')
            ->whereBetween('e.entry_date', [$from, $to])
            ->selectRaw("coalesce(sum(e.cents) FILTER (WHERE e.kind = 'share'), 0) AS accrued, coalesce(sum(e.cents) FILTER (WHERE e.kind = 'release'), 0) AS released")->first();
        $v = $r === null ? [] : get_object_vars($r);

        return ['accrued' => is_numeric($v['accrued'] ?? null) ? (int) $v['accrued'] : 0, 'released' => is_numeric($v['released'] ?? null) ? (int) $v['released'] : 0];
    }

    /** Prima di chiudere l'anno: il blocco dei fondi da rimborsare e l'avviso sulla moneta rimasta (passo E4/E6). */
    public function notes(int $year, string $startsOn, string $endsOn): array
    {
        $coins = $this->coinsNotice();

        return $coins === null ? [] : [$coins];
    }

    public function blockers(int $year): array
    {
        $why = $this->blocker($year);

        return $why === null ? [] : [$why];
    }

    /** Il motivo per cui l'anno non si chiude, o null. */
    public function blocker(int $year): ?string
    {
        $open = $this->funds->unsettledUntilYear($year);

        return $open > 0 ? 'Ci sono fondi accantonati non ancora rimborsati ('.Money::format($open).'): rimborsali o libera le somme prima di chiudere l\'anno fiscale.' : null;
    }

    /** Avviso (non blocca, Audit decisione 4): moneta interna ancora nei fondi aperti. */
    public function coinsNotice(): ?string
    {
        $coins = array_sum(array_column($this->funds->all(), 'coins'));
        if ($coins <= 0) {
            return null;
        }
        $name = app()->bound(Credits::class) ? app(Credits::class)->coinName()->plural : 'unità di moneta interna';

        return 'Nei fondi restano '.$coins.' '.$name.': non entrano nel rendiconto e non fermano la chiusura. Convertili in euro o accreditali al volontario dalla pagina dei fondi.';
    }

    /** Alla chiusura: blocca se restano fondi da rimborsare, altrimenti fotografa i fondi (nuova versione). */
    public function take(FiscalYearClosed $event): void
    {
        $why = $this->blocker($event->year);
        if ($why !== null) {
            throw new LedgerError($why);
        }
        if ($this->connection()->table('app.funds')->doesntExist()) {
            return;
        }
        $yearly = $this->funds->yearly();
        $rows = [];
        foreach ($this->funds->all(true) as $f) {
            $y = $yearly[$f['id']][$event->year] ?? ['accrued' => 0, 'settled' => 0, 'unsettled' => 0];
            $rows[] = ['fund_id' => $f['id'], 'name' => $f['name'], 'activity_id' => $f['activity_id'], 'person_id' => $f['person_id'], 'closed' => $f['closed_at'] !== null] + $y
                + ['balance' => $f['cents'], 'coins' => $f['coins']];
        }
        $max = $this->connection()->table('app.fund_snapshots')->where('fiscal_year', $event->year)->max('version');
        $this->connection()->table('app.fund_snapshots')->insert([
            'org_id' => $this->context->require()->id, 'id' => Str::uuid7()->toString(), 'fiscal_year' => $event->year,
            'version' => 1 + (is_numeric($max) ? (int) $max : 0), 'rows' => json_encode($rows, JSON_THROW_ON_ERROR),
        ]);
    }

    /** Alla riapertura: la fotografia vigente resta, come versione superata. */
    public function supersede(FiscalYearReopened $event): void
    {
        $this->connection()->table('app.fund_snapshots')->where('fiscal_year', $event->year)->whereNull('superseded_at')->update(['superseded_at' => now()]);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
